<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Parsed list filters + SQL helpers for Omnichannel Returns (parity with Current orders inbox).
 */
class OmnichannelReturnsListFilters
{
    private const SHIPPING_AGENTS_CACHE_PREFIX = 'omnichannel.returns.shipping_agents.';

    public function __construct(
        private MarketplaceShippingAgentResolver $shippingAgentResolver,
        private OmnichannelKurirFilterCatalog $kurirFilterCatalog,
        private OmnichannelUserWarehouseScope $warehouseScope,
        private MarketplaceWebhookShopWarehouseResolver $shopResolver,
    ) {}

    /**
     * @return array{
     *     channel: string,
     *     status: string,
     *     workflow_status: array<string, mixed>,
     *     workflow_status_tokens: list<string>,
     *     invoice: string,
     *     order_ref: ?string,
     *     date_from: string,
     *     date_to: string,
     *     order_status: string,
     *     shop_ref: ?string,
     *     warehouse_id: int,
     *     shipping_agent: ?string,
     *     per_page: int,
     * }
     */
    public function parseFilters(Request $request): array
    {
        $channel = strtolower(trim((string) $request->query('channel', 'all')));
        if (! in_array($channel, ['all', 'shopee', 'tiktok', 'tokopedia'], true)) {
            $channel = 'all';
        }

        $workflowStatus = app(OmnichannelReturnWorkflowStatusFilter::class)->resolveFromRequest($request);

        $orderRef = trim((string) $request->query('order_ref', ''));
        $shopRef = trim((string) $request->query('shop_ref', ''));

        $shippingAgent = $this->shippingAgentResolver->normalizeFilterParam(
            (string) $request->query('shipping_agent', ''),
        );

        return [
            'channel' => $channel,
            'status' => $workflowStatus['status'],
            'workflow_status' => $workflowStatus,
            'workflow_status_tokens' => $workflowStatus['tokens'],
            'invoice' => trim((string) $request->query('invoice', '')),
            'order_ref' => $orderRef !== '' ? $orderRef : null,
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
            'order_status' => trim((string) $request->query('order_status', '')),
            'shop_ref' => $shopRef !== '' ? $shopRef : null,
            'warehouse_id' => max(0, (int) $request->query('warehouse_id', 0)),
            'shipping_agent' => $shippingAgent,
            'per_page' => max(5, min(100, (int) $request->query('per_page', 20))),
        ];
    }

    /**
     * Warehouse ACL, gudang picker, shop, and kurir — after return/channel scopes on the builder.
     *
     * @param  array<string, mixed>  $filters
     * @param  Builder<MarketplaceChannelOrder>  $query
     */
    public function applyWarehouseShopAndKurir(Builder $query, array $filters, ?User $viewer): void
    {
        $this->warehouseScope->applyOrdersScope($query, $viewer);

        if (filled($filters['shop_ref'] ?? null)) {
            $query->where('shop_ref', (string) $filters['shop_ref']);
        }

        $warehouseId = (int) ($filters['warehouse_id'] ?? 0);
        if ($warehouseId > 0 && Schema::hasColumn('marketplace_channel_orders', 'aria_warehouse_id')) {
            $shopRefs = $this->shopResolver->shopRefsForWarehouse($warehouseId);
            $query->where(function (Builder $inner) use ($shopRefs, $warehouseId): void {
                $inner->where('aria_warehouse_id', $warehouseId);
                if ($shopRefs !== []) {
                    $inner->orWhere(function (Builder $unassigned) use ($shopRefs): void {
                        $unassigned->where(function (Builder $nullish): void {
                            $nullish->whereNull('aria_warehouse_id')
                                ->orWhere('aria_warehouse_id', '<=', 0);
                        })->whereIn('shop_ref', $shopRefs);
                    });
                }
            });
        }

        $this->applyShippingAgent($query, $filters['shipping_agent'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public function distinctShippingAgentOptions(array $filters, ?User $viewer): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
            return [];
        }

        $ttl = max(30, (int) config('marketplace.dashboard_cache.shop_warehouse_resolver_ttl_seconds', 120));
        $cacheKey = self::SHIPPING_AGENTS_CACHE_PREFIX.$this->shippingAgentsFingerprint($filters, $viewer);

        $distinctFromDb = Cache::remember($cacheKey, $ttl, function () use ($filters, $viewer): array {
            $scoped = $filters;
            $scoped['shipping_agent'] = null;

            $query = app(OmnichannelMarketplaceReturnWorkflow::class)
                ->baseReturnRowsQuery($scoped, $viewer);
            $query->getQuery()->orders = null;
            $query->reorder();

            // Sorted and cut to 50 here, not in SQL: with ORDER BY + LIMIT the database walks the
            // shipping_agent index over every order instead of reading only the orders on this page.
            return $query
                ->whereNotNull('shipping_agent')
                ->where('shipping_agent', '!=', '')
                ->select('shipping_agent')
                ->distinct()
                ->pluck('shipping_agent')
                ->map(fn ($v) => (string) $v)
                ->filter()
                ->sort()
                ->take(50)
                ->values()
                ->all();
        });

        return $this->kurirFilterCatalog->optionsForDropdown($distinctFromDb);
    }

    /**
     * @param  Builder<MarketplaceChannelOrder>  $query
     */
    private function applyShippingAgent(Builder $query, mixed $shippingAgent): void
    {
        if (! filled($shippingAgent)) {
            return;
        }

        if (! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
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
     * @param  array<string, mixed>  $filters
     */
    private function shippingAgentsFingerprint(array $filters, ?User $viewer): string
    {
        $payload = [
            'channel' => (string) ($filters['channel'] ?? 'all'),
            'date_from' => (string) ($filters['date_from'] ?? ''),
            'date_to' => (string) ($filters['date_to'] ?? ''),
            'warehouse_id' => (string) ($filters['warehouse_id'] ?? ''),
            'shop_ref' => (string) ($filters['shop_ref'] ?? ''),
            'order_ref' => (string) ($filters['order_ref'] ?? ''),
            'viewer' => $viewer?->id ?? 0,
        ];

        return hash('xxh128', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
