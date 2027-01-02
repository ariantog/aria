<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelReturnQueueStatus;
use Illuminate\Console\Command;

class OmnichannelRefreshReturnQueueCommand extends Command
{
    protected $signature = 'omnichannel:refresh-return-queue';

    protected $description = 'Work out again which Returns tab every marketplace order is in and store it (return_queue_status). Changes that one column only: no RETURN, no stock. The enrich cron does the same for waiting and recent orders.';

    public function handle(OmnichannelReturnQueueStatus $queueStatus): int
    {
        if (! $queueStatus->columnReady()) {
            $this->error('Kolom return_queue_status belum ada — jalankan migrasi 2027_01_02_110000_add_return_queue_status_to_marketplace_channel_orders.');

            return self::FAILURE;
        }

        $stats = $queueStatus->rebuildAll();
        $this->info("Dicek {$stats['checked']} order, {$stats['changed']} diperbarui.");

        $labels = [
            OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION => 'Menunggu verifikasi',
            OmnichannelMarketplaceReturnWorkflow::STATUS_VERIFIED => 'Terverifikasi',
            OmnichannelMarketplaceReturnWorkflow::STATUS_POSTED => 'Sudah diposting',
            OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED => 'Di-skip',
        ];
        $counts = $queueStatus->storedCounts();
        $this->table(['Tab', 'Order'], array_map(
            static fn (string $status, string $label): array => [$label, $counts[$status] ?? 0],
            array_keys($labels),
            $labels,
        ));

        return self::SUCCESS;
    }
}
