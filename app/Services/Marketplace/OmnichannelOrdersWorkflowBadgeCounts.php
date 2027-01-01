<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Numbers on the Belum Dibayar, Siap Proses, Request Batal and Error pills.
 */
class OmnichannelOrdersWorkflowBadgeCounts
{
    private const CACHE_PREFIX = 'omnichannel.workflow_badges.v3.';

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelUserWarehouseScope $warehouseScope,
    ) {}

    /**
     * Cached badge SUM for the orders index shell. Counts what a click on the pill lists: the pill keeps the
     * dates the user picked, but not the 7 days "Semua" applies by itself.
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

        $ttl = max(15, (int) config('marketplace.dashboard_cache.workflow_badge_ttl_seconds', 60));
        $cacheKey = self::CACHE_PREFIX.$this->indexBadgeFingerprint($filters, $viewer);

        return Cache::remember($cacheKey, $ttl, function () use ($filters, $viewer, $inboxQuery): array {
            $statsBaseQuery = $inboxQuery->ordersQueryForStats($filters, $viewer);

            return $this->countBadges(
                $statsBaseQuery,
                (string) ($filters['channel'] ?? 'all'),
            );
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function indexBadgeFingerprint(array $filters, ?User $viewer): string
    {
        $warehouseAcl = '';
        if ($viewer !== null && ! $this->warehouseScope->seesAllWarehousesIncludingUnmapped($viewer)) {
            $warehouseAcl = implode(',', $this->warehouseScope->allowedWarehouseIdsForUser($viewer));
        }

        return hash('xxh128', json_encode([
            'channel' => (string) ($filters['channel'] ?? 'all'),
            'warehouse_id' => (string) ($filters['warehouse_id'] ?? ''),
            'shop_ref' => (string) ($filters['shop_ref'] ?? ''),
            'order_ref' => (string) ($filters['order_ref'] ?? ''),
            'tracking' => (string) ($filters['tracking'] ?? ''),
            'shipping_agent' => (string) ($filters['shipping_agent'] ?? ''),
            'awb_state' => (string) ($filters['awb_state'] ?? ''),
            'date_from' => (string) ($filters['date_from'] ?? ''),
            'date_to' => (string) ($filters['date_to'] ?? ''),
            'warehouse_acl' => $warehouseAcl,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{
     *     ready_to_process: int,
     *     request_cancel: int,
     *     error: int,
     *     unpaid: int,
     * } keys are {@see MarketplaceChannelOrderOpsBucket::workflowBadgeCountKey()}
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
            MarketplaceChannelOrderOpsBucket::BUCKET_ERROR => 0,
            MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID => 0,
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

        // Also with a posted SELL: the request still needs an answer while the parcel waits for the courier.
        $parts[] = "SUM(CASE WHEN {$col} = '{$cancel}' THEN 1 ELSE 0 END) AS {$aliasCancel}";

        $parts[] = 'SUM(CASE WHEN '.$this->opsBucket->errorTabPredicateSql().' THEN 1 ELSE 0 END) AS `'.MarketplaceChannelOrderOpsBucket::BUCKET_ERROR.'`';

        // Orders that wait for payment hold their stock, so the pill says how many there are.
        $parts[] = 'SUM(CASE WHEN '.$this->opsBucket->unpaidTabPredicateSql().' THEN 1 ELSE 0 END) AS `'.MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID.'`';

        $row = $baseQuery->selectRaw(implode(', ', $parts))->toBase()->first();

        return [
            $aliasReady => (int) ($row?->{$aliasReady} ?? 0),
            $aliasCancel => (int) ($row?->{$aliasCancel} ?? 0),
            MarketplaceChannelOrderOpsBucket::BUCKET_ERROR => (int) ($row?->{MarketplaceChannelOrderOpsBucket::BUCKET_ERROR} ?? 0),
            MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID => (int) ($row?->{MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID} ?? 0),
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

        // Also with a posted SELL: the request still needs an answer while the parcel waits for the courier.
        $parts[] = "SUM(CASE WHEN {$col} = '{$cancel}' THEN 1 ELSE 0 END) AS {$aliasCancel}";

        $parts[] = 'SUM(CASE WHEN '.$this->opsBucket->errorTabPredicateSql().' THEN 1 ELSE 0 END) AS `'.MarketplaceChannelOrderOpsBucket::BUCKET_ERROR.'`';

        // Orders that wait for payment hold their stock, so the pill says how many there are.
        $parts[] = 'SUM(CASE WHEN '.$this->opsBucket->unpaidTabPredicateSql().' THEN 1 ELSE 0 END) AS `'.MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID.'`';

        $row = $baseQuery->selectRaw(implode(', ', $parts))->toBase()->first();

        return [
            $aliasReady => (int) ($row?->{$aliasReady} ?? 0),
            $aliasCancel => (int) ($row?->{$aliasCancel} ?? 0),
            MarketplaceChannelOrderOpsBucket::BUCKET_ERROR => (int) ($row?->{MarketplaceChannelOrderOpsBucket::BUCKET_ERROR} ?? 0),
            MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID => (int) ($row?->{MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID} ?? 0),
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
            MarketplaceChannelOrderOpsBucket::BUCKET_ERROR => MarketplaceChannelOrderOpsBucket::BUCKET_ERROR,
            MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID => MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID,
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
