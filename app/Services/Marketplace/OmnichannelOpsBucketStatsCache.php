<?php

namespace App\Services\Marketplace;

use App\Jobs\WarmOmnichannelOpsBucketStatsJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class OmnichannelOpsBucketStatsCache
{
    public const STALE_KEY_PREFIX = 'omnichannel.ops_buckets.stale.';

    public const WARM_LOCK_PREFIX = 'omnichannel.ops_buckets.warm_lock.';

    private bool $lastCountsWereStale = false;

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelDashboardCacheBuster $buster,
    ) {}

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $baseQuery
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function countBuckets(Builder $baseQuery, array $filters, ?User $viewer = null): array
    {
        $this->lastCountsWereStale = false;

        $ttl = max(30, (int) config('marketplace.dashboard_cache.ops_bucket_ttl_seconds', 90));
        $fingerprint = $this->fingerprint($filters);
        $version = $this->buster->opsBucketVersion();
        $cacheKey = "omnichannel.ops_buckets.v{$version}.{$fingerprint}";
        $staleKey = self::STALE_KEY_PREFIX.$fingerprint;
        $channelFilter = (string) ($filters['channel'] ?? 'all');

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        if ($this->shouldWarmSynchronously()) {
            return Cache::remember($cacheKey, $ttl, function () use ($baseQuery, $channelFilter) {
                return $this->aggregateCounts($baseQuery, $channelFilter);
            });
        }

        $stale = Cache::get($staleKey);
        if (is_array($stale)) {
            $this->lastCountsWereStale = true;
            $this->queueWarmJob($filters, $viewer, $version, $cacheKey, $staleKey);

            return $stale;
        }

        return $this->warmAndStore($baseQuery, $channelFilter, $cacheKey, $staleKey, $ttl);
    }

    public function lastCountsWereStale(): bool
    {
        return $this->lastCountsWereStale;
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $baseQuery
     * @return array<string, int>
     */
    private function aggregateCounts(Builder $baseQuery, string $channelFilter): array
    {
        $counts = $this->opsBucket->aggregateBucketCounts(clone $baseQuery, $channelFilter);
        unset($counts['native_posted']);

        return $counts;
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $baseQuery
     * @return array<string, int>
     */
    private function warmAndStore(
        Builder $baseQuery,
        string $channelFilter,
        string $cacheKey,
        string $staleKey,
        int $ttl,
    ): array {
        $counts = $this->aggregateCounts($baseQuery, $channelFilter);
        Cache::put($cacheKey, $counts, $ttl);
        Cache::put($staleKey, $counts, max($ttl * 4, 300));

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function queueWarmJob(
        array $filters,
        ?User $viewer,
        int $version,
        string $cacheKey,
        string $staleKey,
    ): void {
        $fingerprint = $this->fingerprint($filters);
        $lockKey = self::WARM_LOCK_PREFIX.$fingerprint;

        if (! Cache::add($lockKey, 1, 45)) {
            return;
        }

        WarmOmnichannelOpsBucketStatsJob::dispatch(
            $this->warmableFilters($filters),
            $viewer?->id,
            $version,
            $cacheKey,
            $staleKey,
        );
    }

    private function shouldWarmSynchronously(): bool
    {
        return (bool) config('marketplace.dashboard_cache.ops_bucket_sync_warm', false);
    }

    /**
     * Serialize only filter fields needed to rebuild stats (ordersQueryForStats).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function warmableFilters(array $filters): array
    {
        $copy = $filters;
        unset($copy['ops_bucket'], $copy['sell_post'], $copy['per_page']);

        foreach (['date_from', 'date_to'] as $key) {
            $value = $copy[$key] ?? null;
            if ($value instanceof \Carbon\CarbonInterface) {
                $copy[$key] = $value->toIso8601String();
            }
        }

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function fingerprint(array $filters): string
    {
        $payload = [
            'channel' => (string) ($filters['channel'] ?? 'all'),
            'date_from' => (string) ($filters['date_from'] ?? ''),
            'date_to' => (string) ($filters['date_to'] ?? ''),
            'warehouse_id' => (string) ($filters['warehouse_id'] ?? ''),
            'shop_ref' => (string) ($filters['shop_ref'] ?? ''),
            'order_ref' => (string) ($filters['order_ref'] ?? ''),
        ];

        return hash('xxh128', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}