<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ops queue buckets for marketplace_channel_orders (Current orders view).
 *
 * Unprocessed (Siap proses) = pre-arrange queue: Shopee PROCESSED; TikTok AWAITING_SHIPMENT (Jubelio / Seller Center parity).
 * Shopee READY_TO_SHIP / RETRY_SHIP without awb_printed_at → need_awb_print (Perlu cetak AWB), not Siap proses.
 * Ready to ship (Shopee) = READY_TO_SHIP / RETRY_SHIP + Minta AWB done (awb_document_requested_at or
 * awb_document_ready_at) + awb_scanned_at when the scan column exists. Unduh AWB (awb_printed_at) is optional —
 * ops may Lewati scan after Minta AWB without downloading. TikTok AWAITING_COLLECTION only (no AWB/scan gate).
 * Request batal = Shopee IN_CANCEL still awaiting seller accept/reject (Jubelio Request Batal parity): no native SELL
 * posted yet and AWB not printed — excludes stale IN_CANCEL after reject+ship or post-sell.
 */
class MarketplaceChannelOrderOpsBucket
{
    public const BUCKET_ALL = 'all';

    public const BUCKET_UNPROCESSED = 'unprocessed';

    public const BUCKET_READY_TO_SHIP = 'ready_to_ship';

    public const BUCKET_IN_TRANSIT = 'in_transit';

    public const BUCKET_COMPLETED = 'completed';

    public const BUCKET_CANCELLED = 'cancelled';

    /** Label PDF ready at marketplace but not yet printed in Aria (Cetak AWB). */
    public const BUCKET_NEED_AWB_PRINT = 'need_awb_print';

    /** Buyer requested cancel; seller still must accept/reject (Shopee IN_CANCEL). */
    public const BUCKET_REQUEST_CANCEL = 'request_cancel';

    public const DEFAULT_ORDERS_VIEW = self::BUCKET_UNPROCESSED;

    /** @var list<string> */
    public const ALLOWED = [
        self::BUCKET_ALL,
        self::BUCKET_UNPROCESSED,
        self::BUCKET_NEED_AWB_PRINT,
        self::BUCKET_READY_TO_SHIP,
        self::BUCKET_IN_TRANSIT,
        self::BUCKET_COMPLETED,
        self::BUCKET_REQUEST_CANCEL,
        self::BUCKET_CANCELLED,
    ];

    /** @var array<string, list<string>> */
    private const SHOPEE_STATUSES = [
        self::BUCKET_UNPROCESSED => ['PROCESSED'],
        self::BUCKET_READY_TO_SHIP => ['READY_TO_SHIP', 'RETRY_SHIP'],
        self::BUCKET_IN_TRANSIT => ['SHIPPED', 'TO_CONFIRM_RECEIVE'],
        self::BUCKET_COMPLETED => ['COMPLETED'],
        self::BUCKET_REQUEST_CANCEL => ['IN_CANCEL'],
        self::BUCKET_CANCELLED => ['CANCELLED', 'CANCELED'],
    ];

    /** @var array<string, list<string>> */
    private const TIKTOK_STATUSES = [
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
            return $this->aggregateBucketCountsByColumn($baseQuery);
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
        $statuses = $this->statusesForBucket($statusKey, $opsBucket);
        if ($statuses === []) {
            return '';
        }

        $upperList = implode(',', array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $statuses,
        ));

        $platformSql = match ($platformScope) {
            'tokopedia' => " AND UPPER(COALESCE(commerce_platform, '')) = 'TOKOPEDIA'",
            'tiktok' => " AND (commerce_platform IS NULL OR commerce_platform = '' OR UPPER(commerce_platform) != 'TOKOPEDIA')",
            default => '',
        };

        $channelEsc = addslashes($channel);
        $statusExpr = 'UPPER(TRIM(order_status))';

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $this->shopeeAwbGateEnabled()) {
            if ($opsBucket === self::BUCKET_UNPROCESSED) {
                $unprocessed = array_map(
                    static fn (string $s) => "'".addslashes(strtoupper($s))."'",
                    $this->statusesForBucket('shopee', self::BUCKET_UNPROCESSED),
                );

                $sql = "channel = '{$channelEsc}' AND {$statusExpr} IN (".implode(',', $unprocessed).')';
                $sql .= ' AND NOT '.$this->shopeeStaleProcessedMintaDonePredicateSql();

                return $sql.$this->opsManualFinishExcludeSqlSuffix();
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

        $clause = "channel = '{$channelEsc}'{$platformSql} AND {$statusExpr} IN ({$upperList})";

        if ($opsBucket === self::BUCKET_REQUEST_CANCEL) {
            $clause .= $this->activeCancelRequestPredicateSql();
        }

        if ($opsBucket === self::BUCKET_READY_TO_SHIP) {
            $clause .= $this->readyToShipClearSqlSuffix();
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

        if ($useCachedOpsBucketColumn && $this->opsBucketCodeColumnAvailable()) {
            $query->where('ops_bucket_code', $opsBucket);

            return;
        }

        if ($opsBucket === self::BUCKET_NEED_AWB_PRINT) {
            $query->whereRaw('('.$this->needAwbPrintPredicateSql().')');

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
        });

        if ($opsBucket !== self::BUCKET_COMPLETED
            && $opsBucket !== self::BUCKET_NEED_AWB_PRINT
            && $this->opsManualFinishColumnAvailable()) {
            $query->whereNull('ops_manually_finished_at');
        }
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
        $priorityCase = $this->unprocessedPriorityCaseSql();
        $query->getQuery()->orders = [];
        $query->orderBy(new Expression($priorityCase))
            ->orderByDesc('last_event_at')
            ->orderByDesc('id');
    }

    public function cardTitle(string $bucket): string
    {
        return match ($bucket) {
            self::BUCKET_ALL => 'Semua',
            self::BUCKET_UNPROCESSED => 'Siap proses',
            self::BUCKET_NEED_AWB_PRINT => 'Perlu cetak AWB',
            self::BUCKET_READY_TO_SHIP => 'Siap kirim',
            self::BUCKET_IN_TRANSIT => 'Dalam pengiriman',
            self::BUCKET_COMPLETED => 'Selesai',
            self::BUCKET_REQUEST_CANCEL => 'Request batal',
            self::BUCKET_CANCELLED => 'Dibatalkan',
            default => $bucket,
        };
    }

    /**
     * Ops queue pill on Current orders list rows (may differ from tab card title for need_awb_print).
     */
    public function rowOpsBucketChipLabel(MarketplaceChannelOrder $order): ?string
    {
        $bucket = $this->resolveOpsBucketCodeForOrder($order);
        if ($bucket === null) {
            return null;
        }

        if ($bucket === self::BUCKET_NEED_AWB_PRINT && $this->qualifiesForAwaitingAwbScan($order)) {
            return 'Perlu scan AWB';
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

        if ($this->qualifiesForNeedAwbPrintBucket($order)) {
            return self::BUCKET_NEED_AWB_PRINT;
        }

        return $this->opsBucketForOrderStatus(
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
        );
    }

    public function opsBucketForOrderStatus(
        string $channel,
        ?string $commercePlatform,
        ?string $orderStatus,
        ?bool $awbPrinted = null,
        ?int $postedTransactionId = null,
        ?bool $awbScanned = null,
        ?bool $awbMintaDone = null,
        ?bool $readyToShipCleared = false,
    ): ?string {
        if ($orderStatus === null || trim($orderStatus) === '') {
            return null;
        }

        $upper = strtoupper(trim($orderStatus));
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

        foreach (self::ALLOWED as $bucket) {
            if ($bucket === self::BUCKET_ALL) {
                continue;
            }
            $statuses = array_map('strtoupper', $this->statusesForBucket($statusKey, $bucket));
            if (in_array($upper, $statuses, true)) {
                if ($this->shopeeReadyTabRequiresAwbScan($statusKey, $upper)) {
                    if ($readyToShipCleared === true && $bucket === self::BUCKET_READY_TO_SHIP) {
                        continue;
                    }

                    if ($awbMintaDone === true && $awbScanned === true) {
                        return $bucket;
                    }

                    return self::BUCKET_NEED_AWB_PRINT;
                }

                if ($this->shopeeReadyTabRequiresAwb($statusKey, $upper) && $awbPrinted !== true) {
                    return self::BUCKET_NEED_AWB_PRINT;
                }

                if ($bucket === self::BUCKET_REQUEST_CANCEL
                    && ! $this->qualifiesForActiveCancelRequest($awbPrinted, $postedTransactionId)) {
                    return null;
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
        foreach ($this->statusesForBucket('shopee', self::BUCKET_UNPROCESSED) as $status) {
            $parts[] = "(channel = 'shopee' AND UPPER(TRIM(order_status)) = '".addslashes($status)."')";
        }
        foreach ($this->statusesForBucket('tiktok', self::BUCKET_UNPROCESSED) as $status) {
            $esc = addslashes($status);
            $parts[] = "(channel = 'tiktok' AND UPPER(TRIM(order_status)) = '{$esc}' AND (commerce_platform IS NULL OR commerce_platform = '' OR UPPER(commerce_platform) != 'TOKOPEDIA'))";
            $parts[] = "(channel = 'tiktok' AND UPPER(TRIM(order_status)) = '{$esc}' AND UPPER(COALESCE(commerce_platform, '')) = 'TOKOPEDIA')";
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
        $statuses = $this->statusesForBucket($statusKey, $opsBucket);
        if ($statuses === []) {
            return;
        }

        $upperStatuses = array_map(static fn (string $s) => strtoupper($s), $statuses);

        $outer->{$boolean}(function (Builder $inner) use ($channel, $platformScope, $upperStatuses, $opsBucket): void {
            $inner->where('channel', $channel);
            $this->applyCommercePlatformScope($inner, $platformScope);

            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && $this->shopeeAwbGateEnabled()) {
                $this->applyShopeeAwbScopedStatuses($inner, $opsBucket, $upperStatuses);

                return;
            }

            if ($opsBucket === self::BUCKET_REQUEST_CANCEL) {
                $this->applyActiveCancelRequestConstraints($inner);
            }

            if ($opsBucket === self::BUCKET_READY_TO_SHIP && $this->readyToShipClearColumnAvailable()) {
                $inner->whereNull('ready_to_ship_cleared_at');
            }

            $inner->whereIn(DB::raw('UPPER(TRIM(order_status))'), $upperStatuses);
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $inner
     * @param  list<string>  $upperStatuses
     */
    private function applyShopeeAwbScopedStatuses(Builder $inner, string $opsBucket, array $upperStatuses): void
    {
        if ($opsBucket === self::BUCKET_REQUEST_CANCEL) {
            $inner->whereIn(DB::raw('UPPER(TRIM(order_status))'), $upperStatuses);
            $this->applyActiveCancelRequestConstraints($inner);

            return;
        }

        if ($opsBucket === self::BUCKET_UNPROCESSED) {
            $unprocessedStatuses = array_map(
                static fn (string $s) => strtoupper($s),
                $this->statusesForBucket('shopee', self::BUCKET_UNPROCESSED),
            );
            $inner->whereIn(DB::raw('UPPER(TRIM(order_status))'), $unprocessedStatuses);
            $inner->whereRaw('NOT '.$this->shopeeStaleProcessedMintaDonePredicateSql());

            return;
        }

        if ($opsBucket === self::BUCKET_READY_TO_SHIP) {
            $inner->where(function (Builder $group) use ($upperStatuses): void {
                $group->where(function (Builder $ready) use ($upperStatuses): void {
                    $ready->whereIn(DB::raw('UPPER(TRIM(order_status))'), $upperStatuses);
                    $this->applyShopeeReadyToShipAwbGateConstraints($ready);
                })->orWhere(function (Builder $stale): void {
                    $stale->whereRaw($this->shopeeStaleProcessedMintaDonePredicateSql());
                    $this->applyShopeeReadyToShipAwbGateConstraints($stale);
                });
            });
            if ($this->readyToShipClearColumnAvailable()) {
                $inner->whereNull('ready_to_ship_cleared_at');
            }

            return;
        }

        $inner->whereIn(DB::raw('UPPER(TRIM(order_status))'), $upperStatuses);
    }

    /**
     * @return array<string, int>
     */
    private function aggregateBucketCountsByColumn(Builder $baseQuery): array
    {
        $parts = ['COUNT(*) AS `'.self::BUCKET_ALL.'`'];

        foreach (self::ALLOWED as $bucket) {
            if ($bucket === self::BUCKET_ALL) {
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

    private function shopeeAwbGateEnabled(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_printed_at');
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

    private function shopeeReadyTabRequiresAwbScan(string $statusKey, string $upperOrderStatus): bool
    {
        if ($statusKey !== 'shopee' || ! $this->shopeeAwbScanGateEnabled()) {
            return false;
        }

        $ready = array_map(
            'strtoupper',
            $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
        );

        return in_array($upperOrderStatus, $ready, true);
    }

    public function awbScannedFlagForOrder(MarketplaceChannelOrder $order): ?bool
    {
        if (! $this->shopeeAwbScanGateEnabled()) {
            return null;
        }

        return $order->awb_scanned_at !== null;
    }

    private function shopeeAwbScanGateEnabled(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at');
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function activeCancelRequestPredicateSql(): string
    {
        $parts = [];
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $parts[] = '(posted_transaction_id IS NULL OR posted_transaction_id <= 0)';
        }
        if ($this->shopeeAwbGateEnabled()) {
            $parts[] = 'awb_printed_at IS NULL';
        }

        if ($parts === []) {
            return '';
        }

        return ' AND '.implode(' AND ', $parts);
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyActiveCancelRequestConstraints(Builder $query): void
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $query->where(function (Builder $posted): void {
                $posted->whereNull('posted_transaction_id')
                    ->orWhere('posted_transaction_id', '<=', 0);
            });
        }

        if ($this->shopeeAwbGateEnabled()) {
            $query->whereNull('awb_printed_at');
        }
    }

    private function qualifiesForActiveCancelRequest(?bool $awbPrinted, ?int $postedTransactionId): bool
    {
        if ($postedTransactionId !== null && $postedTransactionId > 0) {
            return false;
        }

        if ($this->shopeeAwbGateEnabled() && $awbPrinted === true) {
            return false;
        }

        return true;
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
        $clauses = [];

        if ($this->awbDocumentColumnsAvailable()) {
            $clauses[] = '(awb_document_ready_at IS NOT NULL AND awb_printed_at IS NULL AND '.$this->notPostShipOrderStatusSql().')';
        }

        if ($this->shopeeAwbGateEnabled()) {
            $clauses[] = '('.$this->needAwbPrintShopeeClauseSql().')';
        }

        if ($this->shopeeAwaitingAwbScanClauseSql() !== null) {
            $clauses[] = '('.$this->shopeeAwaitingAwbScanClauseSql().')';
        }

        if ($clauses === []) {
            return '0';
        }

        $predicate = implode(' OR ', $clauses);

        return '('.$predicate.')'.$this->opsManualFinishExcludeSqlSuffix();
    }

    private function needAwbPrintShopeeClauseSql(): string
    {
        $channelEsc = addslashes(MarketplaceWebhookRecorder::CHANNEL_SHOPEE);
        $statusExpr = 'UPPER(TRIM(order_status))';
        $ready = array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
        );

        $mintaClause = $this->awbDocumentColumnsAvailable()
            ? 'NOT ('.$this->awbMintaDonePredicateSql().')'
            : 'awb_printed_at IS NULL';

        $scanClause = $this->shopeeAwbScanGateEnabled() ? ' AND awb_scanned_at IS NULL' : '';

        return "channel = '{$channelEsc}' AND {$statusExpr} IN (".implode(',', $ready).") AND {$mintaClause}{$scanClause}";
    }

    private function shopeeAwaitingAwbScanClauseSql(): ?string
    {
        if (! $this->shopeeAwbGateEnabled() || ! $this->shopeeAwbScanGateEnabled()) {
            return null;
        }

        $channelEsc = addslashes(MarketplaceWebhookRecorder::CHANNEL_SHOPEE);
        $statusExpr = 'UPPER(TRIM(order_status))';
        $ready = array_map(
            static fn (string $s) => "'".addslashes(strtoupper($s))."'",
            $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
        );

        $minta = $this->awbDocumentColumnsAvailable()
            ? $this->awbMintaDonePredicateSql()
            : 'awb_printed_at IS NOT NULL';

        return "channel = '{$channelEsc}' AND {$statusExpr} IN (".implode(',', $ready).") AND ({$minta}) AND awb_scanned_at IS NULL";
    }

    /**
     * Platform status already past AWB queue (in transit, done, cancel) — do not keep on need_awb_print.
     */
    private function orderMapsToPostShipOpsBucket(MarketplaceChannelOrder $order): bool
    {
        $bucket = $this->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform,
            $order->order_status,
            null,
            null,
            null,
            null,
            $this->orderReadyToShipCleared($order),
        );

        return in_array($bucket, [
            self::BUCKET_IN_TRANSIT,
            self::BUCKET_COMPLETED,
            self::BUCKET_CANCELLED,
            self::BUCKET_REQUEST_CANCEL,
        ], true);
    }

    private function notPostShipOrderStatusSql(): string
    {
        $statuses = [];
        foreach (['shopee', 'tiktok', 'tokopedia'] as $scope) {
            foreach ([
                self::BUCKET_IN_TRANSIT,
                self::BUCKET_COMPLETED,
                self::BUCKET_CANCELLED,
                self::BUCKET_REQUEST_CANCEL,
            ] as $bucket) {
                foreach ($this->statusesForBucket($scope, $bucket) as $status) {
                    $statuses[strtoupper(trim($status))] = true;
                }
            }
        }

        $quoted = array_map(
            static fn (string $s) => "'".addslashes($s)."'",
            array_keys($statuses),
        );

        return 'UPPER(TRIM(order_status)) NOT IN ('.implode(',', $quoted).')';
    }

    private function qualifiesForNeedAwbPrintBucket(MarketplaceChannelOrder $order): bool
    {
        if ($this->qualifiesForAwaitingAwbScan($order)) {
            return true;
        }

        if ($this->shopeeAwbScanGateEnabled()
            && $order->awb_scanned_at !== null
            && $this->awbMintaDoneForOrder($order)) {
            return false;
        }

        if ($order->awb_printed_at !== null) {
            return false;
        }

        if ($this->awbDocumentColumnsAvailable() && $order->awb_document_ready_at !== null) {
            if ($this->orderMapsToPostShipOpsBucket($order)) {
                return false;
            }

            return true;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            || ! $this->shopeeAwbGateEnabled()) {
            return false;
        }

        $upper = strtoupper(trim((string) ($order->order_status ?? '')));
        $ready = array_map(
            'strtoupper',
            $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
        );

        return in_array($upper, $ready, true)
            || ($upper === 'PROCESSED' && $this->awbMintaDoneForOrder($order));
    }

    public function qualifiesForAwaitingAwbScan(MarketplaceChannelOrder $order): bool
    {
        if (! $this->shopeeAwbScanGateEnabled()
            || strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            || $order->awb_scanned_at !== null
            || ! $this->awbMintaDoneForOrder($order)) {
            return false;
        }

        $upper = strtoupper(trim((string) ($order->order_status ?? '')));
        $ready = array_map(
            'strtoupper',
            $this->statusesForBucket('shopee', self::BUCKET_READY_TO_SHIP),
        );

        return in_array($upper, $ready, true)
            || ($upper === 'PROCESSED' && $this->awbMintaDoneForOrder($order));
    }

    public function awbMintaDoneForOrder(MarketplaceChannelOrder $order): bool
    {
        if ($this->awbDocumentColumnsAvailable()) {
            return $order->awb_document_requested_at !== null
                || $order->awb_document_ready_at !== null;
        }

        return $order->awb_printed_at !== null;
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
        return '(UPPER(TRIM(order_status)) = \'PROCESSED\' AND ('.$this->awbMintaDonePredicateSql().'))';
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
}