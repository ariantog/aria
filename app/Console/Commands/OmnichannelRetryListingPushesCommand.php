<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelOnOrderListingPushRetry;
use Illuminate\Console\Command;

class OmnichannelRetryListingPushesCommand extends Command
{
    protected $signature = 'omnichannel:retry-listing-pushes
                            {--limit=50 : Max retries per run}
                            {--dry-run : List what would be retried, send nothing}';

    protected $description = 'Retry failed on_order cross-channel listing pushes with Aria\'s current sellable qty (max 3 retries per shop listing in 24h). No-op while the listing sync switch is off.';

    public function handle(OmnichannelOnOrderListingPushRetry $retry): int
    {
        if (! $retry->enabled()) {
            $this->line('On-order cross-channel listing sync is off — nothing to retry.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $stats = $retry->run(max(1, (int) $this->option('limit')), $dryRun);

        $this->line(sprintf(
            '%s — kandidat: %d · dicoba ulang: %d (berhasil %d, gagal %d) · menunggu: %d · menyerah setelah %d kali: %d · target tidak ditemukan: %d',
            $dryRun ? 'DRY RUN' : 'EXECUTE',
            $stats['candidates'],
            $stats['retried'],
            $stats['succeeded'],
            $stats['failed'],
            $stats['waiting'],
            OmnichannelOnOrderListingPushRetry::MAX_RETRIES,
            $stats['gave_up'],
            $stats['unresolved'],
        ));

        if ($stats['lines'] !== []) {
            $this->table(
                ['Item', 'Channel', 'Shop', 'Lokasi', 'Order', 'Hasil'],
                collect($stats['lines'])->map(fn (array $l) => [
                    $l['item_id'], $l['channel'], $l['shop_ref'], $l['platform_location_id'], $l['order_ref'] ?? '', $l['result'],
                ])->all(),
            );
        }

        return self::SUCCESS;
    }
}
