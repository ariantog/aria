<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotRefresher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

class RefreshOmnichannelOrdersDashboardSnapshotJob implements ShouldQueue
{
    use Queueable;

    public const WARM_LOCK_PREFIX = 'omnichannel.ops_buckets.db_warm_lock.';

    /**
     * @param  array<string, mixed>  $filters
     */
    public function __construct(
        public array $filters,
        public ?int $userId = null,
    ) {}

    public function handle(OmnichannelOrdersDashboardSnapshotRefresher $refresher): void
    {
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