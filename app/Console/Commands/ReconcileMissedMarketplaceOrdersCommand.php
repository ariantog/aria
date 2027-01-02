<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceMissedPushReconcileService;
use App\Services\Marketplace\OmnichannelPostShippedCronRunService;
use Illuminate\Console\Command;

class ReconcileMissedMarketplaceOrdersCommand extends Command
{
    /** Missing orders printed per channel; the summary line always has the full count. */
    private const MAX_PRINTED_ORDERS = 50;

    protected $signature = 'marketplace:reconcile-missed-orders
                            {--channel=all : all|shopee|tiktok (tiktok = TikTok Shop + Tokopedia)}
                            {--shop-id= : Hanya satu shop (Shopee shop_id atau TikTok shop id)}
                            {--days= : Berapa hari ke belakang (maks dari config)}
                            {--max-ingest= : Paling banyak berapa order diambil per marketplace dalam satu kali jalan (default dari config)}
                            {--detect-only : Hanya daftar order yang belum ada di Aria; tidak diambil}';

    protected $description = 'Bandingkan order Aria dengan daftar order marketplace (Shopee, TikTok Shop, Tokopedia) dan ambil order yang belum ada';

    public function handle(
        MarketplaceMissedPushReconcileService $reconcile,
        OmnichannelPostShippedCronRunService $cronRun,
    ): int {
        if (! (bool) config('marketplace.missed_push_reconcile.enabled', false)) {
            $this->comment('MARKETPLACE_MISSED_PUSH_RECONCILE_ENABLED=false — tidak ada yang dijalankan.');

            return self::SUCCESS;
        }

        $channel = strtolower(trim((string) $this->option('channel')));
        $shopRef = trim((string) ($this->option('shop-id') ?? ''));
        $shopRef = $shopRef !== '' ? $shopRef : null;
        $days = $this->option('days');
        $days = is_numeric($days) ? (int) $days : null;
        $ingestGaps = ! $this->option('detect-only');
        $maxIngest = $this->option('max-ingest');
        if (is_numeric($maxIngest) && (int) $maxIngest > 0) {
            config(['marketplace.missed_push_reconcile.max_ingest_per_run' => (int) $maxIngest]);
        }
        $scheduled = $cronRun->runningFromScheduledDispatcher();

        $results = $reconcile->reconcile($channel, $shopRef, $days, $ingestGaps);

        if ($results === []) {
            $this->warn('Tidak ada channel reconcile aktif (periksa MARKETPLACE_MISSED_PUSH_RECONCILE_ENABLED dan channel).');

            return self::SUCCESS;
        }

        $reconcile->rememberLastRun($results, $ingestGaps, $scheduled);

        $hadFailure = false;

        foreach ($results as $ch => $result) {
            $this->info(sprintf(
                '[%s] %d shop, %d order terlihat, %d gap, %d ingest, %d lewati%s%s (%s detik).',
                $ch,
                $result['shops'],
                $result['orders_seen'],
                $result['gaps_queued'],
                $result['ingested'],
                $result['skipped'],
                ($result['ignored'] ?? 0) > 0 ? sprintf(', %d batal tidak diambil', $result['ignored']) : '',
                ($result['deferred'] ?? 0) > 0 ? sprintf(', %d ditunda ke pengecekan berikutnya', $result['deferred']) : '',
                $result['seconds'] ?? 0,
            ));

            if (($result['shop_refs'] ?? []) !== []) {
                $this->line('  shop: '.implode(', ', $result['shop_refs']));
            }

            $found = $result['found'] ?? [];
            foreach (array_slice($found, 0, self::MAX_PRINTED_ORDERS) as $row) {
                $this->line(sprintf(
                    '  %s  shop %s  %s  → %s',
                    $row['order_ref'],
                    $row['shop_ref'],
                    $row['order_status'] !== '' ? $row['order_status'] : '-',
                    match ($row['outcome']) {
                        'ingest' => 'diambil ke Aria',
                        'gagal' => 'gagal diambil',
                        'tunda' => 'ditunda (batas per pengecekan)',
                        default => 'belum ada di Aria',
                    },
                ));
            }
            if (count($found) > self::MAX_PRINTED_ORDERS) {
                $this->line(sprintf('  … dan %d order lain (lihat Omnichannel → Missed push).', count($found) - self::MAX_PRINTED_ORDERS));
            }

            foreach ($result['errors'] as $error) {
                $this->warn($error);
            }

            if ($result['errors'] !== [] && ($result['ingested'] ?? 0) === 0) {
                $hadFailure = true;
            }
        }

        // Cron Manager starts a "daily" task again every minute until it exits with success. A marketplace
        // that keeps refusing would then be asked all day long, so a scheduled run always counts as done:
        // the errors are in the log and on the Missed push page, and tomorrow's run looks back far enough
        // to catch up. A run by hand still reports the failure.
        if ($scheduled) {
            return self::SUCCESS;
        }

        return $hadFailure ? self::FAILURE : self::SUCCESS;
    }
}
