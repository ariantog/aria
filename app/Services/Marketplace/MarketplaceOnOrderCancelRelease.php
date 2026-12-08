<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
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

        DB::transaction(function () use ($reservations): void {
            foreach ($reservations as $reservation) {
                $qty = (float) $reservation->qty;
                if ($qty > 0) {
                    WarehouseItem::applyOnOrderDelta(
                        (int) $reservation->warehouse_id,
                        (int) $reservation->item_id,
                        -$qty,
                    );
                }

                $reservation->delete();
            }
        });
    }
}