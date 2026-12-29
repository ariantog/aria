<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelAwbPdfStorage;
use Illuminate\Console\Command;

class CleanupOmnichannelAwbStorageCommand extends Command
{
    protected $signature = 'app:cleanup-omnichannel-awb-storage
                            {--days=7 : Delete cached PDFs older than this many days}
                            {--dry-run : Report what would be removed without deleting}';

    protected $description = 'Remove cached omnichannel AWB PDFs and clear stored path pointers on channel orders';

    public function handle(OmnichannelAwbPdfStorage $storage): int
    {
        $days = max(1, (int) $this->option('days'));
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->info("Dry run — files older than {$days} day(s) will be reported only.");
        }

        $result = $storage->purgeOlderThanDays($days, $dryRun);

        $this->table(
            ['Metric', 'Count'],
            [
                ['PDF files '.($dryRun ? 'eligible' : 'deleted'), $result['files_deleted']],
                ['Channel order rows '.($dryRun ? 'eligible' : 'cleared'), $result['rows_cleared']],
            ],
        );

        if (! $dryRun) {
            $this->info('Omnichannel AWB cache cleanup complete.');
        }

        return Command::SUCCESS;
    }
}