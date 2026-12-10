<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Move Shopee marketplace on_order reservations when pickup gudang changes (WTC → CITOS, etc.).
 */
class MarketplaceShopeePickupOnOrderRealign
{
    public function __construct(
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
    ) {}

    public function enabledForOrder(MarketplaceChannelOrder $order): bool
    {
        if (! (bool) config('marketplace.on_order.enabled', true)) {
            return false;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return false;
        }

        return true;
    }

    /**
     * Fail safe for warehouse persist: logs and returns without throwing.
     */
    public function realignAfterPickupMove(
        MarketplaceChannelOrder $order,
        int $fromWarehouseId,
        int $toWarehouseId,
    ): void {
        $error = $this->realignOrReportError($order, $fromWarehouseId, $toWarehouseId);
        if ($error === null) {
            return;
        }

        Log::warning('Shopee pickup on_order realign failed', [
            'order_ref' => $order->order_ref,
            'from_warehouse_id' => $fromWarehouseId,
            'to_warehouse_id' => $toWarehouseId,
            'message' => $error,
        ]);
    }

    /**
     * @return non-empty-string|null Error message when realign cannot complete
     */
    public function realignOrReportError(
        MarketplaceChannelOrder $order,
        int $fromWarehouseId,
        int $toWarehouseId,
    ): ?string {
        if ($fromWarehouseId <= 0 || $toWarehouseId <= 0 || $fromWarehouseId === $toWarehouseId) {
            return null;
        }

        if (! $this->enabledForOrder($order)) {
            return null;
        }

        try {
            return $this->realignReservations($order, $fromWarehouseId, $toWarehouseId);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    private function realignReservations(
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
}