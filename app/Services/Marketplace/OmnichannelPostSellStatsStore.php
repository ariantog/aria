<?php

namespace App\Services\Marketplace;

use App\Jobs\RefreshOmnichannelPostSellStatsJob;
use App\Models\MarketplaceChannelOrder;
use App\Models\OmnichannelPostSellStat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cached native post-sell KPI snapshot (single row) with incremental updates on order upserts.
 */
class OmnichannelPostSellStatsStore
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelPostSellStatsScope $scope,
        private OmnichannelPostSellStatsClassifier $classifier,
        private OmnichannelPostSellStatsQuery $statsQuery,
        private MarketplaceChannelOrderPostSellFlags $postSellFlags,
    ) {}

    /**
     * @return array{
     *     posted: int,
     *     eligible_to_post: int,
     *     errors: int,
     *     gate: string,
     *     post_sells_enabled: bool,
     *     post_sell_dry_run: bool,
     *     stats_updated_at: ?string,
     *     stats_stale: bool,
     * }
     */
    public function countsForDashboard(): array
    {
        $meta = [
            'gate' => $this->eligibility->gateMode(),
            'post_sells_enabled' => $this->eligibility->masterEnabled(),
            'post_sell_dry_run' => $this->eligibility->configDryRun(),
        ];

        if (! Schema::hasTable('omnichannel_post_sell_stats')
            || ! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            return array_merge($this->emptyCounts(), $meta, [
                'stats_updated_at' => null,
                'stats_stale' => false,
            ]);
        }

        $row = OmnichannelPostSellStat::query()->find(OmnichannelPostSellStat::ROW_ID);
        $scopeKey = $this->scope->scopeKey();

        if ($row === null) {
            $this->maybeQueueBackgroundRefresh();

            return array_merge($this->emptyCounts(), $meta, [
                'stats_updated_at' => null,
                'stats_stale' => true,
            ]);
        }

        if ($row->scope_key !== $scopeKey) {
            $this->maybeQueueBackgroundRefresh();

            return array_merge([
                'posted' => (int) $row->posted,
                'eligible_to_post' => (int) $row->eligible_to_post,
                'errors' => (int) $row->errors,
                'stats_updated_at' => $row->updated_at?->toIso8601String(),
                'stats_stale' => true,
            ], $meta);
        }

        $stale = $this->snapshotIsStale($row);
        if ($stale) {
            $this->maybeQueueBackgroundRefresh();
        }

        return array_merge([
            'posted' => (int) $row->posted,
            'eligible_to_post' => (int) $row->eligible_to_post,
            'errors' => (int) $row->errors,
            'stats_updated_at' => $row->updated_at?->toIso8601String(),
            'stats_stale' => $stale,
        ], $meta);
    }

    /**
     * @param  (callable('posted'|'eligible_to_post'|'errors'|'indexing'): void)|null  $onBeforeCount
     */
    public function rebuildFull(?callable $onBeforeCount = null): OmnichannelPostSellStat
    {
        $fresh = $this->statsQuery->computeCountsFromDatabase($onBeforeCount);
        $scopeKey = $this->scope->scopeKey();

        OmnichannelPostSellStat::query()->updateOrInsert(
            ['id' => OmnichannelPostSellStat::ROW_ID],
            [
                'scope_key' => $scopeKey,
                'posted' => max(0, (int) $fresh['posted']),
                'eligible_to_post' => max(0, (int) $fresh['eligible_to_post']),
                'errors' => max(0, (int) $fresh['errors']),
                'updated_at' => now(),
            ],
        );

        return OmnichannelPostSellStat::query()->findOrFail(OmnichannelPostSellStat::ROW_ID);
    }

    /**
     * Adjust snapshot counters after a channel order create/update/delete.
     *
     * @param  array<string, mixed>|null  $originalAttributes  attributes before save (getOriginal()), null when created
     */
    public function recordOrderChange(MarketplaceChannelOrder $order, ?array $originalAttributes = null): void
    {
        if (! Schema::hasTable('omnichannel_post_sell_stats')) {
            return;
        }

        $scopeKey = $this->scope->scopeKey();
        $before = $originalAttributes !== null
            ? $this->snapshotBucketBefore($originalAttributes)
            : null;
        $after = $this->snapshotBucketAfter($order);

        if ($before === $after) {
            return;
        }

        DB::transaction(function () use ($scopeKey, $before, $after): void {
            $row = OmnichannelPostSellStat::query()->lockForUpdate()->find(OmnichannelPostSellStat::ROW_ID);
            $needsRefresh = false;

            if ($row === null || $row->scope_key !== $scopeKey) {
                OmnichannelPostSellStat::query()->updateOrInsert(
                    ['id' => OmnichannelPostSellStat::ROW_ID],
                    [
                        'scope_key' => $scopeKey,
                        'posted' => 0,
                        'eligible_to_post' => 0,
                        'errors' => 0,
                        'updated_at' => now(),
                    ],
                );
                $row = OmnichannelPostSellStat::query()->lockForUpdate()->findOrFail(OmnichannelPostSellStat::ROW_ID);
                $needsRefresh = true;
            }

            foreach ([$before, $after] as $index => $bucket) {
                if ($bucket === null) {
                    continue;
                }
                $delta = $index === 0 ? -1 : 1;
                $column = $this->columnForBucket($bucket);
                $next = max(0, (int) $row->{$column} + $delta);
                $row->{$column} = $next;
            }

            $row->updated_at = now();
            $row->save();

            if ($needsRefresh) {
                $this->queueDebouncedFullRefresh();
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    /**
     * Incremental snapshot updates after a bulk has_sell_invoice refresh (bypasses Eloquent observers).
     *
     * @param  list<array{id: int, before: array<string, mixed>}>  $changes
     */
    public function recordOrdersAfterBulkHasSellInvoiceRefresh(array $changes): void
    {
        if ($changes === [] || ! Schema::hasTable('omnichannel_post_sell_stats')) {
            return;
        }

        foreach ($changes as $change) {
            $order = MarketplaceChannelOrder::query()->find((int) $change['id']);
            if ($order === null) {
                continue;
            }

            $this->recordOrderChange($order, $change['before']);
        }
    }

    public function recordOrderRemoved(array $attributes): void
    {
        if (! Schema::hasTable('omnichannel_post_sell_stats')) {
            return;
        }

        $before = $this->snapshotBucketBefore($attributes);
        if ($before === null) {
            return;
        }

        DB::transaction(function () use ($before): void {
            $scopeKey = $this->scope->scopeKey();
            $row = OmnichannelPostSellStat::query()->lockForUpdate()->find(OmnichannelPostSellStat::ROW_ID);
            $needsRefresh = false;

            if ($row === null || $row->scope_key !== $scopeKey) {
                OmnichannelPostSellStat::query()->updateOrInsert(
                    ['id' => OmnichannelPostSellStat::ROW_ID],
                    [
                        'scope_key' => $scopeKey,
                        'posted' => 0,
                        'eligible_to_post' => 0,
                        'errors' => 0,
                        'updated_at' => now(),
                    ],
                );
                $row = OmnichannelPostSellStat::query()->lockForUpdate()->findOrFail(OmnichannelPostSellStat::ROW_ID);
                $needsRefresh = true;
            }

            $column = $this->columnForBucket($before);
            $row->{$column} = max(0, (int) $row->{$column} - 1);
            $row->updated_at = now();
            $row->save();

            if ($needsRefresh) {
                $this->queueDebouncedFullRefresh();
            }
        });
    }

    private function maybeQueueBackgroundRefresh(): void
    {
        if (app()->runningInConsole()) {
            return;
        }

        $this->queueDebouncedFullRefresh();
    }

    public function queueDebouncedFullRefresh(): void
    {
        $debounceSeconds = max(30, (int) config('marketplace.dashboard_cache.post_sell_fresh_seconds', 180));
        $lockKey = 'omnichannel.post_sell_stats_refresh_queued';

        if (! Cache::add($lockKey, 1, $debounceSeconds)) {
            return;
        }

        RefreshOmnichannelPostSellStatsJob::dispatch();
    }

    private function snapshotIsStale(OmnichannelPostSellStat $row): bool
    {
        $freshSeconds = max(30, (int) config('marketplace.dashboard_cache.post_sell_fresh_seconds', 180));
        if ($row->updated_at === null) {
            return true;
        }

        return $row->updated_at->diffInSeconds(now()) > $freshSeconds;
    }

    /**
     * @return array{posted: int, eligible_to_post: int, errors: int}
     */
    private function emptyCounts(): array
    {
        return [
            'posted' => 0,
            'eligible_to_post' => 0,
            'errors' => 0,
        ];
    }

    private function columnForBucket(string $bucket): string
    {
        return match ($bucket) {
            OmnichannelPostSellStatsClassifier::BUCKET_POSTED => 'posted',
            OmnichannelPostSellStatsClassifier::BUCKET_ELIGIBLE => 'eligible_to_post',
            OmnichannelPostSellStatsClassifier::BUCKET_ERROR => 'errors',
            default => throw new \InvalidArgumentException("Unknown stats bucket {$bucket}"),
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function snapshotBucketBefore(array $attributes): ?string
    {
        if ($this->postSellFlags->kpiColumnsReady()) {
            return $this->postSellFlags->snapshotBucketFromAttributes($attributes);
        }

        return $this->classifier->classifyAttributes($attributes);
    }

    private function snapshotBucketAfter(MarketplaceChannelOrder $order): ?string
    {
        if ($this->postSellFlags->kpiColumnsReady()) {
            return $this->postSellFlags->snapshotBucketFromAttributes($order->getAttributes());
        }

        return $this->classifier->classify($order);
    }
}