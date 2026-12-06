<?php

namespace App\Services\Marketplace;

use App\Models\Jubeliosync;
use App\Models\MarketplaceWarehouseSync;
use Illuminate\Support\Facades\Schema;

/**
 * Warehouse / customer addrbook pairs used to bound native marketplace SELL transaction scans.
 */
class OmnichannelPostSellStatsPartyPairs
{
    public function __construct(
        private OmnichannelMarketplaceCustomerResolver $customerResolver,
    ) {}

    /**
     * @param  list<int>|null  $scopedWarehouseIds  When set, only pairs for these gudang (post-sell stats scope).
     * @return list<array{warehouse_id: int, customer_id: int}>
     */
    public function pairsForStatsRecount(?array $scopedWarehouseIds = null): array
    {
        $pairs = [];

        if (Schema::hasTable('marketplace_warehouse_syncs')
            && Schema::hasColumn('marketplace_warehouse_syncs', 'customer_id')) {
            $nativeQuery = MarketplaceWarehouseSync::query()
                ->select('warehouse_id', 'customer_id')
                ->where('warehouse_id', '>', 0)
                ->where('customer_id', '>', 0);

            if ($scopedWarehouseIds !== null && $scopedWarehouseIds !== []) {
                $nativeQuery->whereIn('warehouse_id', $scopedWarehouseIds);
            }

            foreach ($nativeQuery->distinct()->get() as $row) {
                $pairs[] = [
                    'warehouse_id' => (int) $row->warehouse_id,
                    'customer_id' => (int) $row->customer_id,
                ];
            }
        }

        if ((bool) config('marketplace.post_sell.fallback_jubelio_customer', false)
            && Schema::hasTable('jubeliosyncs')) {
            $syncQuery = Jubeliosync::query()
                ->select('warehouse_id', 'customer_id')
                ->where('warehouse_id', '>', 0)
                ->where('customer_id', '>', 0);

            if ($scopedWarehouseIds !== null && $scopedWarehouseIds !== []) {
                $syncQuery->whereIn('warehouse_id', $scopedWarehouseIds);
            }

            foreach ($syncQuery->distinct()->get() as $row) {
                $pairs[] = [
                    'warehouse_id' => (int) $row->warehouse_id,
                    'customer_id' => (int) $row->customer_id,
                ];
            }
        }

        if ($scopedWarehouseIds !== null) {
            foreach ($scopedWarehouseIds as $warehouseId) {
                $warehouseId = (int) $warehouseId;
                if ($warehouseId <= 0) {
                    continue;
                }
                $customerId = $this->customerResolver->customerIdForWarehouse($warehouseId);
                if ($customerId <= 0) {
                    continue;
                }
                $pairs[] = [
                    'warehouse_id' => $warehouseId,
                    'customer_id' => $customerId,
                ];
            }
        }

        return $this->dedupePairs($pairs);
    }

    /**
     * @param  list<array{warehouse_id: int, customer_id: int}>  $pairs
     * @return list<array{warehouse_id: int, customer_id: int}>
     */
    private function dedupePairs(array $pairs): array
    {
        $seen = [];
        $out = [];

        foreach ($pairs as $pair) {
            $key = $pair['warehouse_id'].':'.$pair['customer_id'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $pair;
        }

        return $out;
    }
}