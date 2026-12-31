<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceOnOrderReservation;

/**
 * One order + item is reserved in one gudang only. When the order's gudang changed after it was
 * reserved (and no realign moved the row), the reserve path must move the existing row instead of
 * adding a second one — otherwise on_order (and, with "reserve moves quantity", quantity) is held twice.
 */
class MarketplaceOnOrderReservationWarehouseMove
{
    /**
     * Re-point the order's reservation for this item to $warehouseId when it sits in another gudang.
     * The model events give moved units back to the old gudang and take them from the new one.
     *
     * @return list<array{warehouse_id: int, item_id: int}>|null Pairs to sync, or null when there was nothing to move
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

        $fromWarehouseId = (int) $elsewhere->warehouse_id;
        $elsewhere->update(['warehouse_id' => $warehouseId]);

        return [
            ['warehouse_id' => $fromWarehouseId, 'item_id' => $itemId],
            ['warehouse_id' => $warehouseId, 'item_id' => $itemId],
        ];
    }
}
