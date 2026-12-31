<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceOrderErrorSweep;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelFlexiSellWarehouseResolver;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use App\Services\Marketplace\OmnichannelPostShippedCronRunService;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\Marketplace\ShopeeFlexiEscrowSellBatchService;
use Illuminate\Console\Command;

class OmnichannelPostShippedOrdersCommand extends Command
{
    /** Scheduled cron tick: successful native SELL posts per invocation (no CLI flags). */
    private const CRON_TARGET_POSTS = 2;

    /** Internal only — max rows processed in one cron tick to avoid runaway loops on repeated skips. */
    private const CRON_PROCESSED_SAFETY_CAP = 50;

    /** FLEXI orders asked at Shopee per tick: several API calls each, so also bounded in time. */
    private const CRON_FLEXI_CHECKS = 5;

    private const CRON_FLEXI_SECONDS = 20;

    protected $signature = 'omnichannel:post-shipped-orders
                            {--channel= : Limit to one channel (shopee|tiktok)}
                            {--dry-run : Log would-post actions without creating transactions}
                            {--limit= : Batch size per iteration (default config post_sell.batch_size)}
                            {--max-per-run= : Maintainer cap on rows processed (overrides cron defaults)}
                            {--drain : Backlog mode — drain eligible queue up to config post_sell.max_per_run}
                            {--order-ref= : Post a single eligible order by marketplace order_ref (e.g. 261129JARSXSHP)}
                            {--returns : Shadow-test RETURN eligibility (dry-run only; stock posts via Returns → Verify)}';

    protected $description = 'Post native marketplace SELL or RETURN transactions from marketplace_channel_orders.';

    private float $tickStartedAt = 0;

    public function handle(
        OmnichannelShippedOrderPoster $sellPoster,
        OmnichannelReturnOrderPoster $returnPoster,
        OmnichannelPostSellEligibility $sellEligibility,
        OmnichannelPostReturnEligibility $returnEligibility,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelPostShippedCronRunService $cronRun,
        ShopeeFlexiEscrowSellBatchService $flexiBatch,
    ): int {
        $this->tickStartedAt = microtime(true);

        if ($this->option('returns')) {
            return $this->runReturns($returnPoster, $returnEligibility, $cronRun);
        }

        return $this->runSell($sellPoster, $sellEligibility, $sellPostGuard, $cronRun, $flexiBatch);
    }

    private function runSell(
        OmnichannelShippedOrderPoster $sellPoster,
        OmnichannelPostSellEligibility $sellEligibility,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelPostShippedCronRunService $cronRun,
        ShopeeFlexiEscrowSellBatchService $flexiBatch,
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
            500,
        );
        if ($reconciled > 0) {
            $this->line("Reconciled {$reconciled} native channel order(s) with existing SELL invoice.");
            app(OmnichannelPostSellStatsStore::class)->queueDebouncedFullRefresh();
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

        if (! $effectiveDryRun && ($channel === null || $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE)) {
            $stats = $this->runFlexi($flexiBatch, $sellPoster, $stats, $orderRef);
        }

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

        if ($runMode === 'cron' && ! $effectiveDryRun) {
            $sweep = app(MarketplaceOrderErrorSweep::class)->tick();
            $this->line("Tab Error: {$sweep['checked']} order dicek, {$sweep['changed']} diperbarui.");
        }

        return self::SUCCESS;
    }

    /**
     * FLEXI orders are not in the native candidate list: their SELL waits for Shopee's rupiah escrow amount.
     *
     * @param  array<string, mixed>  $stats
     * @return array<string, mixed>
     */
    private function runFlexi(
        ShopeeFlexiEscrowSellBatchService $flexiBatch,
        OmnichannelShippedOrderPoster $sellPoster,
        array $stats,
        ?string $orderRef,
    ): array {
        if ($orderRef !== null) {
            $order = $stats['processed'] === 0
                ? MarketplaceChannelOrder::query()
                    ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                    ->where('order_ref', $orderRef)
                    ->first()
                : null;
            if ($order === null || app(OmnichannelFlexiSellWarehouseResolver::class)->flexiShopIdForOrder($order) <= 0) {
                return $stats;
            }

            $result = $sellPoster->postOrder($order);
            $stats['processed']++;
            $stats[$result['posted'] ? 'posted' : 'skipped']++;
            if ($result['error'] !== null) {
                $stats['skip_reasons'][$result['error']] = 1;
            }

            return $stats;
        }

        $flexi = $flexiBatch->run(null, self::CRON_FLEXI_CHECKS, self::CRON_FLEXI_SECONDS);
        if ($flexi['candidates'] > 0) {
            $this->line(sprintf(
                'FLEXI (escrow rupiah): %d order COMPLETED tanpa SELL, dicek=%d, diposting=%d, menunggu=%d, error=%d',
                $flexi['candidates'],
                $flexi['processed'],
                $flexi['posted'],
                $flexi['waiting'],
                $flexi['errors'],
            ));
        }
        $stats['posted'] += $flexi['posted'];
        $stats['errors'] = array_merge($stats['errors'], $flexi['error_samples']);

        return $stats;
    }

    private function runReturns(
        OmnichannelReturnOrderPoster $poster,
        OmnichannelPostReturnEligibility $eligibility,
        OmnichannelPostShippedCronRunService $cronRun,
    ): int {
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun) {
            $message = 'RETURN batch posting is disabled. Ops stock path: Omnichannel → Returns → Verify (OMNICHANNEL_POST_RETURNS=true). Use --returns --dry-run for shadow harness only.';
            $this->error($message);
            $this->recordTick($cronRun, 'return', 'failure', $message, [
                'processed' => 0,
                'posted' => 0,
                'skipped' => 0,
                'dry_run' => 0,
                'errors' => [],
            ], null, 0, 'return-batch-disabled', $this->normalizedChannelOption(), false, true);

            return self::FAILURE;
        }

        $enabled = $eligibility->masterEnabled();
        $effectiveDryRun = true;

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
