<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceLinkDuplicateReportService;
use Illuminate\Console\Command;

class ReportMarketplaceLinkDuplicatesCommand extends Command
{
    protected $signature = 'omnichannel:report-marketplace-link-duplicates';

    protected $description = 'List duplicate marketplace item link groups (Shopee, TikTok, Jubelio).';

    public function handle(MarketplaceLinkDuplicateReportService $report): int
    {
        $rows = $report->flatRowsForConsole();

        if ($rows === []) {
            $this->info('No duplicate marketplace link groups found.');

            return self::SUCCESS;
        }

        $this->table(
            ['channel', 'link_key', 'group_count', 'item_id', 'code', 'name', 'warehouse_qty_sum'],
            array_map(fn (array $row) => [
                $row['channel'],
                $row['link_key'],
                $row['group_count'],
                $row['id'],
                $row['code'],
                $row['name'],
                $row['warehouse_qty_sum'],
            ], $rows),
        );

        $this->warn(count($rows).' item row(s) in duplicate groups — fix in UI before UNIQUE indexes.');

        return self::SUCCESS;
    }
}