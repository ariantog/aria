<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class MarketplaceWebhookInboxQuery
{
    private const SHIPPING_AGENTS_CACHE_PREFIX = 'omnichannel.webhook.shipping_agents.';

    public function __construct(
        protected MarketplaceWebhookShopWarehouseResolver $shopResolver,
        protected MarketplaceChannelOrderOpsBucket $opsBucket,
        protected OmnichannelUserWarehouseScope $warehouseScope,
        protected OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        protected MarketplaceShippingAgentResolver $shippingAgentResolver,
        protected OmnichannelKurirFilterCatalog $kurirFilterCatalog,
        protected OmnichannelAwbStateOrderFilter $awbStateOrderFilter,
        protected OmnichannelOrdersListStatusFilter $listStatusFilter,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function parseFilters(Request $request): array
    {
        $channel = strtolower(trim((string) $request->query('channel', 'all')));
        if (! in_array($channel, ['all', 'shopee', 'tiktok', 'tokopedia'], true)) {
            $channel = 'all';
        }

        $view = strtolower(trim((string) $request->query('view', 'orders')));
        if (! in_array($view, ['events', 'orders', 'missed_push'], true)) {
            $view = 'orders';
        }

        $orderRef = trim((string) $request->query('order_ref', ''));
        $orderRef = $orderRef !== '' ? $orderRef : null;

        $itemSku = trim((string) $request->query('item_sku', $request->query('sku', '')));
        $itemSku = $itemSku !== '' ? $itemSku : null;

        $tracking = null;
        if ($view === 'orders'
            && Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            $trackingRaw = trim((string) $request->query('tracking', ''));
            $tracking = $trackingRaw !== '' ? $trackingRaw : null;
        }

        $dateRangeExplicit = $request->query->has('date_from') || $request->query->has('date_to');

        $hasOpsParam = $view === 'orders' && $request->query->has('ops_bucket');
        $rawOpsForDate = $hasOpsParam ? strtolower(trim((string) $request->query('ops_bucket', ''))) : '';
        $ordersDateWindow = $view !== 'orders'
            || $dateRangeExplicit
            || filled($orderRef)
            || filled($tracking)
            || ($hasOpsParam && ($rawOpsForDate === '' || $rawOpsForDate === MarketplaceChannelOrderOpsBucket::BUCKET_ALL));

        $dateTo = $ordersDateWindow || $view === 'events'
            ? $this->parseDate($request->query('date_to'), Carbon::now()->endOfDay())
            : null;
        $dateFrom = $ordersDateWindow || $view === 'events'
            ? $this->parseDate(
                $request->query('date_from'),
                Carbon::now()->subDays(7)->startOfDay(),
            )
            : null;

        if ($dateFrom !== null && $dateTo !== null) {
            if (is_string($request->query('date_to')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($request->query('date_to')))) {
                $dateTo = $dateTo->copy()->endOfDay();
            }

            if (is_string($request->query('date_from')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($request->query('date_from')))) {
                $dateFrom = $dateFrom->copy()->startOfDay();
            }

            if ($dateFrom->gt($dateTo)) {
                [$dateFrom, $dateTo] = [$dateTo->copy()->startOfDay(), $dateFrom->copy()->endOfDay()];
            }
        }

        $shopRef = trim((string) $request->query('shop_ref', ''));
        $shopRef = $shopRef !== '' ? $shopRef : null;

        $warehouseId = (int) $request->query('warehouse_id', 0);

        $orderStatus = trim((string) $request->query('order_status', ''));
        $orderStatus = $orderStatus !== '' ? $orderStatus : null;

        $defaultPerPage = 50;
        $perPage = min(max((int) $request->query('per_page', $defaultPerPage), 10), 100);

        $opsBucket = null;
        if ($view === 'orders') {
            $hasOpsParam = $request->query->has('ops_bucket');
            $rawOps = $hasOpsParam ? (string) $request->query('ops_bucket', '') : '';
            if (! $hasOpsParam) {
                $opsBucket = MarketplaceChannelOrderOpsBucket::DEFAULT_ORDERS_VIEW;
            } elseif (trim($rawOps) === '' || strtolower(trim($rawOps)) === MarketplaceChannelOrderOpsBucket::BUCKET_ALL) {
                $opsBucket = MarketplaceChannelOrderOpsBucket::BUCKET_ALL;
            } else {
                $opsBucket = MarketplaceChannelOrderOpsBucket::normalize($rawOps, $view);
            }
        }

        $sellPost = OmnichannelSellPostOrderFilter::normalize(
            $view === 'orders' ? (string) $request->query('sell_post', '') : '',
        );

        $shippingAgent = null;
        if ($view === 'orders') {
            $shippingAgent = $this->shippingAgentResolver->normalizeFilterParam(
                (string) $request->query('shipping_agent', ''),
            );
        }

        $awbState = null;
        if ($view === 'orders') {
            $awbState = OmnichannelAwbStateOrderFilter::normalize(
                (string) $request->query('awb_state', ''),
            );
        }

        $listStatus = $this->listStatusFilter->resolveFromRequest($request, $view, $opsBucket, $sellPost);

        $gudangPindah = false;
        if ($view === 'orders') {
            $gudangPindahRaw = strtolower(trim((string) $request->query('gudang_pindah', '')));
            $gudangPindah = in_array($gudangPindahRaw, ['1', 'true', 'yes', 'on'], true);
        }

        return [
            'channel' => $channel,
            'view' => $view,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'date_range_explicit' => $dateRangeExplicit,
            'apply_date_window' => $view === 'events' || $ordersDateWindow,
            'shop_ref' => $shopRef,
            'warehouse_id' => $warehouseId,
            'order_status' => $orderStatus,
            'order_ref' => $orderRef,
            'item_sku' => $itemSku,
            'tracking' => $tracking,
            'per_page' => $perPage,
            'ops_bucket' => $opsBucket,
            'sell_post' => $sellPost,
            'shipping_agent' => $shippingAgent,
            'awb_state' => $awbState,
            'list_status' => $listStatus,
            'list_status_tokens' => $listStatus['tokens'] ?? [],
            'gudang_pindah' => $gudangPindah,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function eventsQuery(array $filters): Builder
    {
        $query = MarketplaceWebhookEvent::query()->orderByDesc('received_at')->orderByDesc('id');

        $this->applyChannel($query, $filters['channel']);
        $this->applyDateRange($query, 'received_at', $filters);
        $this->applyShopAndWarehouse($query, 'shop_ref', $filters);
        $this->applyOrderStatus($query, 'order_status', $filters['order_status']);
        $this->applyOrderRef($query, $filters);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function ordersQuery(array $filters, ?User $viewer = null): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->with([
                'lastWebhookEvent:id,channel,commerce_platform',
            ]);

        $this->warehouseScope->applyOrdersScope($query, $viewer);

        $this->applyChannel($query, $filters['channel']);
        $this->applyDateRange($query, MarketplaceChannelOrderOrderedAtResolver::ordersDateColumn(), $filters);
        $this->applyShopAndWarehouse($query, 'shop_ref', $filters);
        $this->applyOrderStatus($query, 'order_status', $filters['order_status']);
        $this->applyOrderRef($query, $filters);
        $this->applyItemSku($query, $filters);
        $this->applyTracking($query, $filters);

        $skipOpsBucket = filled($filters['tracking'] ?? null)
            || $this->orderRefSearchSkipsOpsBucket($filters);
        if (! $skipOpsBucket) {
            $this->listStatusFilter->applyToOrdersQuery($query, $filters, $filters['channel'], false);
        }

        $this->applyShippingAgentFilter($query, $filters['shipping_agent'] ?? null);

        if (filled($filters['awb_state'] ?? null)) {
            $this->awbStateOrderFilter->apply($query, $filters['awb_state']);
        }

        if (! empty($filters['gudang_pindah'])) {
            app(MarketplaceChannelOrderWarehouseRelocation::class)->applyHasRelocationLogFilter($query);
        }

        $useAllBucketSort = $this->listStatusFilter->usesAllBucketSort($filters, $skipOpsBucket);

        if ($useAllBucketSort) {
            $this->opsBucket->applyAllBucketSort($query);
        } elseif ($this->listStatusFilter->listsOnlyWaitingForScan($filters, $skipOpsBucket)) {
            $this->opsBucket->applyWaitingForScanSort($query);
        } else {
            $query->orderByDesc('last_event_at')->orderByDesc('id');
        }

        return $query;
    }

    /**
     * Base orders query with shared list filters but without ops_bucket (for stat cards).
     *
     * @param  array<string, mixed>  $filters
     */
    public function ordersQueryForStats(array $filters, ?User $viewer = null): Builder
    {
        $filtersWithoutOps = $filters;
        $filtersWithoutOps['ops_bucket'] = null;

        $query = MarketplaceChannelOrder::query();
        $this->warehouseScope->applyOrdersScope($query, $viewer);
        $this->applyChannel($query, $filtersWithoutOps['channel']);
        $this->applyDateRange($query, MarketplaceChannelOrderOrderedAtResolver::ordersDateColumn(), $filtersWithoutOps);
        $this->applyShopAndWarehouse($query, 'shop_ref', $filtersWithoutOps);
        $this->applyOrderStatus($query, 'order_status', $filtersWithoutOps['order_status']);
        $this->applyOrderRef($query, $filtersWithoutOps);
        $this->applyTracking($query, $filtersWithoutOps);

        $this->applyShippingAgentFilter($query, $filtersWithoutOps['shipping_agent'] ?? null);

        if (filled($filtersWithoutOps['awb_state'] ?? null)) {
            $this->awbStateOrderFilter->apply($query, $filtersWithoutOps['awb_state']);
        }

        return $query;
    }

    /**
     * Distinct shipping agents for the orders filter dropdown (scoped date window, max 50).
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public function distinctShippingAgentOptions(array $filters, ?User $viewer = null): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
            return [];
        }

        $ttl = max(30, (int) config('marketplace.dashboard_cache.shop_warehouse_resolver_ttl_seconds', 120));
        $cacheKey = self::SHIPPING_AGENTS_CACHE_PREFIX.$this->shippingAgentsFingerprint($filters);

        $distinctFromDb = Cache::remember($cacheKey, $ttl, function () use ($filters, $viewer): array {
            $scoped = $filters;
            $scoped['shipping_agent'] = null;
            $scoped['ops_bucket'] = null;
            $scoped['sell_post'] = null;

            $query = $this->ordersQueryForStats($scoped, $viewer);
            $query->getQuery()->orders = null;
            $query->reorder();

            return $query
                ->whereNotNull('shipping_agent')
                ->where('shipping_agent', '!=', '')
                ->select('shipping_agent')
                ->distinct()
                ->orderBy('shipping_agent')
                ->limit(50)
                ->pluck('shipping_agent')
                ->map(fn ($v) => (string) $v)
                ->filter()
                ->values()
                ->all();
        });

        return $this->kurirFilterCatalog->optionsForDropdown($distinctFromDb);
    }

    /**
     * Jubelio-style invoice search: order_ref only → skip ops tab. Explicit ops_bucket / status[] → keep ops filter.
     *
     * @param  array<string, mixed>  $filters
     */
    private function applyShippingAgentFilter(Builder $query, mixed $shippingAgent): void
    {
        if (! filled($shippingAgent)) {
            return;
        }

        $values = $this->kurirFilterCatalog->sqlMatchValuesForFilter((string) $shippingAgent);
        if ($values === []) {
            $query->where('shipping_agent', (string) $shippingAgent);

            return;
        }

        if (count($values) === 1) {
            $query->where('shipping_agent', $values[0]);

            return;
        }

        $query->whereIn('shipping_agent', $values);
    }

    /**
     * Jubelio-style invoice search: order_ref only → skip ops tab. Explicit ops_bucket / status[] → keep ops filter.
     *
     * @param  array<string, mixed>  $filters
     */
    private function orderRefSearchSkipsOpsBucket(array $filters): bool
    {
        if (! filled($filters['order_ref'] ?? null)) {
            return false;
        }

        $resolution = $filters['list_status'] ?? null;
        if (! is_array($resolution)) {
            return true;
        }

        $mode = (string) ($resolution['mode'] ?? 'default');
        if ($mode === 'union') {
            $opsBuckets = $resolution['ops_buckets'] ?? [];
            $sellPosts = $resolution['sell_posts'] ?? [];

            return $opsBuckets === [] && $sellPosts === [];
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function shippingAgentsFingerprint(array $filters): string
    {
        $payload = [
            'channel' => (string) ($filters['channel'] ?? 'all'),
            'date_from' => (string) ($filters['date_from'] ?? ''),
            'date_to' => (string) ($filters['date_to'] ?? ''),
            'warehouse_id' => (string) ($filters['warehouse_id'] ?? ''),
            'shop_ref' => (string) ($filters['shop_ref'] ?? ''),
            'order_ref' => (string) ($filters['order_ref'] ?? ''),
            'awb_state' => (string) ($filters['awb_state'] ?? ''),
        ];

        return hash('xxh128', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * Distinct order_status values for the filter dropdown (same scope minus status filter).
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    protected function parseDate(mixed $value, Carbon $default): Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return $default->copy();
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return $default->copy();
        }
    }

    /**
     * @param  Builder<MarketplaceWebhookEvent>|Builder<MarketplaceChannelOrder>  $query
     * @param  array<string, mixed>  $filters
     */
    protected function applyShopAndWarehouse(Builder $query, string $shopColumn, array $filters): void
    {
        if (filled($filters['shop_ref'])) {
            $query->where($shopColumn, $filters['shop_ref']);
        }

        $warehouseId = (int) ($filters['warehouse_id'] ?? 0);
        if ($warehouseId <= 0) {
            return;
        }

        $shopRefs = $this->shopResolver->shopRefsForWarehouse($warehouseId);

        $model = $query->getModel();
        if ($model instanceof MarketplaceChannelOrder
            && Schema::hasColumn($model->getTable(), 'aria_warehouse_id')) {
            $query->where(function (Builder $inner) use ($shopRefs, $warehouseId, $shopColumn): void {
                $inner->where('aria_warehouse_id', $warehouseId);
                if ($shopRefs !== []) {
                    $inner->orWhere(function (Builder $unassigned) use ($shopRefs, $shopColumn): void {
                        $unassigned->where(function (Builder $nullish): void {
                            $nullish->whereNull('aria_warehouse_id')
                                ->orWhere('aria_warehouse_id', '<=', 0);
                        })->whereIn($shopColumn, $shopRefs);
                    });
                }
            });

            return;
        }

        if ($shopRefs === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn($shopColumn, $shopRefs);
    }

    /**
     * @param  Builder<MarketplaceWebhookEvent>|Builder<MarketplaceChannelOrder>  $query
     */
    protected function applyChannel(Builder $query, string $channel): void
    {
        if ($channel === 'all') {
            return;
        }

        if ($channel === 'tokopedia') {
            $query->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->whereRaw('UPPER(COALESCE(commerce_platform, "")) = ?', ['TOKOPEDIA']);

            return;
        }

        if ($channel === 'tiktok') {
            $query->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where(function (Builder $inner): void {
                    $inner->whereNull('commerce_platform')
                        ->orWhere('commerce_platform', '')
                        ->orWhereRaw('UPPER(commerce_platform) != ?', ['TOKOPEDIA']);
                });

            return;
        }

        $query->where('channel', $channel);
    }

    /**
     * @param  Builder<MarketplaceWebhookEvent>|Builder<MarketplaceChannelOrder>  $query
     */
    protected function applyOrderStatus(Builder $query, string $column, ?string $orderStatus): void
    {
        if (! filled($orderStatus)) {
            return;
        }

        $query->where($column, 'like', '%'.$orderStatus.'%');
    }

    /**
     * When searching by order ref, skip the date window so ops can locate an order by id alone.
     *
     * @param  Builder<MarketplaceWebhookEvent>|Builder<MarketplaceChannelOrder>  $query
     * @param  array<string, mixed>  $filters
     */
    protected function applyDateRange(Builder $query, string $column, array $filters): void
    {
        if (filled($filters['order_ref'] ?? null) || filled($filters['tracking'] ?? null)) {
            return;
        }

        if (! ($filters['apply_date_window'] ?? true)) {
            return;
        }

        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;
        if ($dateFrom === null || $dateTo === null) {
            return;
        }

        $query->whereBetween($column, [$dateFrom, $dateTo]);
    }

    /**
     * @param  Builder<MarketplaceWebhookEvent>|Builder<MarketplaceChannelOrder>  $query
     * @param  array<string, mixed>  $filters
     */
    protected function applyOrderRef(Builder $query, array $filters): void
    {
        $orderRef = $filters['order_ref'] ?? null;
        if (! filled($orderRef)) {
            return;
        }

        $query->where('order_ref', 'like', '%'.$orderRef.'%');
    }

    /**
     * Orders whose stored shadow line_summary includes a matching Aria SKU (case-insensitive substring).
     *
     * @param  Builder<MarketplaceChannelOrder>  $query
     * @param  array<string, mixed>  $filters
     */
    protected function applyItemSku(Builder $query, array $filters): void
    {
        $itemSku = $filters['item_sku'] ?? null;
        if (! filled($itemSku) || ! Schema::hasTable('marketplace_order_shadows')) {
            return;
        }

        $needle = '%'.str_replace(
            ['%', '_'],
            ['\\%', '\\_'],
            strtoupper(trim((string) $itemSku)),
        ).'%';

        $query->whereExists(function ($sub) use ($needle) {
            $sub->selectRaw('1')
                ->from('marketplace_order_shadows as mos')
                ->whereColumn('mos.external_order_sn', 'marketplace_channel_orders.order_ref')
                ->whereColumn('mos.channel', 'marketplace_channel_orders.channel')
                ->whereNotNull('mos.line_summary')
                ->whereRaw('UPPER(mos.line_summary) LIKE ?', [$needle]);
        });
    }

    /**
     * @param  Builder<MarketplaceWebhookEvent>|Builder<MarketplaceChannelOrder>  $query
     * @param  array<string, mixed>  $filters
     */
    protected function applyTracking(Builder $query, array $filters): void
    {
        $tracking = $filters['tracking'] ?? null;
        if (! filled($tracking)
            || ! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            return;
        }

        $tracking = trim((string) $tracking);
        $normalized = OmnichannelTrackingCompare::normalize($tracking);
        if ($normalized === '') {
            $query->where('tracking_number', 'like', '%'.$tracking.'%');

            return;
        }

        $query->whereNotNull('tracking_number')
            ->where('tracking_number', '!=', '')
            ->whereRaw(
                "REPLACE(REPLACE(UPPER(TRIM(tracking_number)), ' ', ''), '-', '') LIKE ?",
                ['%'.$normalized.'%'],
            );
    }
}
