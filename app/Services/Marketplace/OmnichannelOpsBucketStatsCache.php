<?php

namespace App\Services\Marketplace;

use App\Jobs\RefreshOmnichannelOrdersDashboardSnapshotJob;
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
        private OmnichannelStatsStore $statsStore,
        private OmnichannelOrdersDashboardSnapshotRefresher $snapshotRefresher,
    ) {}

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $baseQuery
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function countBuckets(Builder $baseQuery, array $filters, ?User $viewer = null): array
    {
        $this->lastCountsWereStale = false;

        $warmable = $this->warmableFilters($filters);

        if ($this->shouldWarmSynchronously()) {
            return $this->snapshotRefresher->refreshForFilters($warmable, $viewer);
        }

        $ttl = max(30, (int) config('marketplace.dashboard_cache.ops_bucket_ttl_seconds', 90));
        $scopeKey = $this->fingerprint($warmable);
        $version = $this->buster->opsBucketVersion();
        $cacheKey = "omnichannel.ops_buckets.v{$version}.{$scopeKey}";

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $this->normalizeCounts($cached);
        }

        $freshSeconds = max(60, (int) config('marketplace.dashboard_cache.ops_snapshot_fresh_seconds', 300));
        $stats = $this->statsStore->readForFilters($warmable);

        if ($stats !== null) {
            $counts = $stats['counts'];
            $stale = $stats['refreshed_at']->lt(now()->subSeconds($freshSeconds));
            if ($stale) {
                $this->lastCountsWereStale = true;
                $this->queueSnapshotRefresh($warmable, $viewer);
            }

            return $counts;
        }

        $legacyStale = Cache::get(self::STALE_KEY_PREFIX.$scopeKey);
        if (is_array($legacyStale)) {
            $this->lastCountsWereStale = true;
            $this->queueSnapshotRefresh($warmable, $viewer);

            return $this->normalizeCounts($legacyStale);
        }

        return $this->refreshOnStatsMiss($warmable, $viewer);
    }

    /**
     * @param  array<string, mixed>  $warmable
     * @return array<string, int>
     */
    private function refreshOnStatsMiss(array $warmable, ?User $viewer): array
    {
        $this->lastCountsWereStale = true;

        if ($this->shouldWarmSynchronously() || ! $this->statsStore->tableReady()) {
            return $this->snapshotRefresher->refreshForFilters($warmable, $viewer);
        }

        $scopeKey = $this->fingerprint($warmable);
        $lockKey = RefreshOmnichannelOrdersDashboardSnapshotJob::WARM_LOCK_PREFIX.$scopeKey;
        if (Cache::add($lockKey, 1, 45)) {
            $counts = $this->snapshotRefresher->refreshForFilters($warmable, $viewer);
            $this->lastCountsWereStale = false;

            return $counts;
        }

        $this->queueSnapshotRefresh($warmable, $viewer);

        return $this->opsBucket->emptyBucketCounts();
    }

    public function lastCountsWereStale(): bool
    {
        return $this->lastCountsWereStale;
    }

    /**
     * Stable cache key from normalized scope columns (not a JSON filter blob).
     *
     * @param  array<string, mixed>  $filters
     */
    public function fingerprint(array $filters): string
    {
        return OmnichannelStatsScope::cacheKey(OmnichannelStatsScope::fromFilters($filters));
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function queueSnapshotRefresh(array $filters, ?User $viewer): void
    {
        $scopeKey = $this->fingerprint($filters);
        $lockKey = RefreshOmnichannelOrdersDashboardSnapshotJob::WARM_LOCK_PREFIX.$scopeKey;

        if (! Cache::add($lockKey, 1, 45)) {
            return;
        }

        RefreshOmnichannelOrdersDashboardSnapshotJob::dispatch(
            $this->serializeWarmableFilters($filters),
            $viewer?->id,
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
        $copy = array_merge([
            'channel' => 'all',
            'date_from' => null,
            'date_to' => null,
            'shop_ref' => null,
            'warehouse_id' => 0,
            'order_ref' => null,
            'order_status' => null,
            'tracking' => null,
            'shipping_agent' => null,
            'awb_state' => null,
        ], $filters);

        unset(
            $copy['ops_bucket'],
            $copy['sell_post'],
            $copy['per_page'],
            $copy['view'],
            $copy['list_status'],
            $copy['list_status_tokens'],
            $copy['apply_date_window'],
        );

        foreach (['date_from', 'date_to'] as $key) {
            $value = $copy[$key] ?? null;
            if ($value instanceof \Carbon\CarbonInterface) {
                $copy[$key] = $value->toIso8601String();
            }
        }

        $copy['warehouse_id'] = OmnichannelStatsScope::normalizeWarehouseId($copy['warehouse_id'] ?? null);

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function serializeWarmableFilters(array $filters): array
    {
        return $this->warmableFilters($filters);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, int>
     */
    private function normalizeCounts(array $raw): array
    {
        $counts = $this->opsBucket->emptyBucketCounts();
        foreach (MarketplaceChannelOrderOpsBucket::ALLOWED as $bucket) {
            if (array_key_exists($bucket, $raw)) {
                $counts[$bucket] = max(0, (int) $raw[$bucket]);
            }
        }

        return $counts;
    }
}