<?php

namespace App\Support;

use App\Models\ItemMarketplaceLink;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Illuminate\Support\Collection;

/**
 * Shared filters for item marketplace link tables (item show + Shopee/TikTok tabs).
 */
class ItemMarketplaceLinkUi
{
    /**
     * @param  Collection<int, ItemMarketplaceLink>  $allLinks
     * @return Collection<int, ItemMarketplaceLink>
     */
    public static function shopeeRows(Collection $allLinks): Collection
    {
        return $allLinks
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shopee_item_id', '>', 0)
            ->where('shopee_model_id', '>', 0)
            ->sortBy('id')
            ->values();
    }

    /**
     * @param  Collection<int, ItemMarketplaceLink>  $allLinks
     * @return Collection<int, ItemMarketplaceLink>
     */
    public static function tiktokRows(Collection $allLinks): Collection
    {
        return $allLinks
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->filter(fn ($row) => filled($row->tiktok_shop_product_id) && filled($row->tiktok_shop_sku_id))
            ->sortBy('id')
            ->values();
    }
}