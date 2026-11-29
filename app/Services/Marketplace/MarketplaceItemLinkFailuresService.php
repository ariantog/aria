<?php

namespace App\Services\Marketplace;

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\ShopeeItemLinkAttempt;
use App\Models\TikTokShopItemLinkAttempt;
use App\Services\Shopee\ShopeeItemAutoLinkService;
use App\Services\TikTokShop\TikTokShopItemAutoLinkService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MarketplaceItemLinkFailuresService
{
    public function __construct(
        protected MarketplaceUnlinkedItemsService $unlinkedItems,
        protected ShopeeItemAutoLinkService $shopeeAutoLink,
        protected TikTokShopItemAutoLinkService $tiktokAutoLink,
    ) {}

    /**
     * @param  array{warehouse_id?: int|null, channel?: string, stock_only?: bool, q?: string}  $filters
     * @return array{warehouse_id: ?int, channel: string, stock_only: bool, q: string}
     */
    public function normalizeFilters(array $filters): array
    {
        $normalized = $this->unlinkedItems->normalizeFilters([
            'warehouse_id' => $filters['warehouse_id'] ?? null,
            'channel' => $filters['channel'] ?? MarketplaceUnlinkedItemsService::CHANNEL_BOTH,
            'stock_only' => $filters['stock_only'] ?? false,
            'q' => $filters['q'] ?? '',
        ]);

        return $normalized;
    }

    /**
     * @param  array{warehouse_id?: int|null, channel?: string, stock_only?: bool, q?: string}  $filters
     */
    public function paginate(array $filters, int $perPage = 50): LengthAwarePaginator
    {
        $normalized = $this->normalizeFilters($filters);
        $channel = $normalized['channel'];

        if ($channel === MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE) {
            return $this->paginateSingleChannel($normalized, MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE, $perPage);
        }

        if ($channel === MarketplaceUnlinkedItemsService::CHANNEL_TIKTOK) {
            return $this->paginateSingleChannel($normalized, MarketplaceUnlinkedItemsService::CHANNEL_TIKTOK, $perPage);
        }

        return $this->paginateBothChannels($normalized, $perPage);
    }

    /**
     * @param  array{warehouse_id: ?int, channel: string, stock_only: bool, q: string}  $filters
     */
    protected function paginateSingleChannel(array $filters, string $channel, int $perPage): LengthAwarePaginator
    {
        $query = $this->failureQueryForChannel($channel, $filters);

        $paginator = $query
            ->orderBy('items.code')
            ->paginate($perPage)
            ->withQueryString();

        $collection = $paginator->getCollection()->map(
            fn (Item $item) => $this->presentRow($item, $channel, $filters),
        );
        $this->attachListingPushErrors($collection);
        $paginator->setCollection($collection);

        return $paginator;
    }

    /**
     * @param  array{warehouse_id: ?int, channel: string, stock_only: bool, q: string}  $filters
     */
    protected function paginateBothChannels(array $filters, int $perPage): LengthAwarePaginator
    {
        $shopee = $this->failureQueryForChannel(MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE, $filters)
            ->select([
                'items.id',
                'items.code',
                DB::raw("'".MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE."' as failure_channel"),
            ]);

        $tiktok = $this->failureQueryForChannel(MarketplaceUnlinkedItemsService::CHANNEL_TIKTOK, $filters)
            ->select([
                'items.id',
                'items.code',
                DB::raw("'".MarketplaceUnlinkedItemsService::CHANNEL_TIKTOK."' as failure_channel"),
            ]);

        $union = $shopee->unionAll($tiktok);
        $wrapped = DB::query()->fromSub($union, 'failures');

        $page = max(1, (int) request()->query('page', 1));
        $total = (clone $wrapped)->count();
        $slice = (clone $wrapped)
            ->orderBy('code')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        if ($slice->isEmpty()) {
            return new LengthAwarePaginator([], $total, $perPage, $page, [
                'path' => request()->url(),
                'query' => request()->query(),
            ]);
        }

        $itemIds = $slice->pluck('id')->unique()->values()->all();
        $itemsById = Item::query()->whereIn('id', $itemIds)->get()->keyBy('id');

        $rows = $slice->map(function ($row) use ($itemsById, $filters) {
            $item = $itemsById->get((int) $row->id);
            if ($item === null) {
                return null;
            }

            return $this->presentRow($item, (string) $row->failure_channel, $filters);
        })->filter()->values();

        $this->attachListingPushErrors($rows);

        return new LengthAwarePaginator(
            $rows,
            $total,
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'query' => request()->query(),
            ],
        );
    }

    /**
     * @param  array{warehouse_id: ?int, channel: string, stock_only: bool, q: string}  $filters
     */
    protected function failureQueryForChannel(string $channel, array $filters): Builder
    {
        $query = Item::query()
            ->select('items.*')
            ->whereNull('items.deleted_at')
            ->whereIn('items.type', [ItemType::ITEM->value, ItemType::ASSET_LANCAR->value]);

        if ($channel === MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE) {
            $query->where(function (Builder $inner) {
                $inner->whereNull('items.shopee_item_id')
                    ->orWhere('items.shopee_item_id', '<=', 0)
                    ->orWhereNull('items.shopee_model_id')
                    ->orWhere('items.shopee_model_id', '<=', 0);
            })->whereRaw(
                '(select count(*) from shopee_item_link_attempts where shopee_item_link_attempts.item_id = items.id and outcome in (?, ?, ?)) >= ?',
                [
                    ShopeeItemLinkAttempt::OUTCOME_NO_MATCH,
                    ShopeeItemLinkAttempt::OUTCOME_AMBIGUOUS,
                    ShopeeItemLinkAttempt::OUTCOME_API_ERROR,
                    ShopeeItemAutoLinkService::MAX_ATTEMPTS,
                ],
            );
        } else {
            $query->where(function (Builder $inner) {
                $inner->whereNull('items.tiktok_shop_product_id')
                    ->orWhere('items.tiktok_shop_product_id', '=', '')
                    ->orWhereNull('items.tiktok_shop_sku_id')
                    ->orWhere('items.tiktok_shop_sku_id', '=', '');
            })->whereRaw(
                '(select count(*) from tiktok_shop_item_link_attempts where tiktok_shop_item_link_attempts.item_id = items.id and outcome in (?, ?, ?)) >= ?',
                [
                    TikTokShopItemLinkAttempt::OUTCOME_NO_MATCH,
                    TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS,
                    TikTokShopItemLinkAttempt::OUTCOME_API_ERROR,
                    TikTokShopItemAutoLinkService::MAX_ATTEMPTS,
                ],
            );
        }

        if ($filters['q'] !== '') {
            $search = $filters['q'];
            $query->where(function (Builder $inner) use ($search) {
                $inner->where('items.code', 'like', '%'.$search.'%')
                    ->orWhere('items.name', 'like', '%'.$search.'%')
                    ->orWhere('items.legacy_code', 'like', '%'.$search.'%');
            });
        }

        $warehouseId = $filters['warehouse_id'];
        if ($warehouseId !== null && $warehouseId > 0) {
            $query->join('warehouse_item as wi', function ($join) use ($warehouseId, $filters) {
                $join->on('wi.item_id', '=', 'items.id')
                    ->where('wi.warehouse_id', '=', $warehouseId);
                if ($filters['stock_only']) {
                    $join->where('wi.quantity', '>', 0);
                }
            })->addSelect('wi.quantity as warehouse_qty');
        }

        return $query;
    }

    /**
     * @param  array{warehouse_id: ?int, channel: string, stock_only: bool, q: string}  $filters
     * @return array<string, mixed>
     */
    protected function presentRow(Item $item, string $channel, array $filters): array
    {
        $warehouseQty = null;
        if ($filters['warehouse_id'] !== null && isset($item->warehouse_qty)) {
            $warehouseQty = (int) $item->warehouse_qty;
        } elseif ($filters['warehouse_id'] !== null) {
            $warehouseQty = (int) $item->warehouseItems()
                ->where('warehouse_id', $filters['warehouse_id'])
                ->value('quantity');
        }

        if ($channel === MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE) {
            $attempt = $this->shopeeAutoLink->lastMeaningfulAttempt($item->id);
            $attemptCount = $this->shopeeAutoLink->failedAttemptCount($item->id);
            $stillUnlinked = MarketplaceUnlinkedItemsService::isShopeeUnlinked($item);
            $linkUrl = route('items.shopee', $item->id);
            $resetRoute = 'shopee.auto-link.reset-item';
        } else {
            $attempt = $this->tiktokAutoLink->lastMeaningfulAttempt($item->id);
            $attemptCount = $this->tiktokAutoLink->failedAttemptCount($item->id);
            $stillUnlinked = MarketplaceUnlinkedItemsService::isTikTokUnlinked($item);
            $linkUrl = route('items.tiktok-shop', $item->id);
            $resetRoute = 'tiktok-shop.auto-link.reset-item';
        }

        return [
            'channel' => $channel,
            'item_id' => $item->id,
            'code' => $item->code,
            'name' => $item->name,
            'warehouse_qty' => $warehouseQty,
            'attempt_count' => $attemptCount,
            'max_attempts' => $channel === MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE
                ? ShopeeItemAutoLinkService::MAX_ATTEMPTS
                : TikTokShopItemAutoLinkService::MAX_ATTEMPTS,
            'last_outcome' => $attempt?->outcome,
            'last_error' => $attempt?->error_message,
            'last_attempt_at' => $attempt?->created_at?->toDateTimeString(),
            'still_unlinked' => $stillUnlinked,
            'show_url' => $item->showUrl(),
            'link_url' => $linkUrl,
            'reset_route' => $resetRoute,
            'listing_push_error' => null,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $rows
     */
    protected function attachListingPushErrors(\Illuminate\Support\Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        if (! Schema::hasTable('marketplace_listing_stock_pushes')
            || ! Schema::hasColumn('marketplace_listing_stock_pushes', 'error_message')) {
            return;
        }

        $itemIds = $rows->pluck('item_id')->unique()->values()->all();
        $channels = $rows->pluck('channel')->unique()->values()->all();

        $errors = MarketplaceListingStockPush::query()
            ->where('outcome', 'failed')
            ->whereIn('item_id', $itemIds)
            ->whereIn('channel', $channels)
            ->whereNotNull('error_message')
            ->where('error_message', '!=', '')
            ->orderByDesc('id')
            ->get()
            ->unique(fn (MarketplaceListingStockPush $push) => $push->item_id.'|'.$push->channel)
            ->keyBy(fn (MarketplaceListingStockPush $push) => $push->item_id.'|'.$push->channel);

        $rows->transform(function (array $row) use ($errors) {
            $key = $row['item_id'].'|'.$row['channel'];
            $row['listing_push_error'] = $errors->get($key)?->error_message;

            return $row;
        });
    }

    public function warehouseOptions(): array
    {
        return $this->unlinkedItems->warehouseOptions();
    }

    public function defaultWarehouseId(): ?int
    {
        return $this->unlinkedItems->defaultWarehouseId();
    }
}