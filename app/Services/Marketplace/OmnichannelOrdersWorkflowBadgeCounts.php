<?php

namespace App\Services\Marketplace;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Indexed COUNT for Siap Proses / Siap Kirim / Request Batal badge pills only.
 */
class OmnichannelOrdersWorkflowBadgeCounts
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * @return array{ready_to_process: int, ready_to_ship: int, request_cancel: int}
     */
    public function countBadges(Builder $baseQuery): array
    {
        $defaults = [
            'ready_to_process' => 0,
            'ready_to_ship' => 0,
            'request_cancel' => 0,
        ];

        if (! $this->workflowColumnReady()) {
            $counts = $this->opsBucket->aggregateBucketCounts(clone $baseQuery);
            $defaults['ready_to_process'] = (int) ($counts[MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED] ?? 0);
            $defaults['ready_to_ship'] = (int) ($counts[MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP] ?? 0);
            $defaults['request_cancel'] = (int) ($counts[MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL] ?? 0);

            return $defaults;
        }

        $rows = (clone $baseQuery)
            ->whereIn('workflow_status', MarketplaceChannelOrderWorkflowStatus::BADGE_COUNT_STATUSES)
            ->selectRaw('workflow_status, COUNT(*) as aggregate_count')
            ->groupBy('workflow_status')
            ->pluck('aggregate_count', 'workflow_status');

        foreach (MarketplaceChannelOrderWorkflowStatus::BADGE_COUNT_STATUSES as $status) {
            $defaults[$status] = (int) ($rows[$status] ?? 0);
        }

        return $defaults;
    }

    private function workflowColumnReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'workflow_status');
    }
}
