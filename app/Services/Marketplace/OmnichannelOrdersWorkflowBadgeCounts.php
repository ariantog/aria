<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Numbers on the Siap Proses, Request Batal and Error pills. The other pills carry no number, so opening the
 * page counts only the orders that somebody has to act on.
 */
class OmnichannelOrdersWorkflowBadgeCounts
{
    /** Pills with a number, as ops bucket => key of the number. */
    private const COUNTED = [
        MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED => MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS,
        MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL => MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL,
        MarketplaceChannelOrderOpsBucket::BUCKET_ERROR => MarketplaceChannelOrderOpsBucket::BUCKET_ERROR,
    ];

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * Counts what a click on the pill lists: the pill keeps the dates the user picked, but not the 7 days
     * "Semua" applies by itself. Not cached: the indexes mco_ops_last_ev_idx and mco_error_status_updated_idx
     * let the counts read only the counted rows, and the numbers always match the lists.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function countBadgesForIndex(
        array $filters,
        ?User $viewer,
        MarketplaceWebhookInboxQuery $inboxQuery,
    ): array {
        if (! ($filters['date_range_explicit'] ?? false)) {
            $filters['date_from'] = $filters['date_to'] = null;
        }

        return $this->countBadges(
            $inboxQuery->ordersQueryForStats($filters, $viewer),
            (string) ($filters['channel'] ?? 'all'),
        );
    }

    /**
     * @return array{
     *     ready_to_process: int,
     *     request_cancel: int,
     *     error: int,
     * } keys are {@see self::keyForBucket()}
     */
    public function countBadges(Builder $baseQuery, string $channelFilter = 'all'): array
    {
        $stored = $this->countStoredBuckets($baseQuery);

        $counts = [];
        foreach (self::COUNTED as $bucket => $key) {
            $counts[$key] = $stored[$bucket] ?? $this->countTab($baseQuery, $bucket, $channelFilter);
        }

        return $counts;
    }

    /** Key of the number on a pill, or null when that pill has no number. */
    public static function keyForBucket(string $opsBucket): ?string
    {
        return self::COUNTED[$opsBucket] ?? null;
    }

    /**
     * One query for the tabs that are a stored ops_bucket_code. The Error tab is not one of them: an order in
     * any bucket can have an error.
     *
     * @return array<string, int> ops bucket => number of orders; empty before the column exists
     */
    private function countStoredBuckets(Builder $baseQuery): array
    {
        $column = MarketplaceChannelOrder::COL_OPS_BUCKET_CODE;
        if (! Schema::hasColumn('marketplace_channel_orders', $column)) {
            return [];
        }

        $buckets = [
            MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL,
        ];
        $totals = (clone $baseQuery)->toBase()
            ->whereIn($column, $buckets)
            ->groupBy($column)
            ->selectRaw($column.', COUNT(*) AS total')
            ->pluck('total', $column)
            ->map(static fn ($total): int => (int) $total)
            ->all();

        return $totals + array_fill_keys($buckets, 0);
    }

    private function countTab(Builder $baseQuery, string $bucket, string $channelFilter): int
    {
        $scoped = clone $baseQuery;
        $this->opsBucket->applyOpsBucketFilter($scoped, $bucket, $channelFilter);

        return $scoped->count();
    }
}
