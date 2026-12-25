<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Services\WarehouseOnOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Release warehouse_item.on_order when a channel order reaches terminal cancel.
 *
 * Consumes marketplace_on_order_reservations for the order ref (idempotent).
 */
class MarketplaceOnOrderCancelRelease
{
    public function __construct(
        private WarehouseOnOrderService $warehouseOnOrder,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
    ) {}

    public function releaseForOrder(string $channel, string $orderRef): void
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')
            || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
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

        DB::transaction(function () use ($reservations, $channel, $orderRef): void {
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

            if (Schema::hasTable('marketplace_on_order_pending_lines')) {
                MarketplaceOnOrderPendingLine::query()
                    ->where('channel', $channel)
                    ->where('order_ref', $orderRef)
                    ->whereNull('resolved_at')
                    ->update(['resolved_at' => now()]);
            }
        });
    }
}
