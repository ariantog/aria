<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Services\Shopee\ShopeeStockApiService;
use App\Services\TikTokShop\TikTokShopItemSearchService;
use App\Support\ItemMarketplaceLinkListingLabels;
use App\Support\ItemMarketplaceLinkUi;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class ItemMarketplaceLinkListingEnricher
{
    public function __construct(
        private ShopeeStockApiService $shopeeStockApi,
        private TikTokShopItemSearchService $tikTokItemSearch,
    ) {}

    /**
     * @return array<int, array{sku: ?string, name: ?string}>
     */
    public function labelsForItem(Item $item, bool $enrichShopeeFromApi = false, bool $enrichTikTokFromApi = false): array
    {
        $links = $item->relationLoaded('marketplaceLinks')
            ? $item->marketplaceLinks
            : collect();

        if ($links->isEmpty() || ! $this->columnsReady()) {
            return [];
        }

        $labels = $this->labelsFromStored($links);

        if ($enrichShopeeFromApi) {
            $labels = $this->mergeShopeeApiLabels($links, $labels);
        }

        if ($enrichTikTokFromApi) {
            $labels = $this->mergeTikTokApiLabels($item, $links, $labels);
        }

        return $labels;
    }

    private function columnsReady(): bool
    {
        return Schema::hasTable('item_marketplace_links')
            && Schema::hasColumn('item_marketplace_links', 'marketplace_seller_sku')
            && Schema::hasColumn('item_marketplace_links', 'marketplace_product_name');
    }

    /**
     * @param  Collection<int, ItemMarketplaceLink>  $links
     * @return array<int, array{sku: ?string, name: ?string}>
     */
    private function labelsFromStored(Collection $links): array
    {
        $out = [];
        foreach ($links as $link) {
            $out[(int) $link->id] = ItemMarketplaceLinkListingLabels::forLink($link);
        }

        return $out;
    }

    /**
     * @param  Collection<int, ItemMarketplaceLink>  $links
     * @param  array<int, array{sku: ?string, name: ?string}>  $labels
     * @return array<int, array{sku: ?string, name: ?string}>
     */
    private function mergeShopeeApiLabels(Collection $links, array $labels): array
    {
        if (! $this->shopeeStockApi->isReady()) {
            return $labels;
        }

        $shopeeLinks = ItemMarketplaceLinkUi::shopeeRows($links);
        if ($shopeeLinks->isEmpty()) {
            return $labels;
        }

        $pairs = [];
        foreach ($shopeeLinks as $link) {
            $labels[(int) $link->id] = $labels[(int) $link->id] ?? ['sku' => null, 'name' => null];
            if (($labels[(int) $link->id]['sku'] ?? null) !== null && ($labels[(int) $link->id]['name'] ?? null) !== null) {
                continue;
            }
            $pairs[] = [
                'item_id' => (int) $link->shopee_item_id,
                'model_id' => (int) $link->shopee_model_id,
            ];
        }

        if ($pairs === []) {
            return $labels;
        }

        $byPair = $this->shopeeStockApi->listingLabelsForPairs($pairs);

        foreach ($shopeeLinks as $link) {
            $key = (int) $link->shopee_item_id.':'.(int) $link->shopee_model_id;
            $api = $byPair[$key] ?? null;
            if ($api === null) {
                continue;
            }
            $current = $labels[(int) $link->id] ?? ['sku' => null, 'name' => null];
            $labels[(int) $link->id] = [
                'sku' => $current['sku'] ?? $api['marketplace_sku'] ?? null,
                'name' => $current['name'] ?? $api['marketplace_name'] ?? null,
            ];
        }

        return $labels;
    }

    /**
     * @param  Collection<int, ItemMarketplaceLink>  $links
     * @param  array<int, array{sku: ?string, name: ?string}>  $labels
     * @return array<int, array{sku: ?string, name: ?string}>
     */
    private function mergeTikTokApiLabels(Item $item, Collection $links, array $labels): array
    {
        if (! $this->tikTokItemSearch->isReady()) {
            return $labels;
        }

        $tiktokLinks = ItemMarketplaceLinkUi::tiktokRows($links);
        if ($tiktokLinks->isEmpty()) {
            return $labels;
        }

        $needsApi = false;
        foreach ($tiktokLinks as $link) {
            $current = $labels[(int) $link->id] ?? ['sku' => null, 'name' => null];
            if ($current['sku'] === null || $current['name'] === null) {
                $needsApi = true;

                break;
            }
        }

        if (! $needsApi) {
            return $labels;
        }

        $searchRows = $this->tikTokItemSearch->searchForItem($item, (string) $item->code);
        $byPair = [];
        foreach ($searchRows as $row) {
            $productId = trim((string) ($row['product_id'] ?? ''));
            $skuId = trim((string) ($row['sku_id'] ?? ''));
            if ($productId === '' || $skuId === '') {
                continue;
            }
            $byPair[$productId.':'.$skuId] = [
                'marketplace_sku' => ItemMarketplaceLinkListingLabels::normalizeSku($row['seller_sku'] ?? null),
                'marketplace_name' => ItemMarketplaceLinkListingLabels::normalizeName($row['product_name'] ?? null),
            ];
        }

        foreach ($tiktokLinks as $link) {
            $key = trim((string) $link->tiktok_shop_product_id).':'.trim((string) $link->tiktok_shop_sku_id);
            $api = $byPair[$key] ?? null;
            if ($api === null) {
                continue;
            }
            $current = $labels[(int) $link->id] ?? ['sku' => null, 'name' => null];
            $labels[(int) $link->id] = [
                'sku' => $current['sku'] ?? $api['marketplace_sku'] ?? null,
                'name' => $current['name'] ?? $api['marketplace_name'] ?? null,
            ];
        }

        return $labels;
    }
}