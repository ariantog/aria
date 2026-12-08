<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotCatalog;
use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotRefresher;
use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotStore;
use App\Services\Marketplace\OmnichannelOrdersStatsFingerprint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OmnichannelRefreshDashboardSnapshotsCommand extends Command
{
    protected $signature = 'omnichannel:refresh-dashboard-snapshots
                            {--fingerprint= : Refresh only the snapshot for this stats fingerprint}';

    protected $description = 'Recompute omnichannel_orders_dashboard_snapshots ops-bucket counts for scheduled filter fingerprints.';

    public function handle(
        OmnichannelOrdersDashboardSnapshotCatalog $catalog,
        OmnichannelOrdersDashboardSnapshotRefresher $refresher,
        OmnichannelOrdersDashboardSnapshotStore $store,
    ): int {
        if (! $store->tableReady()) {
            $this->warn('Tabel snapshot atau marketplace_channel_orders belum ada.');

            return self::SUCCESS;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            try {
                DB::statement('SET SESSION max_statement_time = 0');
            } catch (\Throwable) {
                // Server may not support max_statement_time.
            }
        }

        $fingerprint = trim((string) $this->option('fingerprint'));
        if ($fingerprint !== '') {
            if (! Schema::hasTable('omnichannel_orders_dashboard_snapshots')) {
                $this->warn('Snapshot table missing.');

                return self::FAILURE;
            }

            $row = \App\Models\OmnichannelOrdersDashboardSnapshot::query()->find($fingerprint);
            if ($row === null) {
                $this->warn("No snapshot row for fingerprint {$fingerprint}.");

                return self::FAILURE;
            }

            $filters = [
                'channel' => $row->channel,
                'warehouse_id' => (int) $row->warehouse_id,
                'shop_ref' => $row->shop_ref,
                'order_ref' => $row->order_ref,
                'date_from' => $row->date_from,
                'date_to' => $row->date_to,
            ];
            $refresher->refreshForFilters($filters);
            $this->info('Refreshed 1 snapshot.');

            return self::SUCCESS;
        }

        $sets = $catalog->scheduledWarmableFilterSets();
        $this->info(sprintf('Refreshing %d ops-bucket dashboard snapshots…', count($sets)));

        $done = $refresher->refreshMany($sets);
        $this->info("Done — refreshed {$done} fingerprints.");

        foreach ($sets as $filters) {
            $fp = OmnichannelOrdersStatsFingerprint::fromFilters($filters);
            $this->line("  {$fp} channel=".($filters['channel'] ?? 'all'));
        }

        return self::SUCCESS;
    }
}