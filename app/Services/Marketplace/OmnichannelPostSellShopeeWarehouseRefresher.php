<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Before native Shopee SELL post: re-apply pickup / product_location from latest shadow or API
 * so {@see OmnichannelFlexiSellWarehouseResolver} does not post from a stale aria_warehouse_id.
 */
class OmnichannelPostSellShopeeWarehouseRefresher
{
    public function __construct(
        private MarketplaceChannelOrderWarehousePersist $warehousePersist,
        private ShopeeOrderShadowRecorder $shadowRecorder,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private ShopeePushWebhookOnOrderApplicator $shopeeOnOrderApplicator,
    ) {}

    /**
     * @return array{order: MarketplaceChannelOrder, error: ?string}
     */
    public function refreshForPost(MarketplaceChannelOrder $order): array
    {
        if (! $this->enabled()) {
            return ['order' => $order, 'error' => null];
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return ['order' => $order, 'error' => null];
        }

        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return ['order' => $order, 'error' => null];
        }

        $previousWarehouseId = (int) ($order->aria_warehouse_id ?? 0);

        $this->hydrateFromStoredDetail($order);

        if ($this->shouldFetchLiveDetail($order)) {
            $this->fetchLiveDetailAndHydrate($order);
        }

        $order = $order->fresh() ?? $order;

        $newWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($previousWarehouseId > 0
            && $newWarehouseId > 0
            && $previousWarehouseId !== $newWarehouseId) {
            $realignError = $this->realignOnOrderReservations($order, $previousWarehouseId, $newWarehouseId);
            if ($realignError !== null) {
                return ['order' => $order, 'error' => $realignError];
            }

            $this->applyOnOrderAtNewWarehouse($order, $newWarehouseId);
        }

        $mismatchError = $this->failClosedOnStaleReservationWarehouse($order, $newWarehouseId);
        if ($mismatchError !== null) {
            return ['order' => $order, 'error' => $mismatchError];
        }

        return ['order' => $order->fresh() ?? $order, 'error' => null];
    }

    private function enabled(): bool
    {
        return (bool) config('marketplace.post_sell.refresh_shopee_warehouse_before_post', true);
    }

    private function apiOnPostEnabled(): bool
    {
        return (bool) config('marketplace.post_sell.refresh_shopee_warehouse_api_on_post', true);
    }

    private function hydrateFromStoredDetail(MarketplaceChannelOrder $order): void
    {
        $orderRow = $this->warehousePersist->shopeeOrderRowFromShadow($order);
        if (is_array($orderRow) && $this->rowHasPickupHint($orderRow)) {
            $payload = $this->warehousePersist->shopeePersistPayloadFromOrderRow($orderRow);
            $this->warehousePersist->persistFromDetail($order, $payload);

            return;
        }

        $local = $this->warehousePersist->localWarehousePayloadForOrder($order);
        if (is_array($local)) {
            [$pushData, $detailRow] = ShopeeOrderPickupLocation::payloadSlices($local);
            $pickup = app(ShopeeOrderPickupLocation::class)->extract($pushData, $detailRow);
            if ($pickup !== null) {
                $this->warehousePersist->persistFromDetail($order, $local);
            }
        }
    }

    private function shouldFetchLiveDetail(MarketplaceChannelOrder $order): bool
    {
        if (! $this->apiOnPostEnabled()) {
            return false;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '' || ! Schema::hasTable('marketplace_order_shadows')) {
            return true;
        }

        $shadow = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('external_order_sn', $orderRef)
            ->first();

        if ($shadow === null || ! $shadow->detailFresh()) {
            return true;
        }

        $orderRow = $this->warehousePersist->shopeeOrderRowFromShadow($order);

        return ! is_array($orderRow) || ! $this->rowHasPickupHint($orderRow);
    }

    private function fetchLiveDetailAndHydrate(MarketplaceChannelOrder $order): void
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return;
        }

        $shopId = $this->shopRefToPositiveInt($order->shop_ref);

        try {
            $this->shadowRecorder->recordFromPush(
                $shopId,
                $orderRef,
                $order->order_status,
                3,
            );
        } catch (\Throwable $e) {
            Log::warning('Post-sell Shopee warehouse refresh API failed', [
                'order_ref' => $orderRef,
                'message' => $e->getMessage(),
            ]);

            return;
        }

        $orderRow = $this->warehousePersist->shopeeOrderRowFromShadow($order->fresh() ?? $order);
        if (is_array($orderRow) && $this->rowHasPickupHint($orderRow)) {
            $this->warehousePersist->persistFromDetail(
                $order->fresh() ?? $order,
                $this->warehousePersist->shopeePersistPayloadFromOrderRow($orderRow),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $orderRow
     */
    private function rowHasPickupHint(array $orderRow): bool
    {
        [$pushData, $detailRow] = ShopeeOrderPickupLocation::payloadSlices([
            'item_list' => $orderRow['item_list'] ?? [],
            'package_list' => $orderRow['package_list'] ?? null,
        ]);
        $pickup = app(ShopeeOrderPickupLocation::class)->extract($pushData, $detailRow);

        return $pickup !== null;
    }

    private function realignOnOrderReservations(
        MarketplaceChannelOrder $order,
        int $fromWarehouseId,
        int $toWarehouseId,
    ): ?string {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return null;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        $stale = MarketplaceOnOrderReservation::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $fromWarehouseId)
            ->get();

        if ($stale->isEmpty()) {
            return null;
        }

        if (! Schema::hasColumn('warehouse_item', 'on_order')) {
            return 'Reservasi on_order masih di gudang lama; kolom on_order tidak tersedia untuk realign.';
        }

        foreach ($stale as $reservation) {
            $qty = (float) $reservation->qty;
            $itemId = (int) $reservation->item_id;
            if ($qty <= 0 || $itemId <= 0) {
                $reservation->delete();

                continue;
            }

            WarehouseItem::applyOnOrderDelta($fromWarehouseId, $itemId, -$qty);

            $existingAtTarget = MarketplaceOnOrderReservation::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $orderRef)
                ->where('warehouse_id', $toWarehouseId)
                ->where('item_id', $itemId)
                ->first();

            if ($existingAtTarget !== null) {
                $existingAtTarget->update(['qty' => (float) $existingAtTarget->qty + $qty]);
            } else {
                MarketplaceOnOrderReservation::query()->create([
                    'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                    'order_ref' => $orderRef,
                    'warehouse_id' => $toWarehouseId,
                    'item_id' => $itemId,
                    'qty' => $qty,
                ]);
            }

            WarehouseItem::applyOnOrderDelta($toWarehouseId, $itemId, $qty);
            $reservation->delete();
        }

        return null;
    }

    private function applyOnOrderAtNewWarehouse(MarketplaceChannelOrder $order, int $warehouseId): void
    {
        if (! $this->shopeeOnOrderApplicator->enabled()) {
            return;
        }

        $orderRow = $this->warehousePersist->shopeeOrderRowFromShadow($order);
        $this->shopeeOnOrderApplicator->applyFromEnrichedChannelOrder(
            $this->shopRefToPositiveInt($order->shop_ref),
            trim((string) $order->order_ref),
            $order->order_status,
            $orderRow,
            $warehouseId,
        );
    }

    private function failClosedOnStaleReservationWarehouse(MarketplaceChannelOrder $order, int $expectedWarehouseId): ?string
    {
        if ($expectedWarehouseId <= 0 || ! Schema::hasTable('marketplace_on_order_reservations')) {
            return null;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        $wrong = MarketplaceOnOrderReservation::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', '!=', $expectedWarehouseId)
            ->exists();

        if ($wrong) {
            return 'Reservasi on_order masih di gudang lain setelah refresh pickup — jalankan omnichannel:reconcile-on-order atau perbarui pickup di Shopee.';
        }

        return null;
    }

    private function shopRefToPositiveInt(mixed $shopRef): ?int
    {
        $shopRef = trim((string) $shopRef);
        if ($shopRef === '' || ! ctype_digit($shopRef)) {
            return null;
        }

        $id = (int) $shopRef;

        return $id > 0 ? $id : null;
    }
}