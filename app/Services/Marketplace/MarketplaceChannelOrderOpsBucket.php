<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ops queue buckets for marketplace_channel_orders (Current orders view).
 *
 * Linear ops (Shopee, TikTok Shop, Tokopedia on tiktok channel) — steps 1–3 in unprocessed (Siap proses), step 4
 * ready_to_ship after AWB scan or Lewati scan; step 5 in_transit. List chips show AWB sub-stages on unprocessed rows.
 * Shopee: PROCESSED + READY_TO_SHIP / RETRY_SHIP until scan (Minta + unduh gates when scan column exists).
 * TikTok / Tokopedia: AWAITING_SHIPMENT + AWAITING_COLLECTION until awb_scanned_at when scan column exists.
 * need_awb_print = the "Perlu Scan" tab: the scan-pending subset of unprocessed. It is a filter, not a stored
 * ops_bucket_code; the orders stay in Siap Proses too.
 */
class MarketplaceChannelOrderOpsBucket
{
    public const BUCKET_ALL = 'all';

    public const BUCKET_UNPAID = 'unpaid';

    public const BUCKET_ERROR = 'error';

    public const BUCKET_UNPROCESSED = 'unprocessed';

    public const BUCKET_READY_TO_SHIP = 'ready_to_ship';

    public const BUCKET_IN_TRANSIT = 'in_transit';

    public const BUCKET_COMPLETED = 'completed';

    public const BUCKET_CANCELLED = 'cancelled';

    /** The "Perlu Scan" tab: scan-pending rows (awb_scanned_at null on pre–Siap kirim statuses). Never stored. */
    public const BUCKET_NEED_AWB_PRINT = 'need_awb_print';

    /** An order that waits for the scan longer than this is marked late on its row and on the pill. */
    public const WAITING_FOR_SCAN_LATE_AFTER_HOURS = 24;

    /** Buyer requested cancel; seller still must accept/reject (Shopee IN_CANCEL). */
    public const BUCKET_REQUEST_CANCEL = 'request_cancel';

    public const DEFAULT_ORDERS_VIEW = self::BUCKET_UNPROCESSED;

    /** @var list<string> */
    public const ALLOWED = [
        self::BUCKET_ALL,
        self::BUCKET_UNPAID,
        self::BUCKET_ERROR,
        self::BUCKET_UNPROCESSED,
        self::BUCKET_NEED_AWB_PRINT,
        self::BUCKET_READY_TO_SHIP,
        self::BUCKET_IN_TRANSIT,
        self::BUCKET_COMPLETED,
        self::BUCKET_REQUEST_CANCEL,
        self::BUCKET_CANCELLED,
    ];

    /** @var list<string> Ops stat cards on /omnichannel orders (orders.blade.php chips). */
    public const OPS_TAB_STAT_CODES = [
        self::BUCKET_ALL,
        self::BUCKET_UNPROCESSED,
        self::BUCKET_READY_TO_SHIP,
        self::BUCKET_IN_TRANSIT,
        self::BUCKET_COMPLETED,
        self::BUCKET_REQUEST_CANCEL,
        self::BUCKET_CANCELLED,
    ];

    /** @var array<string, list<string>> */
    private const SHOPEE_STATUSES = [
        self::BUCKET_UNPAID => ['UNPAID'],
        self::BUCKET_UNPROCESSED => ['PROCESSED'],
        self::BUCKET_READY_TO_SHIP => ['READY_TO_SHIP', 'RETRY_SHIP'],
        self::BUCKET_IN_TRANSIT => ['SHIPPED', 'TO_CONFIRM_RECEIVE'],
        self::BUCKET_COMPLETED => ['COMPLETED'],
        self::BUCKET_REQUEST_CANCEL => ['IN_CANCEL'],
        self::BUCKET_CANCELLED => ['CANCELLED', 'CANCELED'],
    ];

    /** @var array<string, list<string>> */
    private const TIKTOK_STATUSES = [
        self::BUCKET_UNPAID => ['UNPAID'],
        self::BUCKET_UNPROCESSED => ['AWAITING_SHIPMENT'],
        self::BUCKET_READY_TO_SHIP => ['AWAITING_COLLECTION'],
        self::BUCKET_IN_TRANSIT => ['PARTIALLY_SHIPPING', 'IN_TRANSIT', 'DELIVERED'],
        self::BUCKET_COMPLETED => ['COMPLETED'],
        self::BUCKET_CANCELLED => ['CANCEL', 'CANCELLED', 'CANCELED'],
    ];

    /** Tokopedia rows share TikTok vocabulary (commerce_platform=TOKOPEDIA). */
    private const TOKOPEDIA_STATUSES = self::TIKTOK_STATUSES;

    public static function normalize(?string $value, string $view): ?string
    {
        if ($view !== 'orders') {
            return null;
        }

        $bucket = strtolower(trim((string) $value));
        if ($bucket === '') {
            return self::DEFAULT_ORDERS_VIEW;
        }

        return in_array($bucket, self::ALLOWED, true) ? $bucket : self::DEFAULT_ORDERS_VIEW;
    }

    /** Shopee may store `IN_CANCEL` or `IN CANCEL`; normalize for bucket matching. */
    public static function normalizeOrderStatusKey(?string $orderStatus): string
    {
        return strtoupper(str_replace(' ', '_', trim((string) $orderStatus)));
    }

    private function orderStatusKeySql(): string
    {
        return "UPPER(REPLACE(TRIM(order_status), ' ', '_'))";
    }

    /**
     * @return array<string, int>
     */
    public function countBuckets(Builder $baseQuery): array
    {
        $counts = [
            self::BUCKET_ALL => (clone $baseQuery)->count(),
        ];

        foreach (self::ALLOWED as $bucket) {
            if ($bucket === self::BUCKET_ALL) {
                continue;
            }

            $scoped = clone $baseQuery;
            $this->applyOpsBucketFilter($scoped, $bucket);
            $counts[$bucket] = $scoped->count();
        }

        return $counts;
    }

    /**
     * Single-scan ops bucket + native-posted counts (Jubelio index pattern).
     *
     * @return array<string, int>
     */
    public function aggregateBucketCounts(Builder $baseQuery, string $channelFilter = 'all'): array
    {
        if ($this->opsBucketCodeColumnAvailable()) {
            $counts = $this->aggregateBucketCountsByColumn($baseQuery);
            $this->reconcileLiveRequestCancelBucketCounts($baseQuery, $counts, $channelFilter);

            return $counts;
        }

        if ($this->workflowStatusColumnAvailable()) {
            return $this->aggregateBucketCountsByWorkflow($baseQuery);
        }

        $parts = ['COUNT(*) AS `'.self::BUCKET_ALL.'`'];

        foreach (self::ALLOWED as $bucket) {
            if ($bucket === self::BUCKET_ALL) {
                continue;
            }

            $predicate = $this->bucketMembershipPredicateSql($bucket, $channelFilter);
            $parts[] = "COUNT(CASE WHEN ({$predicate}) THEN 1 END) AS `{$bucket}`";
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $parts[] = 'COUNT(CASE WHEN posted_transaction_id > 0 THEN 1 END) AS native_posted';
        }

        $row = (clone $baseQuery)->selectRaw(implode(', ', $parts))->toBase()->first();

        $counts = [];
        foreach (self::ALLOWED as $bucket) {
            $counts[$bucket] = (int) ($row?->{$bucket} ?? 0);
        }
        if (isset($row?->native_posted)) {
            $counts['native_posted'] = (int) $row->native_posted;
        }

        return $counts;
    }

    /**
     * Status hints for filter datalist (no DISTINCT scan).
     *
     * @return list<string>
     */
    public function knownOrderStatusHints(string $channelFilter = 'all'): array
    {
        $scopes = match ($channelFilter) {
            'shopee' => ['shopee'],
            'tiktok' => ['tiktok'],
            'tokopedia' => ['tokopedia'],
            default => ['shopee', 'tiktok', 'tokopedia'],
        };

        $statuses = [];
        foreach ($scopes as $scope) {
            foreach (self::ALLOWED as $bucket) {
                if ($bucket === self::BUCKET_ALL) {
                    continue;
                }
                foreach ($this->statusesForBucket($scope, $bucket) as $status) {
                    $statuses[strtoupper(trim($status))] = true;
                }
            }
        }

        $hints = array_keys($statuses);
        sort($hints);

        return $hints;
    }

    private function bucketMembershipPredicateSql(string $opsBucket, string $channelFilter): string
    {
        if ($opsBucket === self::BUCKET_NEED_AWB_PRINT) {
            return $this->needAwbPrintPredicateSql();
        }

        $scopes = $this->scopesForChannelFilter($channelFilter);
        $parts = [];
        foreach ($scopes as $scope) {
            $clause = $this->scopeBucketMembershipSql(
                $scope['channel'],
                $scope['platform'],
                $opsBucket,
            );
            if ($clause !== '') {
                $parts[] = '('.$clause.')';
            }
        }

        if ($parts === []) {
            return '0';
        }

        return implode(' OR ', $parts);
    }

    private function scopeBucketMembershipSql(string $channel, ?string $platformScope, string $opsBucket): string
    {
        $statusKey = match ($platformScope) {
            'tokopedia' => 'tokopedia',
            'tiktok' => 'tiktok',
            default => $channel,
        };
        $platformSql = match ($platformScope) {
            'tokopedia' => " AND UPPER(COALESCE(commerce_platform, '')) = 'TOKOPEDIA'",
            'tiktok' => " AND (commerce_platform IS NULL OR commerce_platform = '' OR UPPER(commerce_platform) != 'TOKOPEDIA')",
            default => '',
        };

        $channelEsc = addslashes($channel);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK && $opsBucket === self::BUCKET_REQUEST_CANCEL) {
            return "channel = '{$channelEsc}'{$platformSql} AND ".$this->tiktokRequestCancelPredicateSql()
                .$this->opsManualFinishExcludeSqlSuffix();
        }

        $statuses = $this->statusesForBucket($statusKey, $opsBucket);
        if ($statuses === []) {
            return '';
        }

        $upperList = implode(',', array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $statuses,
        ));

        $statusExpr = $this->orderStatusKeySql();

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $this->marketplaceAwbGateEnabled()) {
            if ($opsBucket === self::BUCKET_UNPROCESSED) {
                return '('.$this->shopeePreSiapKirimChannelPredicateSql($channelEsc).')'
                    .$this->readyToShipClearSqlSuffix()
                    .$this->opsManualFinishExcludeSqlSuffix();
            }

            if ($opsBucket === self::BUCKET_READY_TO_SHIP) {
                $awbGateSql = $this->shopeeReadyToShipAwbGateSqlSuffix();
                $staleProcessed = $this->shopeeStaleProcessedMintaDonePredicateSql();
                $sql = "channel = '{$channelEsc}' AND (("
                    ."{$statusExpr} IN ({$upperList}){$awbGateSql}) OR ({$staleProcessed}{$awbGateSql}))";
                $sql .= $this->readyToShipClearSqlSuffix();

                return $sql.$this->opsManualFinishExcludeSqlSuffix();
            }
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK && $this->marketplaceAwbScanGateEnabled()) {
            if ($opsBucket === self::BUCKET_UNPROCESSED) {
                return '(channel = \''.$channelEsc.'\''.$platformSql.' AND '
                    .$this->tiktokPreSiapKirimStatusPredicateSql().')'
                    .$this->tiktokNotRequestCancelSqlSuffix()
                    .$this->readyToShipClearSqlSuffix()
                    .$this->opsManualFinishExcludeSqlSuffix();
            }

            if ($opsBucket === self::BUCKET_READY_TO_SHIP) {
                $sql = "channel = '{$channelEsc}'{$platformSql} AND {$statusExpr} IN ({$upperList})"
                    .$this->tiktokReadyToShipAwbGateSqlSuffix()
                    .$this->tiktokNotRequestCancelSqlSuffix();
                $sql .= $this->readyToShipClearSqlSuffix();

                return $sql.$this->opsManualFinishExcludeSqlSuffix();
            }
        }

        $clause = "channel = '{$channelEsc}'{$platformSql} AND {$statusExpr} IN ({$upperList})";

        if ($opsBucket === self::BUCKET_IN_TRANSIT && $this->readyToShipClearColumnAvailable()) {
            $statusKey = $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
                ? 'shopee'
                : ($platformScope === 'tokopedia' ? 'tokopedia' : 'tiktok');
            $preShip = $this->manualCourierHandoffPreShipStatusSql($statusKey);
            $clause = "channel = '{$channelEsc}'{$platformSql} AND (({$statusExpr} IN ({$upperList}))"
                .' OR (ready_to_ship_cleared_at IS NOT NULL AND '.$preShip.'))';
        }

        if ($opsBucket === self::BUCKET_READY_TO_SHIP) {
            $clause .= $this->readyToShipClearSqlSuffix();
        }

        if ($opsBucket === self::BUCKET_COMPLETED && $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $clause = '('.$clause.') OR '.$this->shopeeReturnWithPostedSellPredicateSql();
        }

        if ($opsBucket === self::BUCKET_COMPLETED && $this->opsManualFinishColumnAvailable()) {
            return '('.$clause.') OR ('.$this->opsManualFinishIncludedPredicateSql().')';
        }

        return $clause.$this->opsManualFinishExcludeSqlSuffix();
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     * @param  bool  $useCachedOpsBucketColumn  When false, membership uses live order_status/AWB predicates (list filters).
     */
    public function applyOpsBucketFilter(
        Builder $query,
        string $opsBucket,
        string $channelFilter = 'all',
        bool $useCachedOpsBucketColumn = true,
    ): void {
        if ($opsBucket === self::BUCKET_ALL) {
            return;
        }

        if ($opsBucket === self::BUCKET_ERROR) {
            $query->whereRaw($this->errorTabPredicateSql());

            return;
        }

        if ($useCachedOpsBucketColumn && $this->opsBucketCodeColumnAvailable()
            && $opsBucket !== self::BUCKET_NEED_AWB_PRINT) {
            $query->where(MarketplaceChannelOrder::COL_OPS_BUCKET_CODE, $opsBucket);

            return;
        }

        if ($useCachedOpsBucketColumn && $this->workflowStatusColumnAvailable()
            && $opsBucket !== self::BUCKET_NEED_AWB_PRINT) {
            $this->applyWorkflowStatusFilter($query, $opsBucket);

            return;
        }

        if ($opsBucket === self::BUCKET_NEED_AWB_PRINT) {
            $query->whereRaw('('.$this->waitingForScanTabPredicateSql().')');

            return;
        }

        $query->where(function (Builder $outer) use ($opsBucket, $channelFilter): void {
            $first = true;
            foreach ($this->scopesForChannelFilter($channelFilter) as $scope) {
                $boolean = $first ? 'where' : 'orWhere';
                $first = false;
                $this->appendScopeClause(
                    $outer,
                    $scope['channel'],
                    $scope['platform'],
                    $opsBucket,
                    $boolean,
                );
            }
            if ($first) {
                $outer->whereRaw('1 = 0');
            }

            if ($opsBucket === self::BUCKET_COMPLETED && $this->opsManualFinishColumnAvailable()) {
                $outer->orWhereNotNull('ops_manually_finished_at');
            }

            if ($opsBucket === self::BUCKET_COMPLETED && $this->channelFilterIncludesShopee($channelFilter)) {
                $outer->orWhereRaw($this->shopeeReturnWithPostedSellPredicateSql());
            }
        });

        if ($opsBucket !== self::BUCKET_COMPLETED
            && $opsBucket !== self::BUCKET_NEED_AWB_PRINT
            && $this->opsManualFinishColumnAvailable()) {
            $query->whereNull('ops_manually_finished_at');
        }
    }

    private function channelFilterIncludesShopee(string $channelFilter): bool
    {
        foreach ($this->scopesForChannelFilter($channelFilter) as $scope) {
            if ($scope['channel'] === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{channel: string, platform: string|null}>
     */
    private function scopesForChannelFilter(string $channelFilter): array
    {
        return match ($channelFilter) {
            'shopee' => [['channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'platform' => null]],
            'tiktok' => [['channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'platform' => 'tiktok']],
            'tokopedia' => [['channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'platform' => 'tokopedia']],
            default => [
                ['channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'platform' => null],
                ['channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'platform' => 'tiktok'],
                ['channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'platform' => 'tokopedia'],
            ],
        };
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function applyAllBucketSort(Builder $query): void
    {
        $query->getQuery()->orders = [];

        if ($this->workflowStatusColumnAvailable()) {
            $ready = addslashes(MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS);
            $query->orderBy(new Expression(
                "CASE WHEN workflow_status = '{$ready}' THEN 0 ELSE 1 END"
            ))
                ->orderByDesc('last_event_at')
                ->orderByDesc('id');

            return;
        }

        if ($this->opsBucketCodeColumnAvailable()) {
            $unprocessed = addslashes(self::BUCKET_UNPROCESSED);
            $query->orderBy(new Expression(
                "CASE WHEN ops_bucket_code = '{$unprocessed}' THEN 0 ELSE 1 END"
            ))
                ->orderByDesc('last_event_at')
                ->orderByDesc('id');

            return;
        }

        $priorityCase = $this->unprocessedPriorityCaseSql();
        $query->orderBy(new Expression($priorityCase))
            ->orderByDesc('last_event_at')
            ->orderByDesc('id');
    }

    public function cardTitle(string $bucket): string
    {
        return match ($bucket) {
            self::BUCKET_ALL => 'Semua',
            self::BUCKET_UNPAID => 'Belum dibayar',
            self::BUCKET_ERROR => 'Error',
            self::BUCKET_UNPROCESSED => 'Siap proses',
            self::BUCKET_NEED_AWB_PRINT => 'Perlu scan AWB',
            self::BUCKET_READY_TO_SHIP => 'Siap kirim',
            self::BUCKET_IN_TRANSIT => 'Dalam pengiriman',
            self::BUCKET_COMPLETED => 'Selesai',
            self::BUCKET_REQUEST_CANCEL => 'Request batal',
            self::BUCKET_CANCELLED => 'Dibatalkan',
            default => $bucket,
        };
    }

    /**
     * Ops queue pill on Current orders list rows (unprocessed shows AWB sub-stages per channel).
     */
    public function rowOpsBucketChipLabel(MarketplaceChannelOrder $order): ?string
    {
        $bucket = $this->resolveOpsBucketCodeForOrder($order);
        if ($bucket === null) {
            return null;
        }

        if ($bucket === self::BUCKET_UNPROCESSED && $this->channelUsesLinearAwbSubChips($order)) {
            $sub = $this->unprocessedSubStageChipLabel($order);
            if ($sub !== null) {
                return $sub;
            }
        }

        return $this->cardTitle($bucket);
    }

    /**
     * Reverse-map a stored platform order_status to the ops queue bucket (Current orders UI).
     */
    public function resolveOpsBucketCodeForOrder(MarketplaceChannelOrder $order): ?string
    {
        if ($this->orderOpsManuallyFinished($order)) {
            return self::BUCKET_COMPLETED;
        }

        if ($this->shopeeReturnWithPostedSell($order)) {
            return self::BUCKET_COMPLETED;
        }

        $bucket = $this->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform,
            $order->order_status,
            $order->awb_printed_at !== null,
            (int) ($order->posted_transaction_id ?? 0) > 0
                ? (int) $order->posted_transaction_id
                : null,
            $this->awbScannedFlagForOrder($order),
            $this->awbMintaDoneForOrder($order),
            $this->orderReadyToShipCleared($order),
            $this->orderHasPostAwbCancelProgress($order),
        );

        return $this->applyResolveOnlyOpsBucketOverrides($order, $bucket);
    }

    /**
     * List/chip overrides that must not change raw status→bucket helpers (on_order, workflow gates).
     */
    private function applyResolveOnlyOpsBucketOverrides(MarketplaceChannelOrder $order, ?string $bucket): ?string
    {
        if ($bucket !== self::BUCKET_IN_TRANSIT) {
            return $bucket;
        }

        if ($this->orderReadyToShipCleared($order)) {
            return $bucket;
        }

        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return $bucket;
        }

        $statusKey = match (strtolower((string) $order->channel)) {
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK => strtoupper((string) $order->commerce_platform) === 'TOKOPEDIA'
                ? 'tokopedia'
                : 'tiktok',
            default => null,
        };

        if (! in_array($statusKey, ['tiktok', 'tokopedia'], true)) {
            return $bucket;
        }

        if ($this->awbScannedFlagForOrder($order) === true) {
            return self::BUCKET_READY_TO_SHIP;
        }

        return self::BUCKET_UNPROCESSED;
    }

    /**
     * $postedTransactionId no longer changes the bucket: a buyer cancel request (Shopee IN_CANCEL) stays in
     * Request Batal after the SELL is posted, because the parcel may still be waiting for the courier.
     */
    public function opsBucketForOrderStatus(
        string $channel,
        ?string $commercePlatform,
        ?string $orderStatus,
        ?bool $awbPrinted = null,
        ?int $postedTransactionId = null,
        ?bool $awbScanned = null,
        ?bool $awbMintaDone = null,
        ?bool $readyToShipCleared = false,
        ?bool $postAwbCancelProgress = null,
    ): ?string {
        if ($orderStatus === null || trim($orderStatus) === '') {
            return null;
        }

        $upper = self::normalizeOrderStatusKey($orderStatus);
        if (str_starts_with($upper, MarketplaceWebhookStatusPresenter::TRACKING_PREFIX)
            || str_starts_with($upper, MarketplaceWebhookStatusPresenter::FULFILLMENT_PREFIX)) {
            return null;
        }

        if ($this->shopeeStaleProcessedWithMintaDone($channel, $upper, $awbMintaDone)) {
            $upper = 'READY_TO_SHIP';
        }

        $statusKey = match (strtolower($channel)) {
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE => 'shopee',
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK => strtoupper((string) $commercePlatform) === 'TOKOPEDIA'
                ? 'tokopedia'
                : 'tiktok',
            default => null,
        };

        if ($statusKey === null) {
            return null;
        }

        if ($statusKey === 'shopee' && $this->shopeeManualFinishQueueStatus($upper)) {
            return self::BUCKET_UNPROCESSED;
        }

        if ($readyToShipCleared === true) {
            $handoffBucket = $this->resolveOpsBucketAfterManualCourierHandoff($statusKey, $upper);
            if ($handoffBucket !== null) {
                return $handoffBucket;
            }
        }

        foreach (self::ALLOWED as $bucket) {
            if ($bucket === self::BUCKET_ALL) {
                continue;
            }
            $statuses = array_map('strtoupper', $this->statusesForBucket($statusKey, $bucket));
            if (in_array($upper, $statuses, true)) {
                if ($this->readyTabRequiresAwbScan($statusKey, $upper)) {
                    if ($readyToShipCleared === true && $bucket === self::BUCKET_READY_TO_SHIP) {
                        continue;
                    }

                    if ($awbScanned === true && $this->readyTabScanSatisfied($statusKey, $awbMintaDone)) {
                        return $bucket;
                    }

                    return self::BUCKET_UNPROCESSED;
                }

                if ($this->shopeeReadyTabRequiresAwb($statusKey, $upper) && $awbPrinted !== true) {
                    return self::BUCKET_UNPROCESSED;
                }

                if ($readyToShipCleared === true && $bucket === self::BUCKET_READY_TO_SHIP) {
                    continue;
                }

                return $bucket;
            }
        }

        return null;
    }

    /**
     * Manual Sudah diserahkan kurir: leave pre-ship tabs even when order_status is stale pre-ship.
     */
    private function resolveOpsBucketAfterManualCourierHandoff(string $statusKey, string $upperStatus): ?string
    {
        foreach ([self::BUCKET_CANCELLED, self::BUCKET_REQUEST_CANCEL] as $bucket) {
            $statuses = array_map('strtoupper', $this->statusesForBucket($statusKey, $bucket));
            if (in_array($upperStatus, $statuses, true)) {
                return $bucket;
            }
        }

        // Sudah diserahkan kurir: stay on Siap kirim until native SELL posts.
        return self::BUCKET_READY_TO_SHIP;
    }

    /**
     * A Shopee return (TO_RETURN) whose SELL is posted. Nothing is left to do on Current orders: "Tandai
     * selesai" is refused for it and the parcel is handled on the Returns page, so it is listed under Selesai
     * and not in Siap Proses. Without a SELL the order stays in Siap Proses, for "Tandai selesai".
     */
    public function shopeeReturnWithPostedSell(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            || ! $this->shopeeManualFinishQueueStatus(self::normalizeOrderStatusKey($order->order_status))) {
            return false;
        }

        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return true;
        }

        return Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')
            && (bool) ($order->native_marketplace_posted ?? false);
    }

    /** SQL twin of {@see shopeeReturnWithPostedSell()}. */
    public function shopeeReturnWithPostedSellPredicateSql(): string
    {
        $statuses = array_values(array_filter(array_map(
            static fn (string $s) => strtoupper(trim($s)),
            (array) config('marketplace.ops_manual_finish.shopee_statuses', ['TO_RETURN']),
        )));
        if ($statuses === [] || ! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            return '0 = 1';
        }

        $list = implode(',', array_map(static fn (string $s) => "'".addslashes($s)."'", $statuses));
        $posted = Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')
            ? '(posted_transaction_id > 0 OR native_marketplace_posted = 1)'
            : 'posted_transaction_id > 0';

        return "(channel = '".MarketplaceWebhookRecorder::CHANNEL_SHOPEE."' AND "
            .$this->orderStatusKeySql()." IN ({$list}) AND {$posted})";
    }

    private function shopeeManualFinishQueueStatus(string $upperStatus): bool
    {
        $allowed = array_map(
            static fn (string $s) => strtoupper(trim($s)),
            (array) config('marketplace.ops_manual_finish.shopee_statuses', ['TO_RETURN']),
        );

        return in_array($upperStatus, $allowed, true);
    }

    private function orderStatusCountsAsPreShipOps(string $statusKey, string $upperStatus): bool
    {
        foreach ([self::BUCKET_UNPROCESSED, self::BUCKET_READY_TO_SHIP] as $bucket) {
            $statuses = array_map('strtoupper', $this->statusesForBucket($statusKey, $bucket));
            if (in_array($upperStatus, $statuses, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function statusesForBucket(string $scope, string $bucket): array
    {
        $map = match ($scope) {
            'shopee' => self::SHOPEE_STATUSES,
            'tokopedia' => self::TOKOPEDIA_STATUSES,
            default => self::TIKTOK_STATUSES,
        };

        return $map[$bucket] ?? [];
    }

    private function unprocessedPriorityCaseSql(): string
    {
        $parts = [];
        if ($this->shopeeAwbGateEnabled()) {
            $parts[] = '('.$this->shopeePreSiapKirimChannelPredicateSql('shopee').')';
        } else {
            foreach ($this->statusesForBucket('shopee', self::BUCKET_UNPROCESSED) as $status) {
                $parts[] = "(channel = 'shopee' AND ".$this->orderStatusKeySql()." = '".addslashes(strtoupper($status))."')";
            }
        }
        if ($this->marketplaceAwbScanGateEnabled()) {
            $parts[] = "(channel = 'tiktok' AND (commerce_platform IS NULL OR commerce_platform = '' OR UPPER(commerce_platform) != 'TOKOPEDIA') AND ".$this->tiktokPreSiapKirimStatusPredicateSql().')';
            $parts[] = "(channel = 'tiktok' AND UPPER(COALESCE(commerce_platform, '')) = 'TOKOPEDIA' AND ".$this->tiktokPreSiapKirimStatusPredicateSql().')';
        } else {
            foreach ($this->statusesForBucket('tiktok', self::BUCKET_UNPROCESSED) as $status) {
                $esc = addslashes($status);
                $parts[] = "(channel = 'tiktok' AND ".$this->orderStatusKeySql()." = '{$esc}' AND (commerce_platform IS NULL OR commerce_platform = '' OR UPPER(commerce_platform) != 'TOKOPEDIA'))";
                $parts[] = "(channel = 'tiktok' AND ".$this->orderStatusKeySql()." = '{$esc}' AND UPPER(COALESCE(commerce_platform, '')) = 'TOKOPEDIA')";
            }
        }

        if ($parts === []) {
            return '0';
        }

        return 'CASE WHEN '.implode(' OR ', $parts).' THEN 0 ELSE 1 END';
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $outer
     */
    private function appendScopeClause(
        Builder $outer,
        string $channel,
        ?string $platformScope,
        string $opsBucket,
        string $boolean,
    ): void {
        $statusKey = match ($platformScope) {
            'tokopedia' => 'tokopedia',
            'tiktok' => 'tiktok',
            default => $channel,
        };
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK && $opsBucket === self::BUCKET_REQUEST_CANCEL) {
            $outer->{$boolean}(function (Builder $inner) use ($channel, $platformScope): void {
                $inner->where('channel', $channel);
                $this->applyCommercePlatformScope($inner, $platformScope);
                $inner->whereRaw($this->tiktokRequestCancelPredicateSql());
            });

            return;
        }

        $statuses = $this->statusesForBucket($statusKey, $opsBucket);
        if ($statuses === []) {
            // No status of this channel belongs to the tab: list nothing. Adding no clause listed every order.
            $outer->whereRaw('1 = 0', [], $boolean === 'orWhere' ? 'or' : 'and');

            return;
        }

        $upperStatuses = array_map(static fn (string $s) => strtoupper($s), $statuses);

        $outer->{$boolean}(function (Builder $inner) use ($channel, $platformScope, $upperStatuses, $opsBucket): void {
            $inner->where('channel', $channel);
            $this->applyCommercePlatformScope($inner, $platformScope);

            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $this->marketplaceAwbGateEnabled()) {
                $this->applyShopeeAwbScopedStatuses($inner, $opsBucket, $upperStatuses);

                return;
            }

            if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK && $this->marketplaceAwbScanGateEnabled()) {
                $this->applyTikTokAwbScopedStatuses($inner, $opsBucket, $upperStatuses);

                return;
            }

            if ($opsBucket === self::BUCKET_READY_TO_SHIP) {
                $inner->where(function (Builder $group) use ($upperStatuses): void {
                    $group->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses);
                    if ($this->readyToShipClearColumnAvailable()) {
                        $group->orWhere(function (Builder $handoff): void {
                            $this->applyReadyToShipHandoffStillInSiapKirim($handoff);
                        });
                    }
                });

                return;
            }

            $inner->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses);
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $inner
     * @param  list<string>  $upperStatuses
     */
    private function applyShopeeAwbScopedStatuses(Builder $inner, string $opsBucket, array $upperStatuses): void
    {
        if ($opsBucket === self::BUCKET_REQUEST_CANCEL) {
            $inner->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses);

            return;
        }

        if ($opsBucket === self::BUCKET_UNPROCESSED) {
            $inner->whereRaw($this->shopeePreSiapKirimStatusPredicateSql());
            if ($this->readyToShipClearColumnAvailable()) {
                $inner->whereNull('ready_to_ship_cleared_at');
            }

            return;
        }

        if ($opsBucket === self::BUCKET_READY_TO_SHIP) {
            $inner->where(function (Builder $group) use ($upperStatuses): void {
                $group->where(function (Builder $ready) use ($upperStatuses): void {
                    $ready->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses);
                    $this->applyShopeeReadyToShipAwbGateConstraints($ready);
                })->orWhere(function (Builder $stale): void {
                    $stale->whereRaw($this->shopeeStaleProcessedMintaDonePredicateSql());
                    $this->applyShopeeReadyToShipAwbGateConstraints($stale);
                });
                if ($this->readyToShipClearColumnAvailable()) {
                    $group->orWhere(function (Builder $handoff): void {
                        $this->applyReadyToShipHandoffStillInSiapKirim($handoff);
                    });
                }
            });

            return;
        }

        if ($opsBucket === self::BUCKET_IN_TRANSIT) {
            $inner->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses);

            return;
        }

        $inner->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses);
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $inner
     * @param  list<string>  $upperStatuses
     */
    private function applyTikTokAwbScopedStatuses(Builder $inner, string $opsBucket, array $upperStatuses): void
    {
        if ($opsBucket === self::BUCKET_UNPROCESSED) {
            $inner->whereRaw($this->tiktokPreSiapKirimStatusPredicateSql());
            $inner->whereRaw($this->tiktokNotRequestCancelPredicateSql());
            if ($this->readyToShipClearColumnAvailable()) {
                $inner->whereNull('ready_to_ship_cleared_at');
            }

            return;
        }

        if ($opsBucket === self::BUCKET_READY_TO_SHIP) {
            $inner->whereRaw($this->tiktokNotRequestCancelPredicateSql());
            $inner->where(function (Builder $group) use ($upperStatuses): void {
                $group->where(function (Builder $scanned) use ($upperStatuses): void {
                    $scanned->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses)
                        ->whereRaw('awb_scanned_at IS NOT NULL');
                });
                if ($this->readyToShipClearColumnAvailable()) {
                    $group->orWhere(function (Builder $handoff): void {
                        $this->applyReadyToShipHandoffStillInSiapKirim($handoff);
                    });
                }
            });

            return;
        }

        if ($opsBucket === self::BUCKET_IN_TRANSIT) {
            $inner->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses);

            return;
        }

        $inner->whereIn(DB::raw($this->orderStatusKeySql()), $upperStatuses);
    }

    /**
     * @return array<string, int>
     */
    /**
     * Stored ops_bucket_code can lag when order_status becomes IN_CANCEL after AWB print.
     *
     * @param  array<string, int>  $counts
     */
    private function reconcileLiveRequestCancelBucketCounts(
        Builder $baseQuery,
        array &$counts,
        string $channelFilter,
    ): void {
        $predicate = $this->bucketMembershipPredicateSql(self::BUCKET_REQUEST_CANCEL, $channelFilter);
        if ($predicate === '0') {
            return;
        }

        $liveRequestCancel = (clone $baseQuery)->whereRaw('('.$predicate.')')->count();
        $cachedRequestCancel = (int) ($counts[self::BUCKET_REQUEST_CANCEL] ?? 0);
        if ($liveRequestCancel === $cachedRequestCancel) {
            return;
        }

        $miscoded = (clone $baseQuery)
            ->whereRaw('('.$predicate.')')
            ->where(function (Builder $query): void {
                $query->whereNull('ops_bucket_code')
                    ->orWhere('ops_bucket_code', '!=', self::BUCKET_REQUEST_CANCEL);
            })
            ->selectRaw('ops_bucket_code, COUNT(*) as miscount')
            ->groupBy('ops_bucket_code')
            ->pluck('miscount', 'ops_bucket_code');

        foreach ($miscoded as $bucketCode => $miscount) {
            $bucket = is_string($bucketCode) ? trim($bucketCode) : '';
            if ($bucket === '' || ! isset($counts[$bucket])) {
                continue;
            }
            $counts[$bucket] = max(0, (int) $counts[$bucket] - (int) $miscount);
        }

        $counts[self::BUCKET_REQUEST_CANCEL] = $liveRequestCancel;
    }

    private function aggregateBucketCountsByWorkflow(Builder $baseQuery): array
    {
        $resolver = app(MarketplaceChannelOrderWorkflowResolver::class);
        $parts = ['COUNT(*) AS `'.self::BUCKET_ALL.'`'];

        foreach (self::ALLOWED as $bucket) {
            if ($bucket === self::BUCKET_ALL) {
                continue;
            }

            if ($bucket === self::BUCKET_ERROR) {
                $parts[] = 'COUNT(CASE WHEN '.$this->errorTabPredicateSql().' THEN 1 END) AS `'.self::BUCKET_ERROR.'`';

                continue;
            }

            if ($bucket === self::BUCKET_NEED_AWB_PRINT) {
                $parts[] = 'COUNT(CASE WHEN ('.$this->needAwbPrintPredicateSql().') THEN 1 END) AS `'.self::BUCKET_NEED_AWB_PRINT.'`';

                continue;
            }

            $workflow = $resolver->workflowFromOpsBucket($bucket);
            if ($workflow !== null) {
                $esc = addslashes($workflow);
                $parts[] = "COUNT(CASE WHEN workflow_status = '{$esc}' THEN 1 END) AS `{$bucket}`";
            } else {
                $parts[] = "0 AS `{$bucket}`";
            }
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $parts[] = 'COUNT(CASE WHEN posted_transaction_id > 0 THEN 1 END) AS native_posted';
        }

        $row = (clone $baseQuery)->selectRaw(implode(', ', $parts))->toBase()->first();

        $counts = [];
        foreach (self::ALLOWED as $bucket) {
            $counts[$bucket] = (int) ($row?->{$bucket} ?? 0);
        }
        if (isset($row?->native_posted)) {
            $counts['native_posted'] = (int) $row->native_posted;
        }

        return $counts;
    }

    private function aggregateBucketCountsByColumn(Builder $baseQuery): array
    {
        $parts = ['COUNT(*) AS `'.self::BUCKET_ALL.'`'];

        foreach (self::ALLOWED as $bucket) {
            if ($bucket === self::BUCKET_ALL) {
                continue;
            }

            if ($bucket === self::BUCKET_ERROR) {
                $parts[] = 'COUNT(CASE WHEN '.$this->errorTabPredicateSql().' THEN 1 END) AS `'.self::BUCKET_ERROR.'`';

                continue;
            }

            if ($bucket === self::BUCKET_NEED_AWB_PRINT) {
                $parts[] = 'COUNT(CASE WHEN ('.$this->needAwbPrintPredicateSql().') THEN 1 END) AS `'.self::BUCKET_NEED_AWB_PRINT.'`';

                continue;
            }

            $esc = addslashes($bucket);
            $parts[] = "COUNT(CASE WHEN ops_bucket_code = '{$esc}' THEN 1 END) AS `{$bucket}`";
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $parts[] = 'COUNT(CASE WHEN posted_transaction_id > 0 THEN 1 END) AS native_posted';
        }

        $row = (clone $baseQuery)->selectRaw(implode(', ', $parts))->toBase()->first();

        $counts = [];
        foreach (self::ALLOWED as $bucket) {
            $counts[$bucket] = (int) ($row?->{$bucket} ?? 0);
        }
        if (isset($row?->native_posted)) {
            $counts['native_posted'] = (int) $row->native_posted;
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    public function emptyBucketCounts(): array
    {
        $counts = [];
        foreach (self::ALLOWED as $bucket) {
            $counts[$bucket] = 0;
        }

        return $counts;
    }

    private function opsBucketCodeColumnAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code');
    }

    public function usesWorkflowStatusColumn(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', MarketplaceChannelOrder::COL_WORKFLOW_STATUS);
    }

    private function workflowStatusColumnAvailable(): bool
    {
        return $this->usesWorkflowStatusColumn();
    }

    /** The rows of the Error tab. */
    public function errorTabPredicateSql(): string
    {
        return $this->errorStatusColumnAvailable()
            ? 'error_status IS NOT NULL'.$this->opsManualFinishExcludeSqlSuffix()
            : '1 = 0';
    }

    private function errorStatusColumnAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'error_status');
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyWorkflowStatusFilter(Builder $query, string $opsBucket): void
    {
        $workflow = app(MarketplaceChannelOrderWorkflowResolver::class)->workflowFromOpsBucket($opsBucket);
        if ($workflow !== null) {
            $query->where(MarketplaceChannelOrder::COL_WORKFLOW_STATUS, $workflow);

            return;
        }

        if ($opsBucket === self::BUCKET_ALL) {
            return;
        }

        $query->whereRaw('1 = 0');
    }

    private function marketplaceAwbGateEnabled(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_printed_at');
    }

    private function shopeeAwbGateEnabled(): bool
    {
        return $this->marketplaceAwbGateEnabled();
    }

    private function awbDocumentColumnsAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_printed_at');
    }

    private function shopeeReadyTabRequiresAwb(string $statusKey, string $upperOrderStatus): bool
    {
        if ($statusKey !== 'shopee' || ! $this->shopeeAwbGateEnabled()) {
            return false;
        }

        $ready = array_map(
            'strtoupper',
            $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
        );

        return in_array($upperOrderStatus, $ready, true);
    }

    private function readyTabRequiresAwbScan(string $statusKey, string $upperOrderStatus): bool
    {
        if (! $this->marketplaceAwbScanGateEnabled()) {
            return false;
        }

        if ($statusKey === 'shopee' && $this->marketplaceAwbGateEnabled()) {
            $ready = array_map(
                'strtoupper',
                $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
            );

            return in_array($upperOrderStatus, $ready, true);
        }

        if (in_array($statusKey, ['tiktok', 'tokopedia'], true)) {
            $ready = array_map(
                'strtoupper',
                $this->statusesForBucket($statusKey, self::BUCKET_READY_TO_SHIP),
            );

            return in_array($upperOrderStatus, $ready, true);
        }

        return false;
    }

    private function readyTabScanSatisfied(string $statusKey, ?bool $awbMintaDone): bool
    {
        if ($statusKey === 'shopee') {
            return $awbMintaDone === true;
        }

        return true;
    }

    public function awbScannedFlagForOrder(MarketplaceChannelOrder $order): ?bool
    {
        if (! $this->marketplaceAwbScanGateEnabled()) {
            return null;
        }

        return $order->awb_scanned_at !== null;
    }

    private function marketplaceAwbScanGateEnabled(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at');
    }

    private function shopeeAwbScanGateEnabled(): bool
    {
        return $this->marketplaceAwbScanGateEnabled();
    }

    private function channelUsesLinearAwbSubChips(MarketplaceChannelOrder $order): bool
    {
        $channel = strtolower((string) $order->channel);

        return $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            || $channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyPostAwbCancelProgressConstraints(Builder $query): void
    {
        $query->whereRaw($this->postAwbCancelProgressCoreSql());
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyCommercePlatformScope(Builder $query, ?string $scope): void
    {
        if ($scope === 'tokopedia') {
            $query->whereRaw('UPPER(COALESCE(commerce_platform, "")) = ?', ['TOKOPEDIA']);

            return;
        }

        if ($scope === 'tiktok') {
            $query->where(function (Builder $inner): void {
                $inner->whereNull('commerce_platform')
                    ->orWhere('commerce_platform', '')
                    ->orWhereRaw('UPPER(commerce_platform) != ?', ['TOKOPEDIA']);
            });
        }
    }

    private function needAwbPrintPredicateSql(): string
    {
        $clauses = array_filter([
            $this->shopeeAwaitingAwbScanClauseSql(),
            $this->tiktokAwaitingAwbScanClauseSql(),
        ]);

        if ($clauses === []) {
            return '0';
        }

        return '('.implode(' OR ', $clauses).')'.$this->opsManualFinishExcludeSqlSuffix();
    }

    private function shopeeAwaitingAwbScanClauseSql(): ?string
    {
        if (! $this->marketplaceAwbGateEnabled() || ! $this->marketplaceAwbScanGateEnabled()) {
            return null;
        }

        $channelEsc = addslashes(MarketplaceWebhookRecorder::CHANNEL_SHOPEE);
        $statusExpr = $this->orderStatusKeySql();
        $ready = array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
        );

        $minta = $this->awbDocumentColumnsAvailable()
            ? $this->awbMintaDonePredicateSql()
            : 'awb_printed_at IS NOT NULL';

        $stale = $this->shopeeStaleProcessedMintaDonePredicateSql();

        return "channel = '{$channelEsc}' AND awb_scanned_at IS NULL AND ({$minta}) AND ({$statusExpr} IN ("
            .implode(',', $ready).") OR {$stale})";
    }

    /**
     * The "Perlu Scan" tab (ari, 2027-01-02): orders that wait for the AWB scan and are still in the Siap
     * Proses queue. An order handed to the courier by button has left that queue, so it is not listed.
     * Reading the stored bucket first keeps the list and its number on mco_ops_last_ev_idx.
     */
    public function waitingForScanTabPredicateSql(): string
    {
        $sql = '('.$this->needAwbPrintPredicateSql().')';

        return $this->opsBucketCodeColumnAvailable()
            ? MarketplaceChannelOrder::COL_OPS_BUCKET_CODE." = '".self::BUCKET_UNPROCESSED."' AND ".$sql
            : $sql;
    }

    /**
     * Since when an order waits for the scan: Minta AWB in Aria, else the label, else (label made outside
     * Aria) the last push of the marketplace. SQL twin of {@see self::waitingForScanSince()}.
     */
    public function waitingForScanSinceSql(): string
    {
        return 'COALESCE('.implode(', ', $this->waitingForScanSinceColumns()).')';
    }

    /**
     * Null when the order does not wait for the scan in the Siap Proses queue.
     */
    public function waitingForScanSince(MarketplaceChannelOrder $order): ?CarbonInterface
    {
        if (! $this->qualifiesForAwaitingAwbScan($order) || $this->orderOpsManuallyFinished($order)) {
            return null;
        }
        if ($this->opsBucketCodeColumnAvailable()
            && $order->{MarketplaceChannelOrder::COL_OPS_BUCKET_CODE} !== self::BUCKET_UNPROCESSED) {
            return null;
        }

        foreach ($this->waitingForScanSinceColumns() as $column) {
            $at = $order->{$column};
            if ($at instanceof CarbonInterface) {
                return $at;
            }
        }

        return null;
    }

    /** True once an order has waited for the scan longer than a day (ari: "usually belum scan only lasts a day"). */
    public static function waitingForScanIsLate(CarbonInterface $since): bool
    {
        return $since->lt(self::waitingForScanLateBefore());
    }

    public static function waitingForScanLateBefore(): CarbonInterface
    {
        return now()->subHours(self::WAITING_FOR_SCAN_LATE_AFTER_HOURS);
    }

    /**
     * Adds the two Perlu Scan numbers (all, and those that wait longer than a day) to a count that already
     * reads the Siap Proses rows, so the pill costs no query of its own.
     */
    public function addWaitingForScanCountColumns(QueryBuilder $query): void
    {
        $waiting = '('.$this->waitingForScanTabPredicateSql().')';
        $query->selectRaw(
            'COUNT(CASE WHEN '.$waiting.' THEN 1 END) AS waiting_for_scan'
            .', COUNT(CASE WHEN '.$waiting.' AND '.$this->waitingForScanSinceSql().' < ? THEN 1 END) AS waiting_for_scan_late',
            [self::waitingForScanLateBefore()->format('Y-m-d H:i:s')],
        );
    }

    /**
     * Narrows a list to the Perlu Scan orders that wait longer than a day.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function applyWaitingForScanLateFilter(Builder $query): void
    {
        $query->whereRaw('('.$this->waitingForScanTabPredicateSql().')')
            ->whereRaw($this->waitingForScanSinceSql().' < ?', [self::waitingForScanLateBefore()->format('Y-m-d H:i:s')]);
    }

    /**
     * Oldest wait first: the orders somebody has to look at are on top of the "Perlu Scan" tab.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function applyWaitingForScanSort(Builder $query): void
    {
        $query->getQuery()->orders = [];
        $query->orderBy(new Expression($this->waitingForScanSinceSql()))->orderBy('id');
    }

    /** @return list<string> */
    private function waitingForScanSinceColumns(): array
    {
        $columns = [];
        if ($this->awbDocumentColumnsAvailable()) {
            $columns[] = 'awb_document_requested_at';
            $columns[] = 'awb_document_ready_at';
        }
        if ($this->marketplaceAwbGateEnabled()) {
            $columns[] = 'awb_printed_at';
        }

        return [...$columns, 'last_event_at', 'first_received_at'];
    }

    public function qualifiesForAwaitingAwbScan(MarketplaceChannelOrder $order): bool
    {
        if (! $this->marketplaceAwbScanGateEnabled() || $order->awb_scanned_at !== null) {
            return false;
        }

        $channel = strtolower((string) $order->channel);
        $upper = strtoupper(trim((string) ($order->order_status ?? '')));

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            if (! $this->awbMintaDoneForOrder($order)) {
                return false;
            }

            $ready = array_map(
                'strtoupper',
                $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
            );

            return in_array($upper, $ready, true)
                || ($upper === 'PROCESSED' && $this->awbMintaDoneForOrder($order));
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $statusKey = strtoupper((string) $order->commerce_platform) === 'TOKOPEDIA'
                ? 'tokopedia'
                : 'tiktok';
            $ready = array_map(
                'strtoupper',
                $this->statusesForBucket($statusKey, self::BUCKET_READY_TO_SHIP),
            );

            return in_array($upper, $ready, true);
        }

        return false;
    }

    private function tiktokAwaitingAwbScanClauseSql(): ?string
    {
        if (! $this->marketplaceAwbScanGateEnabled()) {
            return null;
        }

        $channelEsc = addslashes(MarketplaceWebhookRecorder::CHANNEL_TIKTOK);
        $statusExpr = $this->orderStatusKeySql();
        $ready = array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $this->statusesForBucket('tiktok', self::BUCKET_READY_TO_SHIP),
        );

        return "channel = '{$channelEsc}' AND awb_scanned_at IS NULL AND {$statusExpr} IN (".implode(',', $ready).')';
    }

    public function awbMintaDoneForOrder(MarketplaceChannelOrder $order): bool
    {
        if ($this->awbDocumentColumnsAvailable()) {
            return $order->awb_document_requested_at !== null
                || $order->awb_document_ready_at !== null;
        }

        return $order->awb_printed_at !== null;
    }

    /**
     * Post-AWB Request Batal gate (Minta AWB done, label printed/ready, scan, or tracking present).
     */
    public function orderHasPostAwbCancelProgress(MarketplaceChannelOrder $order): bool
    {
        if ($this->awbMintaDoneForOrder($order)) {
            return true;
        }

        if ($order->awb_printed_at !== null) {
            return true;
        }

        if ($this->marketplaceAwbScanGateEnabled() && $order->awb_scanned_at !== null) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'tracking_number')
            && filled($order->tracking_number ?? null)) {
            return true;
        }

        return false;
    }

    private function postAwbCancelProgressSatisfied(
        ?bool $postAwbCancelProgress,
        ?bool $awbPrinted,
        ?bool $awbMintaDone,
    ): bool {
        if ($postAwbCancelProgress === true) {
            return true;
        }
        if ($postAwbCancelProgress === false) {
            return false;
        }

        return $awbMintaDone === true || $awbPrinted === true;
    }

    private function postAwbCancelProgressCoreSql(): string
    {
        $parts = [];
        if ($this->awbDocumentColumnsAvailable()) {
            $parts[] = '('.$this->awbMintaDonePredicateSql().')';
        }
        $parts[] = 'awb_printed_at IS NOT NULL';
        if ($this->marketplaceAwbScanGateEnabled()) {
            $parts[] = 'awb_scanned_at IS NOT NULL';
        }
        if (Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            $parts[] = "(tracking_number IS NOT NULL AND TRIM(tracking_number) != '')";
        }

        return '('.implode(' OR ', $parts).')';
    }

    private function postAwbCancelProgressPredicateSql(): string
    {
        return ' AND '.$this->postAwbCancelProgressCoreSql();
    }

    private function awbMintaDonePredicateSql(): string
    {
        return 'awb_document_requested_at IS NOT NULL OR awb_document_ready_at IS NOT NULL';
    }

    private function shopeeStaleProcessedWithMintaDone(
        string $channel,
        string $upperOrderStatus,
        ?bool $awbMintaDone,
    ): bool {
        return strtolower($channel) === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            && $this->shopeeAwbGateEnabled()
            && $upperOrderStatus === 'PROCESSED'
            && $awbMintaDone === true;
    }

    /**
     * Shopee PROCESSED summary with Minta AWB done — treat like READY_TO_SHIP for ops gates (not Siap proses).
     */
    private function shopeeStaleProcessedMintaDonePredicateSql(): string
    {
        return '('.$this->orderStatusKeySql().' = \'PROCESSED\' AND ('.$this->awbMintaDonePredicateSql().'))';
    }

    private function shopeeReadyToShipAwbGateSqlSuffix(): string
    {
        if ($this->shopeeAwbScanGateEnabled()) {
            $sql = ' AND awb_scanned_at IS NOT NULL';
            if ($this->awbDocumentColumnsAvailable()) {
                $sql .= ' AND ('.$this->awbMintaDonePredicateSql().')';
            } else {
                $sql .= ' AND awb_printed_at IS NOT NULL';
            }

            return $sql;
        }

        return ' AND awb_printed_at IS NOT NULL';
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyShopeeReadyToShipAwbGateConstraints(Builder $query): void
    {
        if ($this->shopeeAwbScanGateEnabled()) {
            $query->whereNotNull('awb_scanned_at');
            if ($this->awbDocumentColumnsAvailable()) {
                $query->where(function (Builder $minta): void {
                    $minta->whereNotNull('awb_document_requested_at')
                        ->orWhereNotNull('awb_document_ready_at');
                });
            } else {
                $query->whereNotNull('awb_printed_at');
            }

            return;
        }

        $query->whereNotNull('awb_printed_at');
    }

    /**
     * Dec 25: Sudah diserahkan kurir — stay on Siap kirim until native SELL posts.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyReadyToShipHandoffStillInSiapKirim(Builder $query): void
    {
        $query->whereNotNull('ready_to_ship_cleared_at')
            ->where(function (Builder $notPosted): void {
                $notPosted->whereNull('posted_transaction_id')
                    ->orWhere('posted_transaction_id', '<=', 0);
            });

        if (Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
            $query->where('native_marketplace_posted', false);
        }
    }

    public function orderReadyToShipCleared(MarketplaceChannelOrder $order): bool
    {
        return $this->readyToShipClearColumnAvailable()
            && filled($order->ready_to_ship_cleared_at ?? null);
    }

    private function readyToShipClearColumnAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_at');
    }

    private function readyToShipClearSqlSuffix(): string
    {
        return $this->readyToShipClearColumnAvailable()
            ? ' AND ready_to_ship_cleared_at IS NULL'
            : '';
    }

    public function orderOpsManuallyFinished(MarketplaceChannelOrder $order): bool
    {
        return $this->opsManualFinishColumnAvailable()
            && filled($order->ops_manually_finished_at ?? null);
    }

    private function opsManualFinishColumnAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_at');
    }

    private function opsManualFinishExcludeSqlSuffix(): string
    {
        return $this->opsManualFinishColumnAvailable()
            ? ' AND ops_manually_finished_at IS NULL'
            : '';
    }

    private function opsManualFinishIncludedPredicateSql(): string
    {
        return 'ops_manually_finished_at IS NOT NULL';
    }

    public function unprocessedSubStageChipLabel(MarketplaceChannelOrder $order): ?string
    {
        if ($this->qualifiesForAwaitingAwbScan($order)) {
            return 'Perlu scan AWB';
        }

        if ($this->awbDocumentColumnsAvailable()) {
            if ($order->awb_document_ready_at !== null && $order->awb_printed_at === null) {
                return 'AWB ready';
            }

            if ($order->awb_document_requested_at !== null && $order->awb_document_ready_at === null) {
                return 'Menunggu label';
            }
        }

        return 'Siap proses';
    }

    private function shopeePreSiapKirimChannelPredicateSql(string $channelEsc): string
    {
        return "channel = '{$channelEsc}' AND ".$this->shopeePreSiapKirimStatusPredicateSql();
    }

    private function shopeePreSiapKirimStatusPredicateSql(): string
    {
        $statusExpr = $this->orderStatusKeySql();
        $ready = array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
        );
        $gateNotMet = $this->shopeeReadyToShipGateNotMetPredicateSql();

        return '('
            ."({$statusExpr} = 'PROCESSED' OR {$statusExpr} IN (".implode(',', $ready).'))'
            ." AND {$gateNotMet})";
    }

    private function shopeeReadyToShipGateNotMetPredicateSql(): string
    {
        if ($this->shopeeAwbScanGateEnabled()) {
            $sql = '(awb_scanned_at IS NULL';
            if ($this->awbDocumentColumnsAvailable()) {
                $sql .= ' OR NOT ('.$this->awbMintaDonePredicateSql().')';
            } else {
                $sql .= ' OR awb_printed_at IS NULL';
            }

            return $sql.')';
        }

        return 'awb_printed_at IS NULL';
    }

    private function tiktokPreSiapKirimStatusPredicateSql(): string
    {
        $statusExpr = $this->orderStatusKeySql();
        $shipment = array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $this->statusesForBucket('tiktok', self::BUCKET_UNPROCESSED),
        );
        $collection = array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $this->statusesForBucket('tiktok', self::BUCKET_READY_TO_SHIP),
        );
        $gateNotMet = $this->tiktokReadyToShipGateNotMetPredicateSql();

        return '('
            ."{$statusExpr} IN (".implode(',', $shipment).')'
            ." OR ({$statusExpr} IN (".implode(',', $collection).") AND {$gateNotMet}))";
    }

    private function tiktokReadyToShipGateNotMetPredicateSql(): string
    {
        return $this->marketplaceAwbScanGateEnabled()
            ? 'awb_scanned_at IS NULL'
            : '1 = 0';
    }

    private function manualCourierHandoffPreShipStatusSql(string $statusKey): string
    {
        $upper = [];
        foreach ([self::BUCKET_UNPROCESSED, self::BUCKET_READY_TO_SHIP] as $bucket) {
            foreach ($this->statusesForBucket($statusKey, $bucket) as $status) {
                $upper[] = "'".addslashes(strtoupper($status))."'";
            }
        }

        $upper = array_values(array_unique($upper));
        if ($upper === []) {
            return '0 = 1';
        }

        return $this->orderStatusKeySql().' IN ('.implode(',', $upper).')';
    }

    /**
     * TikTok / Tokopedia have no order status for a buyer cancel request (Shopee has IN_CANCEL), so their
     * Request Batal rows are the ones the workflow resolver marked: it reads the request from the order detail.
     */
    private function tiktokRequestCancelPredicateSql(): string
    {
        if (! $this->workflowStatusColumnAvailable()) {
            return '1 = 0';
        }

        return "workflow_status = '".MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL."'";
    }

    /** One tab per request: a TikTok / Tokopedia order in Request Batal leaves Siap Proses and Siap Kirim. */
    private function tiktokNotRequestCancelPredicateSql(): string
    {
        if (! $this->workflowStatusColumnAvailable()) {
            return '1 = 1';
        }

        return "(workflow_status IS NULL OR workflow_status <> '".MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL."')";
    }

    private function tiktokNotRequestCancelSqlSuffix(): string
    {
        return ' AND '.$this->tiktokNotRequestCancelPredicateSql();
    }

    private function tiktokReadyToShipAwbGateSqlSuffix(): string
    {
        return $this->marketplaceAwbScanGateEnabled()
            ? ' AND awb_scanned_at IS NOT NULL'
            : '';
    }
}
