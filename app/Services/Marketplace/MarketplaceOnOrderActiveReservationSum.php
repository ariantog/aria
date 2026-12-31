<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared active reservation Σ per (warehouse_id, item_id) for ledger sync and reconcile drift.
 *
 * Active = reservation totals − stale (posted) − terminal cancel − unposted COMPLETED.
 */
class MarketplaceOnOrderActiveReservationSum
{
    /** Terminal marketplace cancel only — not Shopee {@see IN_CANCEL} / Request Batal. */
    /** @var list<string> */
    private const TERMINAL_CANCELLED_ORDER_STATUSES = [
        'CANCEL',
        'CANCELED',
        'CANCELLED',
    ];

    /** @var list<string> */
    private const COMPLETED_ORDER_STATUSES = [
        'COMPLETED',
    ];

    public function ready(): bool
    {
        return Schema::hasTable('warehouse_item')
            && Schema::hasColumn('warehouse_item', 'on_order')
            && Schema::hasTable('marketplace_on_order_reservations');
    }

    public function activeQty(int $warehouseId, int $itemId): float
    {
        if ($warehouseId <= 0 || $itemId <= 0 || ! $this->ready()) {
            return 0.0;
        }

        if (! $this->isPhysicalWarehouse($warehouseId)) {
            return 0.0;
        }

        $sums = $this->activeReservationSumByPair([$warehouseId], $itemId);
        $key = $itemId.':'.$warehouseId;

        return $this->normalizeQty((float) ($sums[$key] ?? 0));
    }

    /**
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float> Keys item_id:warehouse_id
     */
    public function activeReservationSumByPair(array $physicalWarehouseIds, ?int $itemId = null): array
    {
        if (! $this->ready() || $physicalWarehouseIds === []) {
            return [];
        }

        $totals = $this->reservationTotalSumByPair($physicalWarehouseIds, $itemId);
        $stale = $this->staleReservationSumByPair($physicalWarehouseIds, $itemId);
        $cancelled = $this->cancelledReservationSumByPair($physicalWarehouseIds, $itemId);
        $completed = $this->completedReservationSumByPair($physicalWarehouseIds, $itemId);
        // Units an inactive row (posted / cancelled / completed order) already took out of
        // warehouse_item.quantity are still out of quantity until that row is released, so they
        // stay visible in on_order. Always 0 for rows reserved under the old rule (qty_moved = 0).
        $movedInactive = $this->inactiveMovedSumByPair($physicalWarehouseIds, $itemId);

        $out = [];
        foreach (array_keys($totals) as $key) {
            $active = (float) ($totals[$key] ?? 0)
                - (float) ($stale[$key] ?? 0)
                - (float) ($cancelled[$key] ?? 0)
                - (float) ($completed[$key] ?? 0)
                + (float) ($movedInactive[$key] ?? 0);
            $active = $this->normalizeQty($active);
            if ($active > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                $out[$key] = $active;
            }
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    public function physicalWarehouseIds(?int $warehouseId = null): array
    {
        $query = Addrbook::query()
            ->where('type', Addrbook::TYPE_WAREHOUSE);

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->whereKey($warehouseId);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function isPhysicalWarehouse(int $warehouseId): bool
    {
        if ($warehouseId <= 0) {
            return false;
        }

        return Addrbook::query()
            ->whereKey($warehouseId)
            ->where('type', Addrbook::TYPE_WAREHOUSE)
            ->exists();
    }

    public function normalizeQty(float $qty): float
    {
        return max(0.0, round($qty, 2));
    }

    /**
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    public function staleReservationSumByPair(array $physicalWarehouseIds, ?int $itemId): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return [];
        }

        $query = DB::table('marketplace_on_order_reservations as r')
            ->join('marketplace_channel_orders as o', function ($join) {
                $join->on('o.channel', '=', 'r.channel')
                    ->on('o.order_ref', '=', 'r.order_ref');
            })
            ->whereIn('r.warehouse_id', $physicalWarehouseIds)
            ->where(function ($q) {
                $q->where('o.posted_transaction_id', '>', 0);
                if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
                    $q->orWhereNotNull('o.posted_at');
                }
            })
            ->select([
                'r.warehouse_id',
                'r.item_id',
                DB::raw('SUM(r.qty) as stale_qty'),
            ])
            ->groupBy('r.warehouse_id', 'r.item_id');

        if ($itemId !== null && $itemId > 0) {
            $query->where('r.item_id', $itemId);
        }

        return $this->sumRowsToPairMap($query->get(), 'stale_qty');
    }

    /**
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    public function cancelledReservationSumByPair(array $physicalWarehouseIds, ?int $itemId): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return [];
        }

        $query = DB::table('marketplace_on_order_reservations as r')
            ->join('marketplace_channel_orders as o', function ($join) {
                $join->on('o.channel', '=', 'r.channel')
                    ->on('o.order_ref', '=', 'r.order_ref');
            })
            ->whereIn('r.warehouse_id', $physicalWarehouseIds)
            ->where(function ($q) {
                $q->where('o.posted_transaction_id', '<=', 0)
                    ->orWhereNull('o.posted_transaction_id');
                if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
                    $q->whereNull('o.posted_at');
                }
            })
            ->whereIn(
                DB::raw("UPPER(REPLACE(TRIM(o.order_status), ' ', '_'))"),
                self::TERMINAL_CANCELLED_ORDER_STATUSES,
            )
            ->select([
                'r.warehouse_id',
                'r.item_id',
                DB::raw('SUM(r.qty) as cancelled_qty'),
            ])
            ->groupBy('r.warehouse_id', 'r.item_id');

        if ($itemId !== null && $itemId > 0) {
            $query->where('r.item_id', $itemId);
        }

        return $this->sumRowsToPairMap($query->get(), 'cancelled_qty');
    }

    /**
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    public function completedReservationSumByPair(array $physicalWarehouseIds, ?int $itemId): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return [];
        }

        $query = DB::table('marketplace_on_order_reservations as r')
            ->join('marketplace_channel_orders as o', function ($join) {
                $join->on('o.channel', '=', 'r.channel')
                    ->on('o.order_ref', '=', 'r.order_ref');
            })
            ->whereIn('r.warehouse_id', $physicalWarehouseIds)
            ->where(function ($q) {
                $q->where('o.posted_transaction_id', '<=', 0)
                    ->orWhereNull('o.posted_transaction_id');
                if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
                    $q->whereNull('o.posted_at');
                }
            })
            ->whereIn(DB::raw('UPPER(o.order_status)'), self::COMPLETED_ORDER_STATUSES)
            ->select([
                'r.warehouse_id',
                'r.item_id',
                DB::raw('SUM(r.qty) as completed_qty'),
            ])
            ->groupBy('r.warehouse_id', 'r.item_id');

        if ($itemId !== null && $itemId > 0) {
            $query->where('r.item_id', $itemId);
        }

        return $this->sumRowsToPairMap($query->get(), 'completed_qty');
    }

    /**
     * Σ qty_moved of reservation rows that {@see activeReservationSumByPair()} treats as inactive
     * (order posted, terminal cancelled, or completed). Mirrors the three exclusion queries above.
     *
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    public function inactiveMovedSumByPair(array $physicalWarehouseIds, ?int $itemId): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_on_order_reservations', 'qty_moved')) {
            return [];
        }

        $query = DB::table('marketplace_on_order_reservations as r')
            ->join('marketplace_channel_orders as o', function ($join) {
                $join->on('o.channel', '=', 'r.channel')
                    ->on('o.order_ref', '=', 'r.order_ref');
            })
            ->whereIn('r.warehouse_id', $physicalWarehouseIds)
            ->where('r.qty_moved', '>', 0)
            ->where(function ($q) {
                $q->where('o.posted_transaction_id', '>', 0);
                if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
                    $q->orWhereNotNull('o.posted_at');
                }
                $q->orWhereIn(
                    DB::raw("UPPER(REPLACE(TRIM(o.order_status), ' ', '_'))"),
                    self::TERMINAL_CANCELLED_ORDER_STATUSES,
                )->orWhereIn(DB::raw('UPPER(o.order_status)'), self::COMPLETED_ORDER_STATUSES);
            })
            ->select([
                'r.warehouse_id',
                'r.item_id',
                DB::raw('SUM(r.qty_moved) as moved_inactive_qty'),
            ])
            ->groupBy('r.warehouse_id', 'r.item_id');

        if ($itemId !== null && $itemId > 0) {
            $query->where('r.item_id', $itemId);
        }

        return $this->sumRowsToPairMap($query->get(), 'moved_inactive_qty');
    }

    /**
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    public function reservationTotalSumByPair(array $physicalWarehouseIds, ?int $itemId): array
    {
        $query = DB::table('marketplace_on_order_reservations')
            ->whereIn('warehouse_id', $physicalWarehouseIds)
            ->select([
                'warehouse_id',
                'item_id',
                DB::raw('SUM(qty) as reservations_sum'),
            ])
            ->groupBy('warehouse_id', 'item_id');

        if ($itemId !== null && $itemId > 0) {
            $query->where('item_id', $itemId);
        }

        return $this->sumRowsToPairMap($query->get(), 'reservations_sum');
    }

    /**
     * @param  iterable<int, object>  $rows
     * @return array<string, float>
     */
    private function sumRowsToPairMap(iterable $rows, string $valueColumn): array
    {
        $out = [];
        foreach ($rows as $row) {
            $key = (int) $row->item_id.':'.(int) $row->warehouse_id;
            $out[$key] = max(0.0, (float) ($row->{$valueColumn} ?? 0));
        }

        return $out;
    }
}
