<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostShippedCronRunService;
use App\Services\Marketplace\OmnichannelPostSellStatsScope;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use Illuminate\Console\Command;

class OmnichannelPostShippedOrdersCommand extends Command
{
    /** Scheduled cron tick: successful native SELL posts per invocation (no CLI flags). */
    private const CRON_TARGET_POSTS = 2;

    /** Internal only — max rows processed in one cron tick to avoid runaway loops on repeated skips. */
    private const CRON_PROCESSED_SAFETY_CAP = 50;

    protected $signature = 'omnichannel:post-shipped-orders
                            {--channel= : Limit to one channel (shopee|tiktok)}
                            {--dry-run : Log would-post actions without creating transactions}
                            {--limit= : Batch size per iteration (default config post_sell.batch_size)}
                            {--max-per-run= : Maintainer cap on rows processed (overrides cron defaults)}
                            {--drain : Backlog mode — drain eligible queue up to config post_sell.max_per_run}
                            {--order-ref= : Post a single eligible order by marketplace order_ref (e.g. 261129JARSXSHP)}
                            {--returns : Post RETURN transactions (cancelled / TO_RETURN gate) instead of SELL}';

    protected $description = 'Post native marketplace SELL or RETURN transactions from marketplace_channel_orders.';

    private float $tickStartedAt = 0;

    public function handle(
        OmnichannelShippedOrderPoster $sellPoster,
        OmnichannelReturnOrderPoster $returnPoster,
        OmnichannelPostSellEligibility $sellEligibility,
        OmnichannelPostReturnEligibility $returnEligibility,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelPostShippedCronRunService $cronRun,
    ): int {
        $this->tickStartedAt = microtime(true);

        if ($this->option('returns')) {
            return $this->runReturns($returnPoster, $returnEligibility, $cronRun);
        }

        return $this->runSell($sellPoster, $sellEligibility, $sellPostGuard, $cronRun);
    }

    private function runSell(
        OmnichannelShippedOrderPoster $sellPoster,
        OmnichannelPostSellEligibility $sellEligibility,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelPostShippedCronRunService $cronRun,
    ): int {
        $enabled = $sellEligibility->masterEnabled();
        $dryRun = (bool) $this->option('dry-run');
        $effectiveDryRun = $dryRun || $sellEligibility->configDryRun();

        if (! $enabled && ! $dryRun) {
            $message = 'OMNICHANNEL_POST_SELLS is false. Use --dry-run to shadow-test without posting.';
            $this->error($message);
            $this->recordTick($cronRun, 'sell', 'failure', $message, [
                'processed' => 0,
                'posted' => 0,
                'skipped' => 0,
                'dry_run' => 0,
                'errors' => [],
                'skip_reasons' => [],
            ], $sellEligibility, 0, 'early-disabled', null);

            return self::FAILURE;
        }

        if (! $enabled && $dryRun) {
            $this->warn(
                'OMNICHANNEL_POST_SELLS=false — scheduled cron will not post. Eligible KPI may still rise as orders enter the shipped window; use dry-run skip reasons below to see per-order gates.',
            );
        }

        $orderRef = $this->option('order-ref');
        if (is_string($orderRef) && $orderRef !== '') {
            $orderRef = trim($orderRef);
        } else {
            $orderRef = null;
        }

        $batchSize = $this->option('limit') !== null
            ? max(1, (int) $this->option('limit'))
            : (int) config('marketplace.post_sell.batch_size', 25);

        $targetPosts = null;
        $runMode = 'cron';

        if ($orderRef === null && $this->option('max-per-run') !== null) {
            $maxPerRun = max(1, (int) $this->option('max-per-run'));
            $runMode = 'custom-cap';
        } elseif ($orderRef === null && $this->option('drain')) {
            $maxPerRun = (int) config('marketplace.post_sell.max_per_run', 500);
            $runMode = 'drain';
        } elseif ($orderRef === null) {
            $maxPerRun = self::CRON_PROCESSED_SAFETY_CAP;
            $targetPosts = self::CRON_TARGET_POSTS;
            $runMode = 'cron';
        } else {
            $maxPerRun = 1;
            $runMode = 'single-order';
        }

        $channel = $this->normalizedChannelOption();

        $deferFixed = $sellPostGuard->reconcileMisclassifiedNativeDeferSuccess(500);
        if ($deferFixed > 0) {
            $this->line("Reclassified {$deferFixed} Jubelio SELL row(s) mis-tagged Success (native defer).");
        }

        $reconciled = $sellPostGuard->reconcileNativeChannelOrdersWithExistingTransactions(
            $sellEligibility,
            app(OmnichannelPostSellStatsScope::class),
            500,
        );
        if ($reconciled > 0) {
            $this->line("Reconciled {$reconciled} native channel order(s) with existing SELL invoice.");
            app(OmnichannelPostSellStatsStore::class)->queueDebouncedFullRefresh();
        }

        $jubelioDeferLimit = max(1, (int) config('marketplace.post_sell.jubelio_defer_scan_limit', 200));
        $nativeDeferQueued = $sellPostGuard->reconcilePendingJubelioNativeMarketplaceDefers($jubelioDeferLimit);
        if ($nativeDeferQueued > 0) {
            $this->line("Deferred {$nativeDeferQueued} Jubelio-blocked native invoice(s) to omnichannel posting (cap {$jubelioDeferLimit}).");
        }

        $modeDetail = $orderRef !== null
            ? 'single-order'
            : ($runMode === 'cron'
                ? sprintf('cron(target_posts=%d)', $targetPosts)
                : $runMode);

        $this->info(sprintf(
            'SELL gate=%s, dry_run=%s, mode=%s, batch_size=%d, max_per_run=%d, channels=%s',
            $sellEligibility->gateMode(),
            $effectiveDryRun ? 'yes' : 'no',
            $modeDetail,
            $batchSize,
            $orderRef !== null ? 1 : $maxPerRun,
            implode(',', $sellEligibility->allowedChannels())
        ));

        $stats = $sellPoster->runUntilDrained($channel, $batchSize, $maxPerRun, $dryRun, $orderRef, $targetPosts);

        if ($stats['posted'] > 0) {
            app(OmnichannelPostSellStatsStore::class)->queueDebouncedFullRefresh();
        }

        $this->table(
            ['Metric', 'Count'],
            collect($stats)
                ->except(['errors', 'skip_reasons'])
                ->map(fn ($v, $k) => [$k, $v])
                ->values()
                ->all()
        );

        if ($stats['processed'] > 0 && $stats['posted'] === 0 && ($stats['skip_reasons'] ?? []) !== []) {
            $this->line('Skip reasons:');
            $this->table(
                ['Reason', 'Count'],
                collect($stats['skip_reasons'])
                    ->map(fn (int $count, string $reason) => [$reason, $count])
                    ->values()
                    ->all()
            );
        }

        foreach ($stats['errors'] as $error) {
            $this->warn($error);
        }

        $this->recordTick($cronRun, 'sell', 'success', null, $stats, $sellEligibility, $reconciled, $modeDetail, $channel);

        return self::SUCCESS;
    }

    private function runReturns(
        OmnichannelReturnOrderPoster $poster,
        OmnichannelPostReturnEligibility $eligibility,
        OmnichannelPostShippedCronRunService $cronRun,
    ): int {
        $enabled = $eligibility->masterEnabled();
        $dryRun = (bool) $this->option('dry-run');
        $effectiveDryRun = $dryRun || $eligibility->configDryRun();

        if (! $enabled && ! $dryRun) {
            $message = 'OMNICHANNEL_POST_RETURNS is false. Use --dry-run to shadow-test without posting.';
            $this->error($message);
            $this->recordTick($cronRun, 'return', 'failure', $message, [
                'processed' => 0,
                'posted' => 0,
                'skipped' => 0,
                'dry_run' => 0,
                'errors' => [],
            ], null, 0, 'return-early-disabled', $this->normalizedChannelOption(), false);

            return self::FAILURE;
        }

        $limit = $this->option('limit') !== null
            ? max(1, (int) $this->option('limit'))
            : (int) config('marketplace.post_return.batch_size', 25);

        $channel = $this->normalizedChannelOption();

        $this->info(sprintf(
            'RETURN gate=cancelled/TO_RETURN, dry_run=%s, batch=%d, channels=%s',
            $effectiveDryRun ? 'yes' : 'no',
            $limit,
            implode(',', $eligibility->allowedChannels())
        ));

        $stats = $poster->runBatch($channel, $limit, $dryRun);

        $this->table(
            ['Metric', 'Count'],
            collect($stats)
                ->except('errors')
                ->map(fn ($v, $k) => [$k, $v])
                ->values()
                ->all()
        );

        foreach ($stats['errors'] as $error) {
            $this->warn($error);
        }

        $this->recordTick($cronRun, 'return', 'success', null, $stats, null, 0, 'return-batch', $channel, $enabled, $effectiveDryRun);

        return self::SUCCESS;
    }

  /**
   * @param  array<string, mixed>  $stats
   */
    private function recordTick(
        OmnichannelPostShippedCronRunService $cronRun,
        string $path,
        string $exit,
        ?string $failureMessage,
        array $stats,
        ?OmnichannelPostSellEligibility $sellEligibility,
        int $reconciled,
        string $mode,
        ?string $channel,
        ?bool $returnEnabled = null,
        ?bool $returnDryRun = null,
    ): void {
        $durationMs = (int) round((microtime(true) - $this->tickStartedAt) * 1000);

        $enabled = $returnEnabled ?? ($sellEligibility?->masterEnabled() ?? false);
        $dryRun = $returnDryRun ?? ((bool) $this->option('dry-run') || ($sellEligibility?->configDryRun() ?? false));

        $cronRun->finishTick([
            'path' => $path,
            'trigger' => $cronRun->detectTrigger($this),
            'mode' => $mode,
            'channel' => $channel,
            'enabled' => $enabled,
            'dry_run' => $dryRun,
            'reconciled' => $reconciled,
            'stats' => $stats,
            'exit' => $exit,
            'failure_message' => $failureMessage,
            'duration_ms' => $durationMs,
        ]);
    }

    private function normalizedChannelOption(): ?string
    {
        $channel = $this->option('channel');
        if (is_string($channel) && $channel !== '') {
            return strtolower(trim($channel));
        }

        return null;
    }
}