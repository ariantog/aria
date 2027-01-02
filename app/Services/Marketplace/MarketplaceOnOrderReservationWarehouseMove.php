<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;

/**
 * One order + item is reserved in one gudang only. When the order's gudang changed after it was
 * reserved (and no realign moved the row), the reserve path must move the existing row instead of
 * adding a second one — otherwise on_order (and, with "reserve moves quantity", quantity) is held twice.
 */
class MarketplaceOnOrderReservationWarehouseMove
{
    /**
     * The gudang a reserve call must use: the order's own (locked) gudang when it is mapped, else the
     * one the caller resolved from the payload. Reservations follow the order — PRs #1534, #1538, #1546, #1561.
     */
    public function reserveWarehouseId(string $channel, string $orderRef, int $callerWarehouseId): int
    {
        $orderWarehouseId = (int) (MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->value('aria_warehouse_id') ?? 0);

        return $orderWarehouseId > 0 ? $orderWarehouseId : $callerWarehouseId;
    }

    /**
     * Re-point the order's reservation for this item to $warehouseId when it sits in another gudang.
     * The model events give moved units back to the old gudang and take them from the new one.
     *
     * @return list<array{warehouse_id: int, item_id: int}>|null Pairs to sync (empty: reserved elsewhere and left there), or null when the order has no reservation for the item yet
     */
    public function moveFromOtherWarehouse(string $channel, string $orderRef, int $warehouseId, int $itemId): ?array
    {
        if ($warehouseId <= 0 || $itemId <= 0) {
            return null;
        }

        $elsewhere = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('item_id', $itemId)
            ->where('warehouse_id', '!=', $warehouseId)
            ->orderBy('id')
            ->first();

        if ($elsewhere === null) {
            return null;
        }

        // The order's own gudang is the truth (pickup realign keeps the reservation there). A caller
        // that names a different gudang — e.g. a late webhook still carrying the old pickup — must
        // neither pull the reservation back nor add a second row.
        $orderWarehouseId = (int) (MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->value('aria_warehouse_id') ?? 0);
        if ($orderWarehouseId > 0 && $orderWarehouseId !== $warehouseId) {
            return [];
        }

        $fromWarehouseId = (int) $elsewhere->warehouse_id;
        MarketplaceOnOrderMoveHistory::within(
            MarketplaceOnOrderMove::REASON_WAREHOUSE_CHANGED,
            fn () => $elsewhere->update(['warehouse_id' => $warehouseId]),
        );

        return [
            ['warehouse_id' => $fromWarehouseId, 'item_id' => $itemId],
            ['warehouse_id' => $warehouseId, 'item_id' => $itemId],
        ];
    }
}
