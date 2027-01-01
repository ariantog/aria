<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\WarehouseItem;

/**
 * Same native post gates as {@see OmnichannelShippedOrderPoster::postOrder()} without side effects.
 * Returns null when cron could post the order now.
 */
class OmnichannelPostSellBlockEvaluator
{
    public const REJECT_NO_LINES = 'Baris item tidak ditemukan (shadow/reservasi). Perkaya line (Shopee shadow/compare, TikTok webhook item_list, on_order reservasi, atau get_order_detail).';

    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelMarketplaceCustomerResolver $customerResolver,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private ShopeeFlexiPickupStock $flexiPickupStock,
    ) {}

    /**
     * @param  bool  $allowLiveMarketplaceApi  false for page lists: use stored order lines only, never call TikTok
     * @return string|null Human-readable block reason; null = postable now
     */
    public function primaryBlockReason(MarketplaceChannelOrder $order, bool $allowLiveMarketplaceApi = true): ?string
    {
        if (! $this->eligibility->masterEnabled()) {
            return 'Native post-sell disabled (marketplace.post_sell.enabled=false).';
        }

        $reject = $this->eligibility->rejectReason($order);
        if ($reject === OmnichannelPostSellEligibility::FLEXI_WAIT_COMPLETED) {
            return $this->eligibility->passesRollingWindow($order)
                ? $this->flexiPickupStock->missingMoveWarning($order) ?? $reject
                : $reject;
        }
        // Waiting for Shopee's rupiah amount: still report what ops can fix meanwhile (SKU, customer, stock).
        $flexiWaitsEscrow = $reject === OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW;
        if ($reject !== null && ! $flexiWaitsEscrow) {
            return $reject;
        }
        if ($flexiWaitsEscrow && (int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return 'Gudang Aria belum dipetakan.';
        }

        if ($this->sellPostGuard->resolveExistingSellInvoice($order) !== null) {
            return null;
        }

        $invoice = $this->eligibility->resolveInvoice($order);
        if ($this->sellPostGuard->jubelioQueueBlocksNative($invoice, $order->order_ref)) {
            return OmnichannelPostSellEligibility::REJECT_JUBELIO_QUEUE;
        }

        if ($this->sellPostGuard->invoiceTaken($invoice)) {
            return 'Transaction sudah ada.';
        }

        $warehouseId = $this->flexiSellWarehouseResolver->resolveSellWarehouseId($order);
        if ($warehouseId <= 0) {
            return 'Gudang belum dipetakan.';
        }

        $customerId = $flexiWaitsEscrow
            ? $this->customerResolver->customerIdForFlexiOrder($order, (int) $order->shop_ref, (int) $order->aria_warehouse_id)
            : $this->customerResolver->customerIdForOrder($order);
        if ($customerId <= 0) {
            return 'Customer channel tidak ditemukan untuk gudang.';
        }

        $rawLines = $this->lineResolver->linesForOrder($order, allowLiveMarketplaceApi: $allowLiveMarketplaceApi);
        if ($rawLines === []) {
            return self::REJECT_NO_LINES;
        }

        $matched = $this->itemMatcher->match((string) $order->channel, $rawLines, (string) ($order->shop_ref ?? ''));
        if ($matched['error'] !== null) {
            return $matched['error'];
        }

        $stockError = $this->validateWarehouseStock($warehouseId, $matched['items'], $order);
        if ($stockError !== null) {
            return $stockError;
        }

        if ($flexiWaitsEscrow) {
            return $reject;
        }

        // Row carries the Indonesian shop, but the order was sold in a FLEXI shop.
        return $this->flexiSellWarehouseResolver->flexiShopIdForOrder($order) > 0
            ? $this->eligibility->flexiSaleReason($order)
            : null;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function validateWarehouseStock(int $warehouseId, array $items, ?MarketplaceChannelOrder $order = null): ?string
    {
        $warehouse = Addrbook::find($warehouseId);
        if (! $warehouse || ! Addrbook::typeIsWarehouse((int) $warehouse->type)) {
            return null;
        }
        if (Addrbook::typeAllowsNegativeStock((int) $warehouse->type)) {
            return null;
        }

        $insufficient = [];
        foreach ($items as $item) {
            $wi = WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $item['itemId'])
                ->first();
            $available = $wi ? (float) $wi->quantity : 0.0;
            if ($order !== null) {
                $available += app(MarketplaceOnOrderQtyMover::class)->movedForOrder(
                    (string) $order->channel,
                    (string) $order->order_ref,
                    $warehouseId,
                    (int) $item['itemId'],
                );
            }
            $needed = (float) $item['quantity'];
            if ($needed > $available) {
                $insufficient[] = "{$item['code']} (avail: {$available}, need: {$needed})";
            }
        }

        if ($insufficient === []) {
            return null;
        }

        return 'Stok tidak cukup: '.implode(', ', $insufficient);
    }
}
