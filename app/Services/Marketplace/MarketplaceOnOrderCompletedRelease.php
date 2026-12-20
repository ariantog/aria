<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use App\Services\WarehouseOnOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Release on_order reservations when a channel order reaches terminal COMPLETED.
 *
 * Unposted orders: delete ledger rows and decrement warehouse_item.on_order (like cancel).
 * Already-posted orders: delete leftover ledger only — physical sell path should have reduced on_order.
 */
class MarketplaceOnOrderCompletedRelease
{
    public function __construct(
        private WarehouseOnOrderService $warehouseOnOrder,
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

        $decrementColumn = ! $this->orderAlreadyPosted($order);

        DB::transaction(function () use ($reservations, $decrementColumn): void {
            foreach ($reservations as $reservation) {
                $qty = (float) $reservation->qty;
                if ($decrementColumn && $qty > 0) {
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

    /**
     * Same posted semantics as reconcile stale rows ({@see OmnichannelOnOrderReconcileService::staleReservationSumByPair}).
     */
    private function orderAlreadyPosted(MarketplaceChannelOrder $order): bool
    {
        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')
            && $order->posted_at !== null) {
            return true;
        }

        return false;
    }
}