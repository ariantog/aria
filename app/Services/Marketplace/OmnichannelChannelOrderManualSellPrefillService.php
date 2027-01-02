<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use Carbon\Carbon;

/**
 * Session prefill for manual SELL from omnichannel order detail (/transactions/create).
 *
 * Unlike native manual post (post-sell route), this path allows cancelled / blocked orders
 * when no SELL transaction exists yet — operators recover ledger stock before RETURN verify.
 */
class OmnichannelChannelOrderManualSellPrefillService
{
    public function __construct(
        private OmnichannelPostSellEligibility $sellEligibility,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private OmnichannelMarketplaceCustomerResolver $customerResolver,
        private MarketplaceSellPostGuard $sellPostGuard,
        private JubelioSellInvoiceGuard $sellInvoiceGuard,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
    ) {}

    /**
     * @param  bool  $allowLiveMarketplaceApi  false on a list page: a list never calls the marketplace. When the
     *                                         stored data of a TikTok / Tokopedia order has no lines, the button
     *                                         is still offered and the click ({@see build()}) asks the marketplace.
     * @return array{can_offer: bool, block_reason: ?string, url: ?string}
     */
    public function offerState(
        MarketplaceChannelOrder $order,
        ?User $viewer,
        string $urlChannel,
        string $orderRef,
        bool $allowLiveMarketplaceApi = true,
    ): array {
        $empty = ['can_offer' => false, 'block_reason' => null, 'url' => null];

        if (! Omnichannel::userCanOrders($viewer) || ! Transaction::userCanAccessType($viewer, 'sell')) {
            return $empty;
        }

        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return $empty;
        }

        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return $empty;
        }

        if (! $this->sellEligibility->passesChannelAllowlist($order)) {
            return ['can_offer' => false, 'block_reason' => 'Channel tidak diizinkan untuk SELL manual.', 'url' => null];
        }

        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return ['can_offer' => false, 'block_reason' => 'Gudang Aria belum dipetakan.', 'url' => null];
        }

        if (! $this->sellEligibility->orderIsCancelled($order)
            && ! $this->sellEligibility->passesRollingWindow($order)) {
            return ['can_offer' => false, 'block_reason' => 'Order di luar jendela post-sell.', 'url' => null];
        }

        $invoice = $this->sellEligibility->resolveInvoice($order);
        if ($invoice === '' || $this->sellInvoiceGuard->sellInvoiceInTransactions($invoice)) {
            return $empty;
        }

        $customerId = $this->customerResolver->customerIdForOrder($order);
        if ($customerId <= 0) {
            return [
                'can_offer' => true,
                'block_reason' => 'Customer channel tidak ditemukan untuk gudang.',
                'url' => null,
            ];
        }

        $matched = $this->resolveMatchedLines($order, $allowLiveMarketplaceApi);
        if ($matched['error'] !== null) {
            return [
                'can_offer' => true,
                'block_reason' => $matched['error'],
                'url' => null,
            ];
        }

        if ($matched['items'] === [] && ($allowLiveMarketplaceApi || ! $this->lineResolver->liveLinesPossible($order))) {
            return [
                'can_offer' => true,
                'block_reason' => 'Tidak ada baris item yang bisa diprefill.',
                'url' => null,
            ];
        }

        return [
            'can_offer' => true,
            'block_reason' => null,
            'url' => route('omnichannel.orders.create-manual-sell', [
                'channel' => strtolower($urlChannel),
                'orderRef' => $orderRef,
            ]),
        ];
    }

    /**
     * @return array{success: bool, message: string, prefill?: array<string, mixed>}
     */
    public function build(MarketplaceChannelOrder $order): array
    {
        if ($this->flexiSellWarehouseResolver->flexiShopIdForOrder($order) > 0) {
            // This prefill takes the marketplace's own amount, which is ringgit for a FLEXI order.
            return ['success' => false, 'message' => 'Order FLEXI: pakai Buat Transaksi Manual (FLEXI), nominalnya dari escrow rupiah.'];
        }

        $invoice = $this->sellEligibility->resolveInvoice($order);
        if ($invoice === '') {
            return ['success' => false, 'message' => 'Invoice jual kosong.'];
        }

        if ($this->sellInvoiceGuard->sellInvoiceInTransactions($invoice)) {
            return ['success' => false, 'message' => 'Invoice sudah ada di Transaksi.'];
        }

        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($warehouseId <= 0) {
            return ['success' => false, 'message' => 'Gudang Aria belum dipetakan.'];
        }

        $customerId = $this->customerResolver->customerIdForOrder($order);
        if ($customerId <= 0) {
            return ['success' => false, 'message' => 'Customer channel tidak ditemukan untuk gudang.'];
        }

        $warehouse = Addrbook::query()->find($warehouseId);
        $customer = Addrbook::query()->find($customerId);
        if (! $warehouse || ! $customer) {
            return ['success' => false, 'message' => 'Gudang atau customer tidak ditemukan.'];
        }

        $matched = $this->resolveMatchedLines($order);
        if ($matched['error'] !== null) {
            return ['success' => false, 'message' => $matched['error']];
        }

        if ($matched['items'] === []) {
            return ['success' => false, 'message' => 'Tidak ada baris item yang bisa diprefill.'];
        }

        $items = $this->buildPrefillItems($matched['items'], $warehouse);

        return [
            'success' => true,
            'message' => 'ok',
            'prefill' => [
                'sender_id' => (string) $warehouse->id,
                'sender' => ['id' => $warehouse->id, 'name' => $warehouse->name],
                'receiver_id' => (string) $customer->id,
                'receiver' => ['id' => $customer->id, 'name' => $customer->name],
                'invoice' => $invoice,
                'note' => 'Omnichannel manual SELL ('.$order->channel.' '.$order->order_ref.')',
                'adjustment' => (float) ($matched['adjustment'] ?? 0.0),
                'date' => $this->resolveTransactionDate($order),
                'items' => $items,
            ],
        ];
    }

    /**
     * @return array{error: ?string, items: list<array<string, mixed>>, adjustment: float}
     */
    private function resolveMatchedLines(MarketplaceChannelOrder $order, bool $allowLiveMarketplaceApi = true): array
    {
        $rawLines = $this->lineResolver->linesForOrder($order, allowLiveMarketplaceApi: $allowLiveMarketplaceApi);

        return $this->itemMatcher->match(
            (string) $order->channel,
            $rawLines,
            (string) ($order->shop_ref ?? ''),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $matchedItems
     * @return list<array<string, mixed>>
     */
    private function buildPrefillItems(array $matchedItems, Addrbook $warehouse): array
    {
        $itemIds = collect($matchedItems)->pluck('itemId')->map(fn ($id) => (int) $id)->all();
        $loadedItems = Item::query()
            ->with('warehouseItems')
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $out = [];
        foreach ($matchedItems as $row) {
            $item = $loadedItems->get((int) $row['itemId']);
            if (! $item) {
                continue;
            }

            $quantity = (float) $row['quantity'];
            $price = (float) $row['price'];
            $sellWarehouseId = (int) $warehouse->id;
            $warehouseItems = $item->warehouseItems
                ->filter(fn ($wi) => (int) $wi->warehouse_id === $sellWarehouseId)
                ->map(fn ($wi) => [
                    'warehouse_id' => (string) $wi->warehouse_id,
                    'quantity' => (float) $wi->quantity,
                ])
                ->values()
                ->all();

            $out[] = [
                'item_id' => (string) $item->id,
                'code' => $item->code,
                'name' => $item->name,
                'jubelio_item_id' => (int) ($item->jubelio_item_id ?? 0),
                'quantity' => $quantity,
                'price' => $price,
                'discount' => 0,
                'subtotal' => (float) $row['subtotal'],
                'warehouse_item' => $warehouseItems,
            ];
        }

        return $out;
    }

    private function resolveTransactionDate(MarketplaceChannelOrder $order): string
    {
        $anchor = $order->marketplace_ordered_at
            ?? $order->last_event_at
            ?? $order->first_received_at;

        if ($anchor === null) {
            return Carbon::now()->toDateString();
        }

        return Carbon::parse($anchor)->toDateString();
    }
}
