<?php

namespace App\Services\Marketplace;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Indexed COUNT for Siap Proses and Request Batal badge pills only.
 */
class OmnichannelOrdersWorkflowBadgeCounts
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * @return array{ready_to_process: int, request_cancel: int}
     */
    public function countBadges(Builder $baseQuery, string $channelFilter = 'all'): array
    {
        if (Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
            return $this->countBadgesByOpsBucketColumn(clone $baseQuery);
        }

        if ($this->opsBucket->usesWorkflowStatusColumn()) {
            return $this->countBadgesByWorkflowColumn(clone $baseQuery);
        }

        return $this->countBadgesByOpsBucket(clone $baseQuery, $channelFilter);
    }

    /**
     * @return array{ready_to_process: int, request_cancel: int}
     */
    private function countBadgesByOpsBucketColumn(Builder $baseQuery): array
    {
        $unprocessed = addslashes(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
        $cancel = addslashes(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL);

        $parts = [
            "SUM(CASE WHEN ops_bucket_code = '{$unprocessed}' THEN 1 ELSE 0 END) AS ready_to_process",
        ];

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $parts[] = "SUM(CASE WHEN ops_bucket_code = '{$cancel}' AND (posted_transaction_id IS NULL OR posted_transaction_id <= 0) THEN 1 ELSE 0 END) AS request_cancel";
        } else {
            $parts[] = "SUM(CASE WHEN ops_bucket_code = '{$cancel}' THEN 1 ELSE 0 END) AS request_cancel";
        }

        $row = $baseQuery->selectRaw(implode(', ', $parts))->toBase()->first();

        return [
            'ready_to_process' => (int) ($row?->ready_to_process ?? 0),
            'request_cancel' => (int) ($row?->request_cancel ?? 0),
        ];
    }

    /**
     * @return array{ready_to_process: int, request_cancel: int}
     */
    private function countBadgesByWorkflowColumn(Builder $baseQuery): array
    {
        $ready = addslashes(MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS);
        $cancel = addslashes(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);

        $parts = [
            "SUM(CASE WHEN workflow_status = '{$ready}' THEN 1 ELSE 0 END) AS ready_to_process",
        ];

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $parts[] = "SUM(CASE WHEN workflow_status = '{$cancel}' AND (posted_transaction_id IS NULL OR posted_transaction_id <= 0) THEN 1 ELSE 0 END) AS request_cancel";
        } else {
            $parts[] = "SUM(CASE WHEN workflow_status = '{$cancel}' THEN 1 ELSE 0 END) AS request_cancel";
        }

        $row = $baseQuery->selectRaw(implode(', ', $parts))->toBase()->first();

        return [
            'ready_to_process' => (int) ($row?->ready_to_process ?? 0),
            'request_cancel' => (int) ($row?->request_cancel ?? 0),
        ];
    }

    /**
     * @return array{ready_to_process: int, request_cancel: int}
     */
    private function countBadgesByOpsBucket(Builder $baseQuery, string $channelFilter): array
    {
        $pairs = [
            'ready_to_process' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            'request_cancel' => MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL,
        ];

        $counts = [
            'ready_to_process' => 0,
            'request_cancel' => 0,
        ];

        foreach ($pairs as $key => $bucket) {
            $scoped = clone $baseQuery;
            $this->opsBucket->applyOpsBucketFilter($scoped, $bucket, $channelFilter, true);
            $counts[$key] = $scoped->count();
        }

        return $counts;
    }
}