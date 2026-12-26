<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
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
     * @return array{
     *     ready_to_process: int,
     *     request_cancel: int,
     * } keys are {@see MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS} and ::REQUEST_CANCEL
     */
    public function countBadges(Builder $baseQuery, string $channelFilter = 'all'): array
    {
        if (Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', MarketplaceChannelOrder::COL_OPS_BUCKET_CODE)) {
            return $this->countBadgesByOpsBucketColumn(clone $baseQuery);
        }

        if ($this->opsBucket->usesWorkflowStatusColumn()) {
            return $this->countBadgesByWorkflowColumn(clone $baseQuery);
        }

        return $this->countBadgesByOpsBucket(clone $baseQuery, $channelFilter);
    }

    /**
     * @return array<string, int>
     */
    private function emptyCounts(): array
    {
        return [
            MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS => 0,
            MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL => 0,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function countBadgesByOpsBucketColumn(Builder $baseQuery): array
    {
        $unprocessed = addslashes(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
        $cancel = addslashes(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL);
        $col = MarketplaceChannelOrder::COL_OPS_BUCKET_CODE;
        $aliasReady = MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS;
        $aliasCancel = MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL;

        $parts = [
            "SUM(CASE WHEN {$col} = '{$unprocessed}' THEN 1 ELSE 0 END) AS {$aliasReady}",
        ];

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $parts[] = "SUM(CASE WHEN {$col} = '{$cancel}' AND (posted_transaction_id IS NULL OR posted_transaction_id <= 0) THEN 1 ELSE 0 END) AS {$aliasCancel}";
        } else {
            $parts[] = "SUM(CASE WHEN {$col} = '{$cancel}' THEN 1 ELSE 0 END) AS {$aliasCancel}";
        }

        $row = $baseQuery->selectRaw(implode(', ', $parts))->toBase()->first();

        return [
            $aliasReady => (int) ($row?->{$aliasReady} ?? 0),
            $aliasCancel => (int) ($row?->{$aliasCancel} ?? 0),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function countBadgesByWorkflowColumn(Builder $baseQuery): array
    {
        $ready = addslashes(MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS);
        $cancel = addslashes(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);
        $col = MarketplaceChannelOrder::COL_WORKFLOW_STATUS;
        $aliasReady = MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS;
        $aliasCancel = MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL;

        $parts = [
            "SUM(CASE WHEN {$col} = '{$ready}' THEN 1 ELSE 0 END) AS {$aliasReady}",
        ];

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $parts[] = "SUM(CASE WHEN {$col} = '{$cancel}' AND (posted_transaction_id IS NULL OR posted_transaction_id <= 0) THEN 1 ELSE 0 END) AS {$aliasCancel}";
        } else {
            $parts[] = "SUM(CASE WHEN {$col} = '{$cancel}' THEN 1 ELSE 0 END) AS {$aliasCancel}";
        }

        $row = $baseQuery->selectRaw(implode(', ', $parts))->toBase()->first();

        return [
            $aliasReady => (int) ($row?->{$aliasReady} ?? 0),
            $aliasCancel => (int) ($row?->{$aliasCancel} ?? 0),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function countBadgesByOpsBucket(Builder $baseQuery, string $channelFilter): array
    {
        $pairs = [
            MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL => MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL,
        ];

        $counts = $this->emptyCounts();

        foreach ($pairs as $key => $bucket) {
            $scoped = clone $baseQuery;
            $this->opsBucket->applyOpsBucketFilter($scoped, $bucket, $channelFilter, true);
            $counts[$key] = $scoped->count();
        }

        return $counts;
    }
}