<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Assign warehouse_item.on_order from active marketplace_on_order_reservations ledger.
 *
 * Never writes warehouse_item.quantity.
 */
class MarketplaceOnOrderLedgerSync
{
    public function __construct(
        private MarketplaceOnOrderActiveReservationSum $activeSum,
    ) {}

    public function ready(): bool
    {
        return $this->activeSum->ready();
    }

    public function activeQty(int $warehouseId, int $itemId): float
    {
        return $this->activeSum->activeQty($warehouseId, $itemId);
    }

    /**
     * Lock warehouse_item and set on_order = active ledger sum for one pair.
     *
     * Call inside an outer DB transaction when mutating reservations in the same pass.
     */
    public function syncPair(int $warehouseId, int $itemId): void
    {
        if (! $this->ready() || $warehouseId <= 0 || $itemId <= 0) {
            return;
        }

        if (! $this->activeSum->isPhysicalWarehouse($warehouseId)) {
            return;
        }

        $target = $this->activeSum->activeQty($warehouseId, $itemId);
        $this->assignOnOrderLocked($warehouseId, $itemId, $target);
    }

    /**
     * @param  list<array{warehouse_id: int, item_id: int}>  $pairs
     */
    public function syncPairs(array $pairs): void
    {
        if ($pairs === [] || ! $this->ready()) {
            return;
        }

        $normalized = [];
        foreach ($pairs as $pair) {
            $whId = (int) ($pair['warehouse_id'] ?? 0);
            $itemId = (int) ($pair['item_id'] ?? 0);
            if ($whId <= 0 || $itemId <= 0) {
                continue;
            }
            $key = $whId.':'.$itemId;
            $normalized[$key] = ['warehouse_id' => $whId, 'item_id' => $itemId];
        }

        if ($normalized === []) {
            return;
        }

        uasort($normalized, function (array $a, array $b): int {
            return [$a['warehouse_id'], $a['item_id']] <=> [$b['warehouse_id'], $b['item_id']];
        });

        DB::transaction(function () use ($normalized): void {
            foreach ($normalized as $pair) {
                $whId = $pair['warehouse_id'];
                $itemId = $pair['item_id'];
                if (! $this->activeSum->isPhysicalWarehouse($whId)) {
                    continue;
                }
                $target = $this->activeSum->activeQty($whId, $itemId);
                $this->assignOnOrderLocked($whId, $itemId, $target);
            }
        });
    }

    /**
     * Maintainer bulk align (dry-run callers compute drift separately).
     *
     * @return array{synced: int, skipped_non_physical: int}
     */
    public function syncScope(?int $warehouseId = null, ?int $itemId = null): array
    {
        $stats = ['synced' => 0, 'skipped_non_physical' => 0];

        if (! $this->ready()) {
            return $stats;
        }

        $physicalIds = $this->activeSum->physicalWarehouseIds($warehouseId);
        if ($physicalIds === []) {
            return $stats;
        }

        $activeSums = $this->activeSum->activeReservationSumByPair($physicalIds, $itemId);
        $keys = collect(array_keys($activeSums));

        if ($itemId !== null && $itemId > 0) {
            foreach ($physicalIds as $whId) {
                $keys->push($itemId.':'.$whId);
            }
        }

        $currentQuery = WarehouseItem::query()
            ->forAvailableStock()
            ->whereIn('warehouse_id', $physicalIds)
            ->select(['warehouse_id', 'item_id', 'on_order']);

        if ($itemId !== null && $itemId > 0) {
            $currentQuery->where('item_id', $itemId);
        }

        foreach ($currentQuery->get() as $row) {
            $keys->push((int) $row->item_id.':'.(int) $row->warehouse_id);
        }

        $pairs = $keys->unique()->map(function (string $key): ?array {
            $parts = explode(':', $key, 2);
            if (count($parts) !== 2) {
                return null;
            }

            return [
                'warehouse_id' => (int) $parts[1],
                'item_id' => (int) $parts[0],
            ];
        })->filter()->values()->all();

        DB::transaction(function () use ($pairs, &$stats): void {
            foreach ($pairs as $pair) {
                $whId = $pair['warehouse_id'];
                $itemId = $pair['item_id'];
                if (! $this->activeSum->isPhysicalWarehouse($whId)) {
                    $stats['skipped_non_physical']++;

                    continue;
                }
                $target = $this->activeSum->activeQty($whId, $itemId);
                $before = $this->lockWarehouseItemOnOrder($whId, $itemId);
                if ($before === null && $target <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                    continue;
                }
                $this->assignOnOrderLocked($whId, $itemId, $target);
                $stats['synced']++;
            }
        });

        return $stats;
    }

    private function assignOnOrderLocked(int $warehouseId, int $itemId, float $target): void
    {
        $target = $this->activeSum->normalizeQty($target);

        $row = $this->lockWarehouseItemOnOrder($warehouseId, $itemId);

        if ($row === null) {
            if ($target <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
                return;
            }

            $attrs = [
                'warehouse_id' => $warehouseId,
                'item_id' => $itemId,
                'quantity' => 0,
                'on_order' => $target,
            ];

            $warehouseType = Addrbook::query()->whereKey($warehouseId)->value('type');
            if ($warehouseType !== null) {
                $attrs['warehouse_type'] = (int) $warehouseType;
            }

            WarehouseItem::query()->create($attrs);

            return;
        }

        $beforeQty = (float) $row->quantity;
        $currentOnOrder = max(0.0, (float) ($row->on_order ?? 0));

        if (abs($currentOnOrder - $target) <= OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
            return;
        }

        $row->on_order = $target;
        $row->save();
        $row->refresh();

        if (abs((float) $row->quantity - $beforeQty) > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON) {
            throw new \RuntimeException('Ledger sync touched warehouse_item.quantity — aborting.');
        }
    }

    private function lockWarehouseItemOnOrder(int $warehouseId, int $itemId): ?WarehouseItem
    {
        if (! Schema::hasTable('warehouse_item') || ! Schema::hasColumn('warehouse_item', 'on_order')) {
            return null;
        }

        return WarehouseItem::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->lockForUpdate()
            ->first();
    }
}