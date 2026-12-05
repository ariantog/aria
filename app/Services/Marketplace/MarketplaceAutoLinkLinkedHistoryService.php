<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ShopeeItemLinkAttempt;
use App\Models\TikTokShopItemLinkAttempt;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MarketplaceAutoLinkLinkedHistoryService
{
    public const PER_PAGE = 100;

    public function normalizeChannel(?string $channel): string
    {
        $channel = strtolower(trim((string) ($channel ?? MarketplaceUnlinkedItemsService::CHANNEL_BOTH)));
        if (! in_array($channel, [
            MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE,
            MarketplaceUnlinkedItemsService::CHANNEL_TIKTOK,
            MarketplaceUnlinkedItemsService::CHANNEL_BOTH,
        ], true)) {
            return MarketplaceUnlinkedItemsService::CHANNEL_BOTH;
        }

        return $channel;
    }

    public function paginate(?string $channel = null, ?int $perPage = null): LengthAwarePaginator
    {
        $channel = $this->normalizeChannel($channel);
        $perPage = $perPage ?? self::PER_PAGE;

        $queries = [];

        if (in_array($channel, [MarketplaceUnlinkedItemsService::CHANNEL_BOTH, MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE], true)
            && Schema::hasTable('shopee_item_link_attempts')) {
            $queries[] = DB::table('shopee_item_link_attempts')
                ->select([
                    DB::raw("'shopee' as channel"),
                    'id as source_id',
                    'item_id',
                    'created_at',
                    'search_q',
                    'matched_shopee_item_id as link_primary',
                    'matched_shopee_model_id as link_secondary',
                ])
                ->where('outcome', ShopeeItemLinkAttempt::OUTCOME_LINKED);
        }

        if (in_array($channel, [MarketplaceUnlinkedItemsService::CHANNEL_BOTH, MarketplaceUnlinkedItemsService::CHANNEL_TIKTOK], true)
            && Schema::hasTable('tiktok_shop_item_link_attempts')) {
            $queries[] = DB::table('tiktok_shop_item_link_attempts')
                ->select([
                    DB::raw("'tiktok' as channel"),
                    'id as source_id',
                    'item_id',
                    'created_at',
                    'search_q',
                    'matched_tiktok_product_id as link_primary',
                    'matched_tiktok_sku_id as link_secondary',
                ])
                ->where('outcome', TikTokShopItemLinkAttempt::OUTCOME_LINKED);
        }

        if ($queries === []) {
            return new Paginator([], 0, $perPage);
        }

        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union = $union->unionAll($query);
        }

        $paginator = DB::query()
            ->fromSub($union, 'marketplace_linked_history')
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'linked_page');

        $itemIds = $paginator->getCollection()->pluck('item_id')->unique()->filter()->map(fn ($id) => (int) $id);

        $items = $itemIds->isEmpty()
            ? collect()
            : Item::query()->whereIn('id', $itemIds)->get(['id', 'code', 'name', 'type'])->keyBy('id');

        $paginator->getCollection()->transform(function ($row) use ($items) {
            $row->item = $items->get((int) $row->item_id);

            return $row;
        });

        return $paginator;
    }
}