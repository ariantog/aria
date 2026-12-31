<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\Shopee\ShopeeAdminOpenApiService;

/**
 * Build session prefill for manual FLEXI sell (form entry, not auto-post).
 */
class ShopeeFlexiSellPrefillService
{
    public function __construct(
        private ShopeeAdminOpenApiService $shopeeApi,
        private ShopeeSyncInvoicePrefix $invoicePrefix,
        private ShopeeSyncWarehouseResolver $warehouseResolver,
        private ShopeeFlexiOrderAmountResolver $amountResolver,
        private ShopeeFlexiSellItemMatcher $itemMatcher,
        private JubelioSellInvoiceGuard $sellInvoiceGuard,
        private ShopeeFlexiOrderLookupService $orderLookup,
        private ShopeeFlexiStagingWarehouse $stagingWarehouse,
        private ShopeeFlexiIndonesiaCompletedGate $indonesiaCompletedGate,
        private ShopeeFlexiIndonesiaDomesticCompletedAt $domesticCompletedAt,
        private OmnichannelMarketplaceCustomerResolver $customerResolver,
    ) {}

    /**
     * waiting = nothing to fix, only not ready at Shopee yet (order not completed, no rupiah escrow).
     *
     * @return array{success: bool, message: string, waiting?: bool, prefill?: array<string, mixed>}
     */
    public function build(int $shopId, string $orderSn): array
    {
        $orderSn = trim($orderSn);
        if ($shopId <= 0 || $orderSn === '') {
            return ['success' => false, 'message' => 'shop_id dan ordersn wajib.'];
        }

        $indonesiaBlock = $this->indonesiaCompletedGate->skipReason($orderSn);
        if ($indonesiaBlock !== null) {
            return $this->waiting($indonesiaBlock);
        }

        $invoice = $this->invoicePrefix->invoiceForOrderSn($shopId, $orderSn);

        if ($this->sellInvoiceGuard->sellInvoiceInTransactions($invoice)) {
            return ['success' => false, 'message' => 'Invoice sudah ada di Transaksi.'];
        }

        if (ShopeeFlexiStagingMoveBack::movedBack($orderSn)) {
            return ['success' => false, 'message' => OmnichannelPostSellEligibility::REJECT_FLEXI_MOVED_BACK];
        }

        if (! $this->shopeeApi->hasShopAuthorizationFor($shopId)) {
            return ['success' => false, 'message' => "Shop {$shopId} belum diotorisasi OAuth."];
        }

        $detail = $this->shopeeApi->getOrderDetail($orderSn, $shopId, ShopeeFlexiOrderDetailFields::OPTIONAL);
        if ($detail === null || filled($detail['error'] ?? null)) {
            $message = (string) ($detail['message'] ?? $detail['error'] ?? 'get_order_detail gagal.');

            return ['success' => false, 'message' => $message];
        }

        $orderRow = is_array($detail['response']['order_list'][0] ?? null)
            ? $detail['response']['order_list'][0]
            : null;

        if ($orderRow === null) {
            return ['success' => false, 'message' => 'Order tidak ditemukan di Shopee API.'];
        }

        $orderStatus = (string) ($orderRow['order_status'] ?? '');
        if (! $this->orderLookup->orderStatusAllowsManualSell($orderStatus)) {
            return $this->waiting('Order belum COMPLETED — Buat Transaksi Manual ditahan (status: '.($orderStatus !== '' ? $orderStatus : '—').').');
        }

        $pushData = [
            'ordersn' => $orderSn,
            'order_sn' => $orderSn,
            'item_list' => $orderRow['item_list'] ?? [],
            'order_detail' => $orderRow,
        ];

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderSn)
            ->first();
        // The order's own gudang is locked after the first pickup map; ask Shopee only when it has none.
        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($warehouseId <= 0) {
            $warehouseId = $this->warehouseResolver->ariaWarehouseIdForIngest($shopId, $pushData, $orderRow);
        }
        if ($warehouseId <= 0) {
            return ['success' => false, 'message' => 'Gudang Aria tidak ter-resolve — cek Warehouse Map (product_location_id / pickup).'];
        }

        $customerId = $order !== null
            ? $this->customerResolver->customerIdForFlexiOrder($order, $shopId, $warehouseId)
            : $this->customerResolver->flexiJubelioCustomerId($warehouseId);
        if ($customerId <= 0) {
            return ['success' => false, 'message' => 'Customer channel tidak ditemukan — mapping jubeliosyncs untuk gudang ini butuh customer_id.'];
        }

        $amounts = $this->amountResolver->resolve($shopId, $orderSn, $orderRow);
        if (! ($amounts['escrow_loaded'] ?? false)) {
            return $this->waiting('Escrow belum dimuat dari Shopee (get_escrow_detail).');
        }

        if (! $this->amountResolver->amountsUsableForSellPrefill($amounts)) {
            return $this->waiting(OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW);
        }

        $matched = $this->itemMatcher->matchLines($amounts['lines']);
        if ($matched['error'] !== null) {
            return ['success' => false, 'message' => $matched['error']];
        }

        if ($matched['items'] === []) {
            return ['success' => false, 'message' => 'Tidak ada baris item yang bisa diprefill.'];
        }

        $pickupWarehouse = Addrbook::find($warehouseId);
        $customer = Addrbook::find($customerId);
        if (! $pickupWarehouse || ! $customer) {
            return ['success' => false, 'message' => 'Customer atau gudang tidak ditemukan.'];
        }

        $staging = $this->stagingWarehouse->resolveWarehouse();
        $warehouse = $staging ?? $pickupWarehouse;

        $adjustment = $this->resolveHeaderAdjustment($amounts, $matched['items']);
        $prefillItems = $this->buildPrefillItems($matched['items'], $warehouse);

        $note = filled($amounts['note_reference'] ?? null)
            ? (string) $amounts['note_reference']
            : 'Shopee FLEXI ('.$orderSn.')';

        return [
            'success' => true,
            'message' => 'ok',
            'prefill' => [
                'sender_id' => (string) $warehouse->id,
                'sender' => ['id' => $warehouse->id, 'name' => $warehouse->name],
                'receiver_id' => (string) $customer->id,
                'receiver' => ['id' => $customer->id, 'name' => $customer->name],
                'invoice' => $invoice,
                'note' => $note,
                'adjustment' => $adjustment,
                'date' => $this->domesticCompletedAt->resolveSellTransactionDateString($orderSn),
                'items' => $prefillItems,
            ],
        ];
    }

    /**
     * @return array{success: false, waiting: true, message: string}
     */
    private function waiting(string $message): array
    {
        return ['success' => false, 'waiting' => true, 'message' => $message];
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

    /**
     * @param  list<array<string, mixed>>  $matchedItems
     */
    private function resolveHeaderAdjustment(array $summary, array $matchedItems): float
    {
        $itemsTotal = (float) collect($matchedItems)->sum('subtotal');
        $headerTotal = $this->amountResolver->resolvedHeaderPayableIdr($summary);
        if ($headerTotal === null) {
            return 0.0;
        }

        return round($headerTotal - $itemsTotal, 2);
    }
}
