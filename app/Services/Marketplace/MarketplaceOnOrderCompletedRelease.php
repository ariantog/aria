<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Services\WarehouseOnOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Release on_order reservations when a channel order reaches terminal COMPLETED.
 *
 * Deletes leftover ledger rows; warehouse_item.on_order is synced from active ledger.
 */
class MarketplaceOnOrderCompletedRelease
{
    public function __construct(
        private WarehouseOnOrderService $warehouseOnOrder,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
    ) {}

    public function releaseForOrder(MarketplaceChannelOrder $order): void
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')
            || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        $channel = strtolower(trim((string) $order->channel));
        $orderRef = trim((string) $order->order_ref);
        if ($channel === '' || $orderRef === '') {
            return;
        }

        $reservations = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->get();

        if ($reservations->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($reservations): void {
            $pairs = [];

            foreach ($reservations as $reservation) {
                $pairs[] = [
                    'warehouse_id' => (int) $reservation->warehouse_id,
                    'item_id' => (int) $reservation->item_id,
                ];
                $reservation->delete();
            }

            if ($this->ledgerSync->ready()) {
                foreach ($pairs as $pair) {
                    $this->ledgerSync->syncPair($pair['warehouse_id'], $pair['item_id']);
                }
            }
        });
    }
}