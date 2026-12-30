<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Services\Shopee\ShopeeStockApiService;
use App\Services\TikTokShop\TikTokShopItemSearchService;
use App\Support\ItemMarketplaceLinkListingLabels;
use App\Support\ItemMarketplaceLinkUi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Maintainer backfill for marketplace_seller_sku / marketplace_product_name on linked rows.
 * Temporary — prefer Link SKU appliers for new links.
 */
class ItemMarketplaceLinkLabelBackfillService
{
    public function __construct(
        private ShopeeStockApiService $shopeeStockApi,
        private TikTokShopItemSearchService $tikTokItemSearch,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('item_marketplace_links')
            && Schema::hasColumn('item_marketplace_links', 'marketplace_seller_sku')
            && Schema::hasColumn('item_marketplace_links', 'marketplace_product_name');
    }

    public function linkNeedsBackfill(ItemMarketplaceLink $link): bool
    {
        $labels = ItemMarketplaceLinkListingLabels::forLink($link);

        return $labels['sku'] === null || $labels['name'] === null;
    }

    /**
     * Linked rows missing seller SKU and/or product title (skip when both stored).
     */
    public function eligibleQuery(?int $itemId = null, ?int $startFromId = null): Builder
    {
        $query = ItemMarketplaceLink::query()
            ->where('item_id', '>', 0)
            ->where(function (Builder $q): void {
                $q->whereNull('marketplace_seller_sku')
                    ->orWhere('marketplace_seller_sku', '')
                    ->orWhereNull('marketplace_product_name')
                    ->orWhere('marketplace_product_name', '');
            })
            ->orderBy('id');

        if ($itemId !== null && $itemId > 0) {
            $query->where('item_id', $itemId);
        }

        if ($startFromId !== null && $startFromId > 0) {
            $query->where('id', '>=', $startFromId);
        }

        return $query;
    }

    /**
     * @param  Collection<int, ItemMarketplaceLink>  $links
     * @return array{updated: int, api_miss: int, skipped_channel: int}
     */
    public function backfillLinks(Collection $links, bool $dryRun = false): array
    {
        $stats = ['updated' => 0, 'api_miss' => 0, 'skipped_channel' => 0];

        if ($links->isEmpty()) {
            return $stats;
        }

        $shopee = ItemMarketplaceLinkUi::shopeeRows($links);
        $tiktok = ItemMarketplaceLinkUi::tiktokRows($links);

        $handledIds = $shopee->pluck('id')->merge($tiktok->pluck('id'))->map(fn ($id) => (int) $id)->all();
        $handledSet = array_fill_keys($handledIds, true);

        foreach ($links as $link) {
            if (! isset($handledSet[(int) $link->id])) {
                $stats['skipped_channel']++;
            }
        }

        $shopeeStats = $this->backfillShopeeLinks($shopee, $dryRun);
        $tiktokStats = $this->backfillTikTokLinks($tiktok, $dryRun);

        return [
            'updated' => $shopeeStats['updated'] + $tiktokStats['updated'],
            'api_miss' => $shopeeStats['api_miss'] + $tiktokStats['api_miss'],
            'skipped_channel' => $stats['skipped_channel'],
        ];
    }

    /**
     * @param  Collection<int, ItemMarketplaceLink>  $shopeeLinks
     * @return array{updated: int, api_miss: int}
     */
    private function backfillShopeeLinks(Collection $shopeeLinks, bool $dryRun): array
    {
        $stats = ['updated' => 0, 'api_miss' => 0];

        if ($shopeeLinks->isEmpty()) {
            return $stats;
        }

        if (! $this->shopeeStockApi->isReady()) {
            $stats['api_miss'] += $shopeeLinks->count();

            return $stats;
        }

        $pairs = [];
        foreach ($shopeeLinks as $link) {
            if (! $this->linkNeedsBackfill($link)) {
                continue;
            }
            $pairs[] = [
                'item_id' => (int) $link->shopee_item_id,
                'model_id' => (int) $link->shopee_model_id,
            ];
        }

        $byPair = $pairs === [] ? [] : $this->shopeeStockApi->listingLabelsForPairs($pairs);

        foreach ($shopeeLinks as $link) {
            if (! $this->linkNeedsBackfill($link)) {
                continue;
            }

            $key = (int) $link->shopee_item_id.':'.(int) $link->shopee_model_id;
            $api = $byPair[$key] ?? null;
            $apiSku = is_array($api) ? ($api['marketplace_sku'] ?? null) : null;
            $apiName = is_array($api) ? ($api['marketplace_name'] ?? null) : null;

            $result = $this->mergeAndPersist($link, $apiSku, $apiName, $dryRun);
            if ($result === 'updated') {
                $stats['updated']++;
            } elseif ($result === 'miss') {
                $stats['api_miss']++;
            }
        }

        return $stats;
    }

    /**
     * @param  Collection<int, ItemMarketplaceLink>  $tiktokLinks
     * @return array{updated: int, api_miss: int}
     */
    private function backfillTikTokLinks(Collection $tiktokLinks, bool $dryRun): array
    {
        $stats = ['updated' => 0, 'api_miss' => 0];

        if ($tiktokLinks->isEmpty()) {
            return $stats;
        }

        if (! $this->tikTokItemSearch->isReady()) {
            $stats['api_miss'] += $tiktokLinks->count();

            return $stats;
        }

        $byItem = $tiktokLinks->groupBy(fn (ItemMarketplaceLink $row) => (int) $row->item_id);

        foreach ($byItem as $itemId => $rows) {
            /** @var Collection<int, ItemMarketplaceLink> $rows */
            $item = Item::query()->find((int) $itemId);
            if ($item === null) {
                $stats['api_miss'] += $rows->count();

                continue;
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
                    'sku' => ItemMarketplaceLinkListingLabels::normalizeSku($row['seller_sku'] ?? null),
                    'name' => ItemMarketplaceLinkListingLabels::normalizeName($row['product_name'] ?? null),
                ];
            }

            foreach ($rows as $link) {
                if (! $this->linkNeedsBackfill($link)) {
                    continue;
                }

                $key = trim((string) $link->tiktok_shop_product_id).':'.trim((string) $link->tiktok_shop_sku_id);
                $api = $byPair[$key] ?? null;
                $apiSku = is_array($api) ? ($api['sku'] ?? null) : null;
                $apiName = is_array($api) ? ($api['name'] ?? null) : null;

                $result = $this->mergeAndPersist($link, $apiSku, $apiName, $dryRun);
                if ($result === 'updated') {
                    $stats['updated']++;
                } elseif ($result === 'miss') {
                    $stats['api_miss']++;
                }
            }
        }

        return $stats;
    }

    /**
     * @return 'updated'|'unchanged'|'miss'
     */
    private function mergeAndPersist(
        ItemMarketplaceLink $link,
        ?string $apiSku,
        ?string $apiName,
        bool $dryRun,
    ): string {
        $current = ItemMarketplaceLinkListingLabels::forLink($link);

        $nextSku = $current['sku'] ?? ItemMarketplaceLinkListingLabels::normalizeSku($apiSku);
        $nextName = $current['name'] ?? ItemMarketplaceLinkListingLabels::normalizeName($apiName);

        $stillMissing = ($nextSku === null && $current['sku'] === null)
            || ($nextName === null && $current['name'] === null);

        if ($nextSku === $current['sku'] && $nextName === $current['name']) {
            return $stillMissing ? 'miss' : 'unchanged';
        }

        if ($dryRun) {
            return 'updated';
        }

        if ($nextSku !== $current['sku'] && $nextSku !== null) {
            $link->marketplace_seller_sku = mb_substr($nextSku, 0, 128);
        }
        if ($nextName !== $current['name'] && $nextName !== null) {
            $link->marketplace_product_name = $nextName;
        }

        $link->save();

        return 'updated';
    }
}