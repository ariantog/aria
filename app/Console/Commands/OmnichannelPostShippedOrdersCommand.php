<?php

namespace App\Console\Commands;

use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use Illuminate\Console\Command;

class OmnichannelPostShippedOrdersCommand extends Command
{
    protected $signature = 'omnichannel:post-shipped-orders
                            {--channel= : Limit to one channel (shopee|tiktok)}
                            {--dry-run : Log would-post actions without creating transactions}
                            {--limit= : Batch size per iteration (default config post_sell.batch_size)}
                            {--max-per-run= : Cap total rows processed in this invocation (default config post_sell.max_per_run)}
                            {--order-ref= : Post a single eligible order by marketplace order_ref (e.g. 261129JARSXSHP)}
                            {--returns : Post RETURN transactions (cancelled / TO_RETURN gate) instead of SELL}';

    protected $description = 'Post native marketplace SELL or RETURN transactions from marketplace_channel_orders.';

    public function handle(
        OmnichannelShippedOrderPoster $sellPoster,
        OmnichannelReturnOrderPoster $returnPoster,
        OmnichannelPostSellEligibility $sellEligibility,
        OmnichannelPostReturnEligibility $returnEligibility,
        MarketplaceSellPostGuard $sellPostGuard,
    ): int {
        if ($this->option('returns')) {
            return $this->runReturns($returnPoster, $returnEligibility);
        }

        $enabled = $sellEligibility->masterEnabled();
        $dryRun = (bool) $this->option('dry-run');

        if (! $enabled && ! $dryRun) {
            $this->error('OMNICHANNEL_POST_SELLS is false. Use --dry-run to shadow-test without posting.');

            return self::FAILURE;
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

        $maxPerRun = $this->option('max-per-run') !== null
            ? max(1, (int) $this->option('max-per-run'))
            : (int) config('marketplace.post_sell.max_per_run', 500);

        $channel = $this->option('channel');
        if (is_string($channel) && $channel !== '') {
            $channel = strtolower(trim($channel));
        } else {
            $channel = null;
        }

        $deferFixed = $sellPostGuard->reconcileMisclassifiedNativeDeferSuccess(500);
        if ($deferFixed > 0) {
            $this->line("Reclassified {$deferFixed} Jubelio SELL row(s) mis-tagged Success (native defer).");
        }

        $this->info(sprintf(
            'SELL gate=%s, dry_run=%s, batch_size=%d, max_per_run=%d, channels=%s',
            $sellEligibility->gateMode(),
            $dryRun || $sellEligibility->configDryRun() ? 'yes' : 'no',
            $batchSize,
            $orderRef !== null ? 1 : $maxPerRun,
            implode(',', $sellEligibility->allowedChannels())
        ));

        $stats = $sellPoster->runUntilDrained($channel, $batchSize, $maxPerRun, $dryRun, $orderRef);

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

        return self::SUCCESS;
    }

    private function runReturns(
        OmnichannelReturnOrderPoster $poster,
        OmnichannelPostReturnEligibility $eligibility,
    ): int {
        $enabled = $eligibility->masterEnabled();
        $dryRun = (bool) $this->option('dry-run');

        if (! $enabled && ! $dryRun) {
            $this->error('OMNICHANNEL_POST_RETURNS is false. Use --dry-run to shadow-test without posting.');

            return self::FAILURE;
        }

        $limit = $this->option('limit') !== null
            ? max(1, (int) $this->option('limit'))
            : (int) config('marketplace.post_return.batch_size', 25);

        $channel = $this->option('channel');
        if (is_string($channel) && $channel !== '') {
            $channel = strtolower(trim($channel));
        } else {
            $channel = null;
        }

        $this->info(sprintf(
            'RETURN gate=cancelled/TO_RETURN, dry_run=%s, batch=%d, channels=%s',
            $dryRun || $eligibility->configDryRun() ? 'yes' : 'no',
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

        return self::SUCCESS;
    }
}