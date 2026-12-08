<?php

namespace App\Services\Marketplace;

use App\Models\User;
use Illuminate\Support\Carbon;

class OmnichannelOrdersDashboardSnapshotRefresher
{
    public function __construct(
        private MarketplaceWebhookInboxQuery $inboxQuery,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelStatsStore $statsStore,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function refreshForFilters(array $filters, ?User $viewer = null): array
    {
        if (! $this->statsStore->tableReady()) {
            return $this->opsBucket->emptyBucketCounts();
        }

        $warmable = $this->normalizeFiltersForQuery($filters);
        $baseQuery = $this->inboxQuery->ordersQueryForStats($warmable, $viewer);
        $channelFilter = (string) ($warmable['channel'] ?? 'all');

        $counts = $this->opsBucket->aggregateBucketCounts(clone $baseQuery, $channelFilter);
        unset($counts['native_posted']);

        $this->statsStore->upsertForFilters($warmable, $counts);
        $this->writeShortLivedCache($warmable, $counts);

        return $counts;
    }

    /**
     * @param  list<array<string, mixed>>  $filterSets
     */
    public function refreshMany(array $filterSets, ?User $viewer = null): int
    {
        $refreshed = 0;
        foreach ($filterSets as $filters) {
            $this->refreshForFilters($filters, $viewer);
            $refreshed++;
        }

        return $refreshed;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function normalizeFiltersForQuery(array $filters): array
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
            if (is_string($value) && $value !== '') {
                $copy[$key] = Carbon::parse($value);
            }
        }

        $copy['warehouse_id'] = OmnichannelStatsScope::normalizeWarehouseId($copy['warehouse_id'] ?? null);

        return $copy;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, int>  $counts
     */
    private function writeShortLivedCache(array $filters, array $counts): void
    {
        $ttl = max(30, (int) config('marketplace.dashboard_cache.ops_bucket_ttl_seconds', 90));
        $version = app(OmnichannelDashboardCacheBuster::class)->opsBucketVersion();
        $scopeKey = OmnichannelStatsScope::cacheKey(OmnichannelStatsScope::fromFilters($filters));
        $cacheKey = "omnichannel.ops_buckets.v{$version}.{$scopeKey}";
        $staleKey = OmnichannelOpsBucketStatsCache::STALE_KEY_PREFIX.$scopeKey;

        \Illuminate\Support\Facades\Cache::put($cacheKey, $counts, $ttl);
        \Illuminate\Support\Facades\Cache::put($staleKey, $counts, max($ttl * 4, 300));
    }
}