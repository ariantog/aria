<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\WarehouseItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Temporary maintainer tool: set warehouse_item.on_order from active reservation ledger sums.
 *
 * Target semantics (per warehouse_id + item_id, never cross-warehouse):
 *   target = Σ marketplace_on_order_reservations.qty
 *          − Σ rows tied to posted channel orders (stale — sell already posted / on_order released)
 *          − Σ rows tied to cancelled channel orders (terminal cancel — not open commitment)
 *          − Σ rows tied to unposted COMPLETED channel orders (marketplace finished — not open commitment)
 *
 * Does not rebuild from transaction history, does not read or write warehouse_item.quantity.
 * Default apply (--execute) only INCREASES on_order toward target; use --force for decreases/clears.
 */
class OmnichannelOnOrderReconcileService
{
    /** @var list<string> */
    private const CANCELLED_ORDER_STATUSES = [
        'CANCEL',
        'CANCELED',
        'CANCELLED',
        'IN_CANCEL',
    ];

    /** Terminal completed — Shopee, TikTok Shop, and Tokopedia (shared vocabulary). */
    private const COMPLETED_ORDER_STATUSES = [
        'COMPLETED',
    ];

    public function ready(): bool
    {
        return Schema::hasTable('warehouse_item')
            && Schema::hasColumn('warehouse_item', 'on_order')
            && Schema::hasTable('marketplace_on_order_reservations');
    }

    /** Active Σ reservations (physical gudang, minus stale/cancelled) for diagnostics. */
    public function activeReservationQtyTotal(?int $warehouseId = null): float
    {
        if (! $this->ready()) {
            return 0.0;
        }

        $physicalWarehouseIds = $this->physicalWarehouseIds($warehouseId);
        if ($physicalWarehouseIds === []) {
            return 0.0;
        }

        $sums = $this->activeReservationSumByPair($physicalWarehouseIds, null);

        return array_sum($sums);
    }

    /**
     * @return Collection<int, object{
     *     warehouse_id: int,
     *     item_id: int,
     *     item_code: string,
     *     current_on_order: float,
     *     target_on_order: float,
     *     delta: float,
     *     stale_reservation_qty: float,
     *     cancelled_reservation_qty: float,
     *     requires_force: bool,
     * }>
     */
    public function buildDriftRows(?int $warehouseId = null, ?int $itemId = null, ?int $limit = null): Collection
    {
        if (! $this->ready()) {
            return collect();
        }

        $physicalWarehouseIds = $this->physicalWarehouseIds($warehouseId);

        $activeSums = $this->activeReservationSumByPair($physicalWarehouseIds, $itemId);
        $staleSums = $this->staleReservationSumByPair($physicalWarehouseIds, $itemId);
        $cancelledSums = $this->cancelledReservationSumByPair($physicalWarehouseIds, $itemId);
        $currentByPair = $this->currentOnOrderByPair($physicalWarehouseIds, $itemId);

        $keys = collect(array_keys($activeSums))
            ->merge(array_keys($currentByPair))
            ->unique()
            ->values();

        if ($keys->isEmpty()) {
            return collect();
        }

        $itemIds = $keys->map(fn (string $key) => (int) explode(':', $key)[0])->unique()->all();
        $itemCodes = Item::query()->whereIn('id', $itemIds)->pluck('code', 'id');

        $rows = collect();

        foreach ($keys as $key) {
            if (! $this->pairInPhysicalScope($key, $physicalWarehouseIds)) {
                continue;
            }

            [$itemIdInt, $whId] = array_map('intval', explode(':', (string) $key, 2));

            $current = max(0.0, (float) ($currentByPair[$key] ?? 0));
            $target = $this->normalizeQty((float) ($activeSums[$key] ?? 0));
            $stale = (float) ($staleSums[$key] ?? 0);
            $cancelled = (float) ($cancelledSums[$key] ?? 0);
            $delta = $target - $current;

            if (abs($delta) <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                continue;
            }

            $rows->push((object) [
                'warehouse_id' => $whId,
                'item_id' => $itemIdInt,
                'item_code' => (string) ($itemCodes[$itemIdInt] ?? '#'.$itemIdInt),
                'current_on_order' => $current,
                'target_on_order' => $target,
                'delta' => $delta,
                'stale_reservation_qty' => $stale,
                'cancelled_reservation_qty' => $cancelled,
                'requires_force' => $delta < -OmnichannelOnOrderJubelioAuditService::QTY_EPSILON,
            ]);
        }

        $rows = $rows->sortBy([['warehouse_id', 'asc'], ['item_id', 'asc']])->values();

        if ($limit !== null && $limit > 0) {
            $rows = $rows->take($limit)->values();
        }

        return $rows;
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return array{updated: int, created: int, skipped_requires_force: int, skipped_non_physical: int}
     */
    public function applyRows(Collection $rows, bool $allowDecrease = false): array
    {
        $stats = [
            'updated' => 0,
            'created' => 0,
            'skipped_requires_force' => 0,
            'skipped_non_physical' => 0,
        ];

        return DB::transaction(function () use ($rows, $allowDecrease, &$stats) {
            foreach ($rows as $row) {
                $whId = (int) $row->warehouse_id;
                $itemId = (int) $row->item_id;
                $current = max(0.0, (float) ($row->current_on_order ?? 0));
                $target = $this->normalizeQty((float) ($row->target_on_order ?? 0));

                if (! $this->isPhysicalWarehouse($whId)) {
                    $stats['skipped_non_physical']++;

                    continue;
                }

                if (! $allowDecrease && $target < $current - OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                    $stats['skipped_requires_force']++;

                    continue;
                }

                if (abs($target - $current) <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                    continue;
                }

                $existing = WarehouseItem::query()
                    ->forAvailableStock()
                    ->where('warehouse_id', $whId)
                    ->where('item_id', $itemId)
                    ->lockForUpdate()
                    ->first();

                if ($existing === null) {
                    if ($target <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                        continue;
                    }

                    WarehouseItem::query()->create([
                        'warehouse_id' => $whId,
                        'item_id' => $itemId,
                        'quantity' => 0,
                        'on_order' => $target,
                    ]);
                    $stats['created']++;

                    continue;
                }

                $beforeQty = (float) $existing->quantity;
                $existing->on_order = $target;
                $existing->save();

                $existing->refresh();
                if (abs((float) $existing->quantity - $beforeQty) > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                    throw new \RuntimeException('Reconcile touched warehouse_item.quantity — aborting.');
                }

                $stats['updated']++;
            }

            return $stats;
        });
    }

    private function normalizeQty(float $qty): float
    {
        return max(0.0, round($qty, 2));
    }

    /**
     * Active = total − stale (posted) − cancelled − completed (unposted terminal COMPLETED).
     *
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    private function activeReservationSumByPair(array $physicalWarehouseIds, ?int $itemId): array
    {
        if ($physicalWarehouseIds === []) {
            return [];
        }

        $totals = $this->reservationTotalSumByPair($physicalWarehouseIds, $itemId);
        $stale = $this->staleReservationSumByPair($physicalWarehouseIds, $itemId);
        $cancelled = $this->cancelledReservationSumByPair($physicalWarehouseIds, $itemId);
        $completed = $this->completedReservationSumByPair($physicalWarehouseIds, $itemId);

        $out = [];
        foreach (array_keys($totals) as $key) {
            $active = (float) ($totals[$key] ?? 0)
                - (float) ($stale[$key] ?? 0)
                - (float) ($cancelled[$key] ?? 0)
                - (float) ($completed[$key] ?? 0);
            $active = $this->normalizeQty($active);
            if ($active > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                $out[$key] = $active;
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    private function reservationTotalSumByPair(array $physicalWarehouseIds, ?int $itemId): array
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
     * Posted native/Jubelio sell — matches audit stale definition (on_order should have been released).
     *
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    private function staleReservationSumByPair(array $physicalWarehouseIds, ?int $itemId): array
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
    private function cancelledReservationSumByPair(array $physicalWarehouseIds, ?int $itemId): array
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
            ->whereIn(DB::raw('UPPER(o.order_status)'), self::CANCELLED_ORDER_STATUSES)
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
     * Unposted marketplace COMPLETED — commitment ended; observer may not have run on historical rows.
     *
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    private function completedReservationSumByPair(array $physicalWarehouseIds, ?int $itemId): array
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
     * All physical warehouse pairs (includes on_order = 0) — keys item_id:warehouse_id.
     *
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    private function currentOnOrderByPair(array $physicalWarehouseIds, ?int $itemId): array
    {
        if ($physicalWarehouseIds === []) {
            return [];
        }

        $query = WarehouseItem::query()
            ->forAvailableStock()
            ->whereIn('warehouse_id', $physicalWarehouseIds)
            ->select(['warehouse_id', 'item_id', 'on_order']);

        if ($itemId !== null && $itemId > 0) {
            $query->where('item_id', $itemId);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $key = (int) $row->item_id.':'.(int) $row->warehouse_id;
            $out[$key] = max(0.0, (float) ($row->on_order ?? 0));
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    private function physicalWarehouseIds(?int $warehouseId): array
    {
        $query = Addrbook::query()
            ->where('type', Addrbook::TYPE_WAREHOUSE);

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->whereKey($warehouseId);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function isPhysicalWarehouse(int $warehouseId): bool
    {
        if ($warehouseId <= 0) {
            return false;
        }

        return Addrbook::query()
            ->whereKey($warehouseId)
            ->where('type', Addrbook::TYPE_WAREHOUSE)
            ->exists();
    }

    /**
     * @param  list<int>  $physicalWarehouseIds
     */
    private function pairInPhysicalScope(string $key, array $physicalWarehouseIds): bool
    {
        $parts = explode(':', $key, 2);
        if (count($parts) !== 2) {
            return false;
        }

        $whId = (int) $parts[1];

        return in_array($whId, $physicalWarehouseIds, true);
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