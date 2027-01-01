<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Numbers on the Siap Proses and Request Batal pills. The other pills carry no number, so opening the page
 * counts only the orders that wait for the warehouse or for an answer.
 */
class OmnichannelOrdersWorkflowBadgeCounts
{
    /** Pills with a number, as ops bucket => key of the number. */
    private const COUNTED = [
        MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED => MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS,
        MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL => MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL,
    ];

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * Counts what a click on the pill lists: the pill keeps the dates the user picked, but not the 7 days
     * "Semua" applies by itself. Not cached: with mco_ops_last_ev_idx the count reads only the counted rows,
     * and the number always matches the list below it.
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
     * } keys are {@see self::keyForBucket()}
     */
    public function countBadges(Builder $baseQuery, string $channelFilter = 'all'): array
    {
        $column = MarketplaceChannelOrder::COL_OPS_BUCKET_CODE;

        if (Schema::hasColumn('marketplace_channel_orders', $column)) {
            $totals = (clone $baseQuery)->toBase()
                ->whereIn($column, array_keys(self::COUNTED))
                ->groupBy($column)
                ->selectRaw($column.', COUNT(*) AS total')
                ->pluck('total', $column);

            return $this->mapCounted(static fn (string $bucket): int => (int) ($totals[$bucket] ?? 0));
        }

        return $this->mapCounted(function (string $bucket) use ($baseQuery, $channelFilter): int {
            $scoped = clone $baseQuery;
            $this->opsBucket->applyOpsBucketFilter($scoped, $bucket, $channelFilter);

            return $scoped->count();
        });
    }

    /** Key of the number on a pill, or null when that pill has no number. */
    public static function keyForBucket(string $opsBucket): ?string
    {
        return self::COUNTED[$opsBucket] ?? null;
    }

    /**
     * @param  callable(string): int  $countForBucket
     * @return array<string, int>
     */
    private function mapCounted(callable $countForBucket): array
    {
        $counts = [];
        foreach (self::COUNTED as $bucket => $key) {
            $counts[$key] = $countForBucket($bucket);
        }

        return $counts;
    }
}
