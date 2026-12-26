<?php

namespace App\Services\Marketplace;

use Illuminate\Database\Eloquent\Builder;

/**
 * Indexed COUNT for Siap Proses / Siap Kirim / Request Batal badge pills only.
 * Uses the same live ops-bucket predicates as list filters ({@see MarketplaceChannelOrderOpsBucket::applyOpsBucketFilter} with cached column off).
 */
class OmnichannelOrdersWorkflowBadgeCounts
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * @return array{ready_to_process: int, ready_to_ship: int, request_cancel: int}
     */
    public function countBadges(Builder $baseQuery, string $channelFilter = 'all'): array
    {
        $pairs = [
            'ready_to_process' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            'ready_to_ship' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
            'request_cancel' => MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL,
        ];

        $counts = [
            'ready_to_process' => 0,
            'ready_to_ship' => 0,
            'request_cancel' => 0,
        ];

        foreach ($pairs as $key => $bucket) {
            $scoped = clone $baseQuery;
            $this->opsBucket->applyOpsBucketFilter($scoped, $bucket, $channelFilter, false);
            $counts[$key] = $scoped->count();
        }

        return $counts;
    }
}