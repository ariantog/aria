<?php

namespace App\Services\Marketplace;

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
    public function __construct(
        private MarketplaceOnOrderActiveReservationSum $activeReservationSum,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
    ) {}

    public function ready(): bool
    {
        return $this->ledgerSync->ready();
    }

    /** Active Σ reservations (physical gudang, minus stale/cancelled) for diagnostics. */
    public function activeReservationQtyTotal(?int $warehouseId = null): float
    {
        if (! $this->ready()) {
            return 0.0;
        }

        $physicalWarehouseIds = $this->activeReservationSum->physicalWarehouseIds($warehouseId);
        if ($physicalWarehouseIds === []) {
            return 0.0;
        }

        $sums = $this->activeReservationSum->activeReservationSumByPair($physicalWarehouseIds, null);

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
     *     physical_qty: float,
     *     requires_force: bool,
     * }>
     */
    public function buildDriftRows(?int $warehouseId = null, ?int $itemId = null, ?int $limit = null): Collection
    {
        if (! $this->ready()) {
            return collect();
        }

        $physicalWarehouseIds = $this->activeReservationSum->physicalWarehouseIds($warehouseId);

        $activeSums = $this->activeReservationSum->activeReservationSumByPair($physicalWarehouseIds, $itemId);
        $staleSums = $this->activeReservationSum->staleReservationSumByPair($physicalWarehouseIds, $itemId);
        $cancelledSums = $this->activeReservationSum->cancelledReservationSumByPair($physicalWarehouseIds, $itemId);
        $currentByPair = $this->currentOnOrderByPair($physicalWarehouseIds, $itemId);
        $physicalByPair = $this->physicalQtyByPair($physicalWarehouseIds, $itemId);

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
            $target = $this->activeReservationSum->normalizeQty((float) ($activeSums[$key] ?? 0));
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
                'physical_qty' => max(0.0, (float) ($physicalByPair[$key] ?? 0)),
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
                $target = $this->activeReservationSum->normalizeQty((float) ($row->target_on_order ?? 0));

                if (! $this->activeReservationSum->isPhysicalWarehouse($whId)) {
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

                $hadRow = WarehouseItem::query()
                    ->where('warehouse_id', $whId)
                    ->where('item_id', $itemId)
                    ->exists();

                $this->ledgerSync->syncPair($whId, $itemId);

                if ($hadRow) {
                    $stats['updated']++;
                } else {
                    $stats['created']++;
                }
            }

            return $stats;
        });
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
     * Physical warehouse_item.quantity by item_id:warehouse_id key.
     *
     * @param  list<int>  $physicalWarehouseIds
     * @return array<string, float>
     */
    private function physicalQtyByPair(array $physicalWarehouseIds, ?int $itemId): array
    {
        if ($physicalWarehouseIds === []) {
            return [];
        }

        $query = WarehouseItem::query()
            ->forAvailableStock()
            ->whereIn('warehouse_id', $physicalWarehouseIds)
            ->select(['warehouse_id', 'item_id', 'quantity']);

        if ($itemId !== null && $itemId > 0) {
            $query->where('item_id', $itemId);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $key = (int) $row->item_id.':'.(int) $row->warehouse_id;
            $out[$key] = max(0.0, (float) ($row->quantity ?? 0));
        }

        return $out;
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
}