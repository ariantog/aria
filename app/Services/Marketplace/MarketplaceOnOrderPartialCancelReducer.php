<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;

/**
 * Partial cancel before the parcel leaves: the marketplace item list now shows fewer units of a SKU
 * than the order reserved (bought 2, cancelled 1).
 *
 * Lowers the ledger row to the new quantity; the model event gives the released units back to
 * warehouse_item.quantity ({@see MarketplaceOnOrderQtyMover}) and the caller re-syncs on_order.
 *
 * Deliberately narrow: only SKUs that are still present in the payload with a LOWER positive total
 * are touched. A SKU missing from the payload is left alone (payloads can be partial); a whole-order
 * cancel is handled by {@see MarketplaceOnOrderCancelRelease}. Runs only while the
 * never after courier handoff ("reserve moves quantity" is permanent).
 */
class MarketplaceOnOrderPartialCancelReducer
{
    public function __construct(
        private MarketplaceOnOrderQtyMover $mover,
        private MarketplaceOnOrderCancelRelease $cancelRelease,
    ) {}

    /**
     * @param  array<int, float>  $incomingQtyByItemId  Total units per Aria item id in the current item list
     * @return list<array{warehouse_id: int, item_id: int}> Pairs whose ledger qty was lowered
     */
    public function reduceToIncoming(string $channel, string $orderRef, int $warehouseId, array $incomingQtyByItemId): array
    {
        if ($incomingQtyByItemId === [] || $warehouseId <= 0 || ! $this->mover->enabled()) {
            return [];
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($channel === '' || $orderRef === '') {
            return [];
        }

        $order = \App\Models\MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->first();
        // After the scan the cron sells the whole order, after handoff / SELL the stock has left: leave the row alone.
        if ($order !== null && ($order->awb_scanned_at !== null || $this->cancelRelease->shouldSkipCancelRelease($order))) {
            return [];
        }

        $reservations = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('item_id', array_map('intval', array_keys($incomingQtyByItemId)))
            ->get();

        $changed = [];
        foreach ($reservations as $reservation) {
            $incoming = round((float) ($incomingQtyByItemId[(int) $reservation->item_id] ?? 0), 2);
            $reserved = (float) $reservation->qty;
            if ($incoming <= 0 || $incoming >= $reserved - MarketplaceOnOrderQtyMover::EPSILON) {
                continue;
            }

            MarketplaceOnOrderMoveHistory::within(
                MarketplaceOnOrderMove::REASON_PARTIAL_CANCEL,
                fn () => $reservation->update(['qty' => $incoming]),
            );
            $changed[] = [
                'warehouse_id' => $warehouseId,
                'item_id' => (int) $reservation->item_id,
            ];
        }

        return $changed;
    }
}
