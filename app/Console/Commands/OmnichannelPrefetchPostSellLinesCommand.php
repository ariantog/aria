<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellLinePrefetcher;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\OmnichannelPostSellStatsScope;
use App\Services\Marketplace\OmnichannelSellPostOrderFilter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class OmnichannelPrefetchPostSellLinesCommand extends Command
{
    protected $signature = 'omnichannel:prefetch-post-sell-lines
                            {--channel= : shopee|tiktok}
                            {--limit=50 : Max eligible orders to warm}
                            {--order-ref= : Single order_ref}';

    protected $description = 'Prefetch marketplace line detail for eligible native post candidates (shadow / TikTok API).';

    public function handle(
        OmnichannelPostSellEligibility $eligibility,
        OmnichannelPostSellStatsScope $scope,
        OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        OmnichannelPostSellLinePrefetcher $prefetcher,
        OmnichannelPostSellLineResolver $lineResolver,
    ): int {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->error('marketplace_channel_orders missing.');

            return self::FAILURE;
        }

        $limit = max(1, (int) $this->option('limit'));
        $orderRef = $this->option('order-ref');
        if (is_string($orderRef) && $orderRef !== '') {
            $orderRef = trim($orderRef);
            $limit = 1;
        } else {
            $orderRef = null;
        }

        $channel = $this->option('channel');
        if (is_string($channel) && $channel !== '') {
            $channel = strtolower(trim($channel));
        } else {
            $channel = null;
        }

        $query = MarketplaceChannelOrder::query()
            ->when($channel !== null, fn ($q) => $q->where('channel', $channel))
            ->whereIn('channel', $eligibility->allowedChannels())
            ->when($orderRef !== null, fn ($q) => $q->where('order_ref', $orderRef));

        $sellPostOrderFilter->constrainEligibleForPosting($query);
        $sellPostOrderFilter->constrainNoPendingJubelioSellQueue($query);
        $scope->constrainRollingWindow($query);

        $orders = $query->orderBy('last_event_at')->orderBy('id')->limit($limit)->get();

        if ($orders->isEmpty()) {
            $this->info('No eligible orders in scope.');

            return self::SUCCESS;
        }

        $alreadyHaveLines = 0;
        $needsPrefetch = $orders->filter(function (MarketplaceChannelOrder $order) use ($lineResolver, &$alreadyHaveLines) {
            if ($lineResolver->persistedLinesForOrder($order) !== []) {
                $alreadyHaveLines++;

                return false;
            }

            return true;
        });

        if ($needsPrefetch->isEmpty()) {
            $this->info("All {$orders->count()} candidate(s) already have lines (skipped prefetch).");

            return self::SUCCESS;
        }

        $stats = $prefetcher->prefetchForOrders($needsPrefetch);

        $this->table(
            ['Metric', 'Count'],
            [
                ['candidates', $orders->count()],
                ['already_had_lines', $alreadyHaveLines],
                ['prefetch_attempted', $stats['attempted']],
                ['warmed', $stats['warmed']],
                ['still_missing_after', $stats['attempted'] - $stats['warmed']],
            ],
        );

        foreach ($stats['failures'] as $failure) {
            $this->warn($failure);
        }

        return self::SUCCESS;
    }
}