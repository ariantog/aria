<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The ONLY writer that moves stock between warehouse_item.quantity and a marketplace reservation.
 *
 * Each ledger row (marketplace_on_order_reservations) records in qty_moved how many of its units
 * were taken out of warehouse_item.quantity. Rules:
 *
 * - take: quantity -= n, qty_moved += n (never below zero quantity: takes what exists, the rest stays short)
 * - give back: quantity += n, qty_moved -= n (cancel, link removal, pickup move, or the SELL post that
 *   then deducts quantity through the normal transaction path)
 * - 0 <= qty_moved <= qty on every row
 *
 * warehouse_item.on_order is still assigned from the ledger by {@see MarketplaceOnOrderLedgerSync};
 * this class never writes on_order. items.qty (cached total) follows every move.
 *
 * Every take and give-back also writes one line of history ({@see MarketplaceOnOrderMoveHistory}),
 * in the same transaction and under the same locks. The history decides nothing.
 *
 * Called from the {@see MarketplaceOnOrderReservation} model events, so every create / qty change /
 * delete of a ledger row goes through here.
 */
class MarketplaceOnOrderQtyMover
{
    public const EPSILON = 0.0001;

    private static ?bool $columnReady = null;

    public static function flushColumnCache(): void
    {
        self::$columnReady = null;
    }

    public function columnReady(): bool
    {
        // Cache only a positive answer: a long-running worker must notice the column after migrate.
        if (self::$columnReady !== true) {
            self::$columnReady = Schema::hasTable('marketplace_on_order_reservations')
                && Schema::hasColumn('marketplace_on_order_reservations', 'qty_moved');
        }

        return self::$columnReady === true;
    }

    public function enabled(): bool
    {
        return $this->columnReady();
    }

    /**
     * Ledger row was created or its qty changed.
     *
     * Qty lowered below qty_moved (partial cancel, partial SELL consume) always gives the excess back.
     * Qty above qty_moved takes the difference (the rule is permanent; there is no switch).
     */
    public function afterReservationSaved(MarketplaceOnOrderReservation $reservation): void
    {
        if (! $this->columnReady()) {
            return;
        }

        // Read stored values: the model instance may have been loaded before another mover ran.
        $stored = DB::table('marketplace_on_order_reservations')
            ->where('id', $reservation->getKey())
            ->first(['qty', 'qty_moved']);
        if ($stored === null) {
            return;
        }

        $qty = max(0.0, (float) $stored->qty);
        $moved = max(0.0, (float) $stored->qty_moved);

        if ($moved > $qty + self::EPSILON) {
            $this->giveBack($reservation, $moved - $qty, keepReserved: true);

            return;
        }

        if ($qty > $moved + self::EPSILON) {
            $this->topUp($reservation);
            $this->refreshOrderShortFlag($reservation);
        }
    }

    /**
     * A reservation that could not take all its units marks the order "Stok kurang" on the order
     * list ({@see MarketplaceChannelOrderWorkflowResolver::computePatch()}).
     */
    private function refreshOrderShortFlag(MarketplaceOnOrderReservation $reservation): void
    {
        $channel = (string) $reservation->channel;
        $orderRef = (string) $reservation->order_ref;
        if ($this->shortLinesForOrder($channel, $orderRef) === []) {
            return;
        }

        DB::afterCommit(function () use ($channel, $orderRef): void {
            app(MarketplaceChannelOrderWorkflowResolver::class)->refreshByOrderRef($channel, $orderRef);
        });
    }

    /**
     * Ledger row is about to be deleted: everything it took goes back to quantity.
     */
    public function beforeReservationDeleted(MarketplaceOnOrderReservation $reservation): void
    {
        if (! $this->columnReady()) {
            return;
        }

        $moved = max(0.0, (float) DB::table('marketplace_on_order_reservations')
            ->where('id', $reservation->getKey())
            ->value('qty_moved'));
        if ($moved > self::EPSILON) {
            $this->giveBack($reservation, $moved);
        }
    }

    /**
     * Take the not-yet-moved part of this reservation out of quantity (as much as the shelf has).
     * Called by the model events and by the conversion command.
     *
     * @return float Units taken now.
     */
    public function topUp(MarketplaceOnOrderReservation $reservation): float
    {
        return $this->topUpDetailed($reservation)['taken'];
    }

    /**
     * Same as {@see topUp()} with the before / after numbers read under the row lock (conversion log).
     *
     * @return array{taken: float, quantity_before: ?float, quantity_after: ?float, moved_before: float, moved_after: float}
     */
    public function topUpDetailed(MarketplaceOnOrderReservation $reservation): array
    {
        $nothing = [
            'taken' => 0.0,
            'quantity_before' => null,
            'quantity_after' => null,
            'moved_before' => max(0.0, (float) ($reservation->qty_moved ?? 0)),
            'moved_after' => max(0.0, (float) ($reservation->qty_moved ?? 0)),
        ];

        if (! $this->columnReady() || ! $reservation->exists) {
            return $nothing;
        }

        $warehouseId = (int) $reservation->warehouse_id;
        $itemId = (int) $reservation->item_id;
        if (! $this->pairMovesQty($warehouseId, $itemId)) {
            return $nothing;
        }

        return DB::transaction(function () use ($reservation, $warehouseId, $itemId, $nothing): array {
            $row = WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->lockForUpdate()
                ->first();
            if ($row === null) {
                return $nothing;
            }

            $current = $this->freshMovedAndQty($reservation);
            if ($current === null) {
                return $nothing;
            }

            $quantityBefore = (float) $row->quantity;
            $result = [
                'taken' => 0.0,
                'quantity_before' => $quantityBefore,
                'quantity_after' => $quantityBefore,
                'moved_before' => $current['moved'],
                'moved_after' => $current['moved'],
            ];

            $want = round($current['qty'] - $current['moved'], 2);
            $take = round(min($want, max(0.0, $quantityBefore)), 2);
            if ($take <= self::EPSILON) {
                return $result;
            }

            $row->quantity = $quantityBefore - $take;
            $row->save();
            $this->adjustItemCachedQty($itemId, -$take);
            $this->writeMoved($reservation, $current['moved'] + $take);

            $result['taken'] = $take;
            $result['quantity_after'] = $quantityBefore - $take;
            $result['moved_after'] = round($current['moved'] + $take, 2);

            app(MarketplaceOnOrderMoveHistory::class)->record(
                $reservation,
                $warehouseId,
                $itemId,
                $take,
                $quantityBefore,
                $result['quantity_after'],
                $current['moved'],
                $result['moved_after'],
                $reservation->wasRecentlyCreated
                    ? MarketplaceOnOrderMove::REASON_RESERVED
                    : MarketplaceOnOrderMove::REASON_TOPPED_UP,
            );

            return $result;
        });
    }

    /**
     * Return up to $units of this reservation's moved stock to quantity.
     *
     * Two processes can handle the same order at the same moment (two pushes for one cancel, a push
     * and the cron). Whatever the caller read before is stale by the time the stock row is locked, so
     * the amount is decided again from the stored row under that lock: a row that is gone gives nothing
     * (whoever deleted it gave its units back), and with $keepReserved only the part above the row's
     * current qty goes back (a lowered qty, e.g. a partial cancel).
     *
     * @return float Units given back now.
     */
    public function giveBack(MarketplaceOnOrderReservation $reservation, float $units, bool $keepReserved = false): float
    {
        if (! $this->columnReady() || $units <= self::EPSILON) {
            return 0.0;
        }

        // The pair the units were taken from (a row is never re-pointed, but stay safe on edits).
        $warehouseId = (int) ($reservation->getOriginal('warehouse_id') ?? $reservation->warehouse_id);
        $itemId = (int) ($reservation->getOriginal('item_id') ?? $reservation->item_id);
        if ($warehouseId <= 0 || $itemId <= 0) {
            return 0.0;
        }

        return (float) DB::transaction(function () use ($reservation, $units, $keepReserved, $warehouseId, $itemId): float {
            // Lock the stock row first (same order as topUp) so concurrent movers cannot deadlock.
            WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->lockForUpdate()
                ->first();

            $current = $this->freshMovedAndQty($reservation);
            if ($current === null) {
                // Deleted by another process while this one waited for the lock: already given back.
                return 0.0;
            }

            $moved = $current['moved'];
            $available = $keepReserved ? max(0.0, $moved - $current['qty']) : $moved;

            $give = round(min($units, $available), 2);
            if ($give <= self::EPSILON) {
                return 0.0;
            }

            $stockRow = WarehouseItem::applyDelta($warehouseId, $itemId, $give);
            $this->adjustItemCachedQty($itemId, $give);
            $this->writeMoved($reservation, $moved - $give);

            $quantityAfter = (float) $stockRow->quantity;
            app(MarketplaceOnOrderMoveHistory::class)->record(
                $reservation,
                $warehouseId,
                $itemId,
                -$give,
                $quantityAfter - $give,
                $quantityAfter,
                $moved,
                round($moved - $give, 2),
                MarketplaceOnOrderMove::REASON_RELEASED,
            );

            return $give;
        });
    }

    /**
     * Units of this pair that sit in on_order AND are already out of quantity (all orders).
     */
    public function movedSum(int $warehouseId, int $itemId): float
    {
        if (! $this->columnReady() || $warehouseId <= 0 || $itemId <= 0) {
            return 0.0;
        }

        return max(0.0, (float) DB::table('marketplace_on_order_reservations')
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->sum('qty_moved'));
    }

    /**
     * Units one order already holds for this pair — they count as available stock for that order's SELL.
     */
    public function movedForOrder(string $channel, string $orderRef, int $warehouseId, int $itemId): float
    {
        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if (! $this->columnReady() || $channel === '' || $orderRef === '' || $warehouseId <= 0 || $itemId <= 0) {
            return 0.0;
        }

        return max(0.0, (float) DB::table('marketplace_on_order_reservations')
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->sum('qty_moved'));
    }

    /**
     * Lines of one order that the shelf cannot cover: the reservation still needs units
     * (qty − qty_moved) and warehouse_item.quantity has fewer than that.
     *
     * @return list<array{item_id: int, warehouse_id: int, sku: string, reserved: float, moved: float, available: float, short: float}>
     */
    public function shortLinesForOrder(string $channel, string $orderRef): array
    {
        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($channel === '' || $orderRef === '' || ! $this->enabled()) {
            return [];
        }

        $rows = DB::table('marketplace_on_order_reservations')
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->whereColumn('qty_moved', '<', 'qty')
            ->orderBy('id')
            ->get(['warehouse_id', 'item_id', 'qty', 'qty_moved']);

        $short = [];
        foreach ($rows as $row) {
            $warehouseId = (int) $row->warehouse_id;
            $itemId = (int) $row->item_id;
            if (! $this->pairMovesQty($warehouseId, $itemId)) {
                continue;
            }

            $need = round((float) $row->qty - (float) $row->qty_moved, 2);
            $available = max(0.0, (float) (WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->value('quantity') ?? 0));
            if ($need <= self::EPSILON || $available >= $need - self::EPSILON) {
                continue;
            }

            $short[] = [
                'item_id' => $itemId,
                'warehouse_id' => $warehouseId,
                'sku' => (string) (Item::query()->whereKey($itemId)->value('code') ?? '#'.$itemId),
                'reserved' => (float) $row->qty,
                'moved' => (float) $row->qty_moved,
                'available' => $available,
                'short' => round($need - $available, 2),
            ];
        }

        return $short;
    }

    /**
     * on_order units that are NOT yet out of quantity (old-rule reservations, short reservations,
     * manual on_order). Listing sellable = quantity − this − buffer.
     */
    public function unmovedOnOrder(int $warehouseId, int $itemId, float $onOrder): float
    {
        return max(0.0, $onOrder - $this->movedSum($warehouseId, $itemId));
    }

    private function pairMovesQty(int $warehouseId, int $itemId): bool
    {
        if ($warehouseId <= 0 || $itemId <= 0) {
            return false;
        }

        $physical = Addrbook::withTrashed()
            ->whereKey($warehouseId)
            ->where('type', Addrbook::TYPE_WAREHOUSE)
            ->exists();
        if (! $physical) {
            return false;
        }

        $item = Item::query()->find($itemId);

        return $item !== null && $item->tracksInventory();
    }

    /**
     * @return array{qty: float, moved: float}|null Null when the row no longer exists.
     */
    private function freshMovedAndQty(MarketplaceOnOrderReservation $reservation): ?array
    {
        $fresh = DB::table('marketplace_on_order_reservations')
            ->where('id', $reservation->getKey())
            ->lockForUpdate()
            ->first(['qty', 'qty_moved']);

        if ($fresh === null) {
            return null;
        }

        return [
            'qty' => max(0.0, (float) $fresh->qty),
            'moved' => max(0.0, (float) $fresh->qty_moved),
        ];
    }

    private function writeMoved(MarketplaceOnOrderReservation $reservation, float $moved): void
    {
        $moved = max(0.0, round($moved, 2));

        DB::table('marketplace_on_order_reservations')
            ->where('id', $reservation->getKey())
            ->update(['qty_moved' => $moved]);

        $reservation->setAttribute('qty_moved', $moved);
        $reservation->syncOriginalAttribute('qty_moved');
    }

    private function adjustItemCachedQty(int $itemId, float $delta): void
    {
        if (abs($delta) <= self::EPSILON) {
            return;
        }

        $query = Item::query()->whereKey($itemId);
        if ($delta > 0) {
            $query->increment('qty', $delta);
        } else {
            $query->decrement('qty', -$delta);
        }
    }
}
