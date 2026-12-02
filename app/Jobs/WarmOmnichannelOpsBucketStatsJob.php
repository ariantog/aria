<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use Illuminate\Support\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class WarmOmnichannelOpsBucketStatsJob implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function __construct(
        public array $filters,
        public ?int $userId,
        public int $cacheVersion,
        public string $cacheKey,
        public string $staleCacheKey,
    ) {}

    public function handle(
        MarketplaceWebhookInboxQuery $inboxQuery,
        MarketplaceChannelOrderOpsBucket $opsBucket,
    ): void {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        if ($this->cacheVersion !== (int) Cache::get(\App\Services\Marketplace\OmnichannelDashboardCacheBuster::OPS_BUCKET_VERSION_KEY, 0)) {
            return;
        }

        $viewer = $this->userId !== null ? User::query()->find($this->userId) : null;
        $filters = $this->filters;
        foreach (['date_from', 'date_to'] as $key) {
            $value = $filters[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $filters[$key] = Carbon::parse($value);
            }
        }

        $baseQuery = $inboxQuery->ordersQueryForStats($filters, $viewer);
        $channelFilter = (string) ($this->filters['channel'] ?? 'all');

        $counts = $opsBucket->aggregateBucketCounts(clone $baseQuery, $channelFilter);
        unset($counts['native_posted']);

        $ttl = max(30, (int) config('marketplace.dashboard_cache.ops_bucket_ttl_seconds', 90));
        Cache::put($this->cacheKey, $counts, $ttl);
        Cache::put($this->staleCacheKey, $counts, max($ttl * 4, 300));
    }
}