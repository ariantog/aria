<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotRefresher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * @deprecated Prefer RefreshOmnichannelOrdersDashboardSnapshotJob; kept for queued jobs already in flight.
 */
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

    public function handle(OmnichannelOrdersDashboardSnapshotRefresher $refresher): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        $filters = $this->filters;
        foreach (['date_from', 'date_to'] as $key) {
            $value = $filters[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $filters[$key] = Carbon::parse($value);
            }
        }

        $viewer = $this->userId !== null ? User::query()->find($this->userId) : null;
        $refresher->refreshForFilters($filters, $viewer);
    }
}