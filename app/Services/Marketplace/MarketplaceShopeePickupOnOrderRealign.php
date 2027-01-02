<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;
use Illuminate\Support\Facades\DB;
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
        private OmnichannelOnOrderCrossChannelListingSync $crossChannelListingSync,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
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
     * @return list<int> Distinct warehouse_id values with reservations for this order, excluding $expectedWarehouseId
     */
    public function distinctReservationWarehouseIdsOtherThan(
        MarketplaceChannelOrder $order,
        int $expectedWarehouseId,
    ): array {
        if ($expectedWarehouseId <= 0 || ! $this->enabledForOrder($order)) {
            return [];
        }

        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return [];
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return [];
        }

        return MarketplaceOnOrderReservation::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', '!=', $expectedWarehouseId)
            ->distinct()
            ->orderBy('warehouse_id')
            ->pluck('warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->values()
            ->all();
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
            $itemIds = $this->realignReservations($order, $fromWarehouseId, $toWarehouseId);
            if (is_string($itemIds)) {
                return $itemIds;
            }

            if ($itemIds !== []) {
                $this->runCrossChannelListingSyncAfterRealign(
                    $order,
                    $fromWarehouseId,
                    $toWarehouseId,
                    $itemIds,
                );
            }

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    /**
     * @return list<int>|non-empty-string Moved item ids, or error message
     */
    private function realignReservations(
        MarketplaceChannelOrder $order,
        int $fromWarehouseId,
        int $toWarehouseId,
    ): array|string {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return [];
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return [];
        }

        $stale = MarketplaceOnOrderReservation::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $fromWarehouseId)
            ->get();

        if ($stale->isEmpty()) {
            return [];
        }

        if (! Schema::hasColumn('warehouse_item', 'on_order')) {
            return 'Reservasi on_order masih di gudang lama; kolom on_order tidak tersedia untuk realign.';
        }

        $movedItemIds = [];

        $realign = function () use ($stale, $fromWarehouseId, $toWarehouseId, $orderRef, &$movedItemIds): void {
            foreach ($stale as $reservation) {
                $qty = (float) $reservation->qty;
                $itemId = (int) $reservation->item_id;
                if ($qty <= 0 || $itemId <= 0) {
                    $reservation->delete();

                    continue;
                }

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

                $reservation->delete();
                $movedItemIds[] = $itemId;
            }

            if ($this->ledgerSync->ready() && $movedItemIds !== []) {
                foreach (array_unique($movedItemIds) as $itemId) {
                    $this->ledgerSync->syncPair($fromWarehouseId, (int) $itemId);
                    $this->ledgerSync->syncPair($toWarehouseId, (int) $itemId);
                }
            }
        };

        MarketplaceOnOrderMoveHistory::within(
            MarketplaceOnOrderMove::REASON_WAREHOUSE_CHANGED,
            fn () => DB::transaction($realign),
        );

        return array_values(array_unique(array_map('intval', $movedItemIds)));
    }

    /**
     * @param  list<int>  $itemIds
     */
    private function runCrossChannelListingSyncAfterRealign(
        MarketplaceChannelOrder $order,
        int $fromWarehouseId,
        int $toWarehouseId,
        array $itemIds,
    ): void {
        $shopRef = trim((string) ($order->shop_ref ?? ''));
        $orderRef = trim((string) ($order->order_ref ?? ''));

        try {
            $this->crossChannelListingSync->pushAfterPickupRealign(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                $shopRef !== '' ? $shopRef : null,
                $fromWarehouseId,
                $toWarehouseId,
                $itemIds,
                $orderRef !== '' ? $orderRef : null,
            );
        } catch (Throwable $e) {
            Log::warning('Shopee pickup realign cross-channel listing sync failed', [
                'order_ref' => $orderRef !== '' ? $orderRef : null,
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
