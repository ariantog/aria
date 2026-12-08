<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotCatalog;
use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotRefresher;
use App\Services\Marketplace\OmnichannelStatsScope;
use App\Services\Marketplace\OmnichannelStatsStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class OmnichannelRefreshDashboardSnapshotsCommand extends Command
{
    protected $signature = 'omnichannel:refresh-dashboard-snapshots
                            {--channel=all : Limit refresh to one channel (all, shopee, tiktok, tokopedia)}
                            {--warehouse= : Warehouse id (default 0 = all gudang)}';

    protected $description = 'Recompute omnichannel_stats ops-bucket counts for scheduled scopes (flat rows per stat_code).';

    public function handle(
        OmnichannelOrdersDashboardSnapshotCatalog $catalog,
        OmnichannelOrdersDashboardSnapshotRefresher $refresher,
        OmnichannelStatsStore $store,
    ): int {
        if (! $store->tableReady()) {
            $this->warn('Tabel omnichannel_stats atau marketplace_channel_orders belum ada.');

            return self::SUCCESS;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            try {
                DB::statement('SET SESSION max_statement_time = 0');
            } catch (\Throwable) {
                // Server may not support max_statement_time.
            }
        }

        $channelFilter = strtolower(trim((string) $this->option('channel')));
        $warehouseOpt = $this->option('warehouse');
        $warehouseId = $warehouseOpt === null || $warehouseOpt === ''
            ? 0
            : OmnichannelStatsScope::normalizeWarehouseId($warehouseOpt);

        $sets = $catalog->scheduledWarmableFilterSets();
        if ($channelFilter !== '' && $channelFilter !== 'all') {
            $sets = array_values(array_filter(
                $sets,
                fn (array $filters): bool => ($filters['channel'] ?? 'all') === $channelFilter,
            ));
        }

        if ($warehouseId !== 0) {
            $sets = array_map(function (array $filters) use ($warehouseId): array {
                $filters['warehouse_id'] = $warehouseId;

                return $filters;
            }, $sets);
        }

        $this->info(sprintf('Refreshing %d omnichannel_stats scopes…', count($sets)));

        $done = $refresher->refreshMany($sets);
        $this->info("Done — refreshed {$done} scope(s).");

        foreach ($sets as $filters) {
            $scope = OmnichannelStatsScope::fromFilters($filters);
            $this->line(sprintf(
                '  channel=%s warehouse=%d date_from=%s date_to=%s',
                $scope['channel'],
                $scope['warehouse_id'],
                $scope['date_from'] ?? '∅',
                $scope['date_to'] ?? '∅',
            ));
        }

        return self::SUCCESS;
    }
}