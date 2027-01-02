<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;
use App\Services\WarehouseOnOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clean up on_order reservations when a channel order reaches terminal COMPLETED.
 *
 * With a SELL: leftover ledger rows are deleted. Without a SELL the rows stay: the parcel left the
 * warehouse, so its units must not go back to warehouse_item.quantity. The SELL posted later (cron, Post
 * SELL, or typed in by hand) consumes the reservation and deducts the units once.
 */
class MarketplaceOnOrderCompletedRelease
{
    public function __construct(
        private WarehouseOnOrderService $warehouseOnOrder,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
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

        // FLEXI never holds on_order (its SELL comes from the FLEXI gudang), so a row there is a leftover.
        $delete = $this->sellPostGuard->nativeAlreadyPosted($order)
            || $this->flexiSellWarehouseResolver->flexiShopIdForOrder($order) > 0;

        DB::transaction(function () use ($reservations, $delete): void {
            $pairs = [];

            foreach ($reservations as $reservation) {
                $pairs[] = [
                    'warehouse_id' => (int) $reservation->warehouse_id,
                    'item_id' => (int) $reservation->item_id,
                ];
                if ($delete) {
                    MarketplaceOnOrderMoveHistory::within(
                        MarketplaceOnOrderMove::REASON_FINISHED,
                        fn () => $reservation->delete(),
                    );
                }
            }

            if ($this->ledgerSync->ready()) {
                foreach ($pairs as $pair) {
                    $this->ledgerSync->syncPair($pair['warehouse_id'], $pair['item_id']);
                }
            }
        });
    }
}
