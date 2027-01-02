<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Support\ItemMarketplaceLinkListingLabels;
use App\Support\PageLookupMemo;
use Illuminate\Support\Facades\Schema;

/**
 * Resolve Aria SKU from marketplace line identity — link table first, legacy columns fallback.
 */
class ItemMarketplaceLinkResolver
{
    public function tableReady(): bool
    {
        return Schema::hasTable('item_marketplace_links');
    }

    /**
     * @param  array<string, mixed>  $ids  shopee_item_id, shopee_model_id and/or tiktok_shop_product_id, tiktok_shop_sku_id
     */
    public function resolveItemForLine(string $channel, array $ids, ?string $shopRef = null): ?Item
    {
        $channel = strtolower(trim($channel));

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $memoKey = 'listing_item:shopee:'.(int) ($ids['shopee_item_id'] ?? 0).':'.(int) ($ids['shopee_model_id'] ?? 0)
                .':'.trim((string) $shopRef);

            return PageLookupMemo::remember($memoKey, fn (): ?Item => $this->resolveShopee($ids, $shopRef));
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $memoKey = 'listing_item:tiktok:'.trim((string) ($ids['tiktok_shop_product_id'] ?? ''))
                .':'.trim((string) ($ids['tiktok_shop_sku_id'] ?? '')).':'.trim((string) $shopRef);

            return PageLookupMemo::remember($memoKey, fn (): ?Item => $this->resolveTikTok($ids, $shopRef));
        }

        return null;
    }

    /**
     * @return list<array{shopee_item_id: int, shopee_model_id: int}>
     */
    public function shopeePairsForItem(Item $item): array
    {
        $pairs = [];
        if ($this->tableReady()) {
            $rows = ItemMarketplaceLink::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('item_id', (int) $item->id)
                ->where('shopee_item_id', '>', 0)
                ->where('shopee_model_id', '>', 0)
                ->orderBy('id')
                ->get(['shopee_item_id', 'shopee_model_id']);
            foreach ($rows as $row) {
                $key = (int) $row->shopee_item_id.'-'.(int) $row->shopee_model_id;
                $pairs[$key] = [
                    'shopee_item_id' => (int) $row->shopee_item_id,
                    'shopee_model_id' => (int) $row->shopee_model_id,
                ];
            }
        }

        $legacyItemId = (int) ($item->shopee_item_id ?? 0);
        $legacyModelId = (int) ($item->shopee_model_id ?? 0);
        if ($legacyItemId > 0) {
            $key = $legacyItemId.'-'.max(0, $legacyModelId);
            $pairs[$key] = [
                'shopee_item_id' => $legacyItemId,
                'shopee_model_id' => $legacyModelId,
            ];
        }

        return array_values($pairs);
    }

    public function itemHasShopeeCatalogLink(Item $item): bool
    {
        if ((int) ($item->shopee_item_id ?? 0) > 0) {
            return true;
        }

        foreach ($this->shopeePairsForItem($item) as $pair) {
            if ((int) $pair['shopee_item_id'] > 0 && (int) $pair['shopee_model_id'] > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{tiktok_shop_product_id: string, tiktok_shop_sku_id: string}>
     */
    public function tiktokPairsForItem(Item $item): array
    {
        $pairs = [];
        if ($this->tableReady()) {
            $rows = ItemMarketplaceLink::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('item_id', (int) $item->id)
                ->where('tiktok_shop_product_id', '!=', '')
                ->where('tiktok_shop_sku_id', '!=', '')
                ->orderBy('id')
                ->get(['tiktok_shop_product_id', 'tiktok_shop_sku_id']);
            foreach ($rows as $row) {
                $productId = trim((string) $row->tiktok_shop_product_id);
                $skuId = trim((string) $row->tiktok_shop_sku_id);
                if ($productId === '' || $skuId === '') {
                    continue;
                }
                $key = $productId.'|'.$skuId;
                $pairs[$key] = [
                    'tiktok_shop_product_id' => $productId,
                    'tiktok_shop_sku_id' => $skuId,
                ];
            }
        }

        $legacyProduct = trim((string) ($item->tiktok_shop_product_id ?? ''));
        $legacySku = trim((string) ($item->tiktok_shop_sku_id ?? ''));
        if ($legacyProduct !== '' && $legacySku !== '') {
            $key = $legacyProduct.'|'.$legacySku;
            $pairs[$key] = [
                'tiktok_shop_product_id' => $legacyProduct,
                'tiktok_shop_sku_id' => $legacySku,
            ];
        }

        return array_values($pairs);
    }

    public function itemHasTikTokCatalogLink(Item $item): bool
    {
        foreach ($this->tiktokPairsForItem($item) as $pair) {
            if (filled($pair['tiktok_shop_product_id'] ?? null) && filled($pair['tiktok_shop_sku_id'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    public function upsertShopeeLink(
        Item $item,
        int $shopeeItemId,
        int $shopeeModelId,
        ?string $shopRef = null,
        ?string $label = null,
        ?string $marketplaceSellerSku = null,
        ?string $marketplaceProductName = null,
    ): void {
        if (! $this->tableReady() || $shopeeItemId <= 0 || $shopeeModelId <= 0) {
            return;
        }

        $shopRef = $this->normalizeShopRef($shopRef);

        $values = [
            'item_id' => (int) $item->id,
            'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
        ];
        if ($label !== null) {
            $trimmed = trim($label);
            $values['label'] = $trimmed === '' ? null : mb_substr($trimmed, 0, 128);
        }
        $this->applyListingLabelsToValues($values, $marketplaceSellerSku, $marketplaceProductName);

        $existing = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('item_id', (int) $item->id)
            ->where('shopee_item_id', $shopeeItemId)
            ->where('shopee_model_id', $shopeeModelId)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            if ($this->normalizeShopRef($existing->shop_ref) === '' && $shopRef !== '') {
                $values['shop_ref'] = $shopRef;
            }
            $existing->update($values);

            return;
        }

        $values['shop_ref'] = $shopRef;
        $values['channel'] = MarketplaceWebhookRecorder::CHANNEL_SHOPEE;
        $values['shopee_item_id'] = $shopeeItemId;
        $values['shopee_model_id'] = $shopeeModelId;
        $values['tiktok_shop_product_id'] = '';
        $values['tiktok_shop_sku_id'] = '';

        ItemMarketplaceLink::query()->create($values);
    }

    public function upsertTikTokLink(
        Item $item,
        string $productId,
        string $skuId,
        ?string $shopRef = null,
        ?string $label = null,
        ?string $marketplaceSellerSku = null,
        ?string $marketplaceProductName = null,
    ): void {
        $productId = trim($productId);
        $skuId = trim($skuId);
        if (! $this->tableReady() || $productId === '' || $skuId === '') {
            return;
        }

        $shopRef = $this->normalizeShopRef($shopRef);

        $values = [
            'item_id' => (int) $item->id,
            'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
        ];
        if ($label !== null) {
            $trimmed = trim($label);
            $values['label'] = $trimmed === '' ? null : mb_substr($trimmed, 0, 128);
        }
        $this->applyListingLabelsToValues($values, $marketplaceSellerSku, $marketplaceProductName);

        $existing = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('item_id', (int) $item->id)
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            if ($this->normalizeShopRef($existing->shop_ref) === '' && $shopRef !== '') {
                $values['shop_ref'] = $shopRef;
            }
            $existing->update($values);

            return;
        }

        $values['shop_ref'] = $shopRef;
        $values['channel'] = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
        $values['shopee_item_id'] = 0;
        $values['shopee_model_id'] = 0;
        $values['tiktok_shop_product_id'] = $productId;
        $values['tiktok_shop_sku_id'] = $skuId;

        ItemMarketplaceLink::query()->create($values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function applyListingLabelsToValues(array &$values, ?string $marketplaceSellerSku, ?string $marketplaceProductName): void
    {
        if (! Schema::hasTable('item_marketplace_links')
            || ! Schema::hasColumn('item_marketplace_links', 'marketplace_seller_sku')) {
            return;
        }

        $sku = ItemMarketplaceLinkListingLabels::normalizeSku($marketplaceSellerSku);
        $name = ItemMarketplaceLinkListingLabels::normalizeName($marketplaceProductName);

        if ($sku !== null) {
            $values['marketplace_seller_sku'] = mb_substr($sku, 0, 128);
        }
        if ($name !== null) {
            $values['marketplace_product_name'] = $name;
        }
    }

    public function shopeePairOwnedByOtherItemId(int $excludeItemId, int $shopeeItemId, int $shopeeModelId, ?string $shopRef = null): ?int
    {
        if (! $this->tableReady() || $shopeeItemId <= 0) {
            return null;
        }

        $modelId = (int) $shopeeModelId;
        $shopRef = $this->normalizeShopRef($shopRef);

        $query = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shop_ref', $shopRef)
            ->where('shopee_item_id', $shopeeItemId)
            ->where('item_id', '!=', $excludeItemId);

        if ($modelId > 0) {
            $row = (clone $query)->where('shopee_model_id', $modelId)->orderBy('id')->first();
        } else {
            $row = (clone $query)
                ->where(function ($q) {
                    $q->where('shopee_model_id', '<=', 0);
                })
                ->orderBy('id')
                ->first();
        }

        return $row !== null ? (int) $row->item_id : null;
    }

    public function tiktokPairOwnedByOtherItemId(int $excludeItemId, string $productId, string $skuId, ?string $shopRef = null): ?int
    {
        $productId = trim($productId);
        $skuId = trim($skuId);
        if (! $this->tableReady() || $productId === '' || $skuId === '') {
            return null;
        }

        $shopRef = $this->normalizeShopRef($shopRef);

        $row = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('shop_ref', $shopRef)
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->where('item_id', '!=', $excludeItemId)
            ->orderBy('id')
            ->first();

        return $row !== null ? (int) $row->item_id : null;
    }

    /**
     * @param  array<string, mixed>  $ids
     */
    private function resolveShopee(array $ids, ?string $shopRef): ?Item
    {
        $shopeeItemId = isset($ids['shopee_item_id']) ? (int) $ids['shopee_item_id'] : 0;
        $shopeeModelId = isset($ids['shopee_model_id']) ? (int) $ids['shopee_model_id'] : 0;
        if ($shopeeItemId <= 0) {
            return null;
        }

        if ($shopeeModelId > 0) {
            $item = $this->resolveShopeeFromLinkTable($shopeeItemId, $shopeeModelId, $shopRef);
            if ($item !== null) {
                return $item;
            }

            return Item::query()
                ->where('shopee_item_id', $shopeeItemId)
                ->where('shopee_model_id', $shopeeModelId)
                ->orderBy('id')
                ->first();
        }

        $item = $this->resolveShopeeItemIdOnlyFromLinkTable($shopeeItemId, $shopRef);
        if ($item !== null) {
            return $item;
        }

        $item = $this->resolveShopeeFromLinkTableWhenModelIdMissing($shopeeItemId, $shopRef);
        if ($item !== null) {
            return $item;
        }

        $legacyItemIdOnly = Item::query()
            ->where('shopee_item_id', $shopeeItemId)
            ->where(function ($q) {
                $q->whereNull('shopee_model_id')->orWhere('shopee_model_id', '<=', 0);
            })
            ->orderBy('id')
            ->first();
        if ($legacyItemIdOnly !== null) {
            return $legacyItemIdOnly;
        }

        return $this->resolveShopeeLegacyWhenModelIdMissing($shopeeItemId);
    }

    /**
     * @param  array<string, mixed>  $ids
     */
    private function resolveTikTok(array $ids, ?string $shopRef): ?Item
    {
        $productId = trim((string) ($ids['tiktok_shop_product_id'] ?? ''));
        $skuId = trim((string) ($ids['tiktok_shop_sku_id'] ?? ''));
        if ($productId === '' || $skuId === '') {
            return null;
        }

        $item = $this->resolveTikTokFromLinkTable($productId, $skuId, $shopRef);
        if ($item !== null) {
            return $item;
        }

        return Item::query()
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->orderBy('id')
            ->first();
    }

    private function resolveShopeeFromLinkTable(int $shopeeItemId, int $shopeeModelId, ?string $shopRef): ?Item
    {
        if (! $this->tableReady()) {
            return null;
        }

        $row = $this->shopeeLinkRowForPair($shopeeItemId, $shopeeModelId, $shopRef);

        if ($row === null) {
            return null;
        }

        return Item::query()->find((int) $row->item_id);
    }

    /**
     * Prefer the link row for this order shop; when seller SKU disagrees with the first hit, pick the row whose item code matches.
     */
    public function resolveShopeeItemForSellerSku(
        int $shopeeItemId,
        int $shopeeModelId,
        string $sellerSku,
        ?string $shopRef = null,
    ): ?Item {
        if ($shopeeItemId <= 0) {
            return null;
        }

        if ($shopeeModelId <= 0) {
            $sellerSku = strtoupper(trim($sellerSku));
            if ($sellerSku === '') {
                return null;
            }

            foreach ($this->shopeeLinkRowsForItemIdOnly($shopeeItemId, $shopRef) as $row) {
                $item = Item::query()->find((int) $row->item_id);
                if ($item !== null && $this->sellerSkuMatchesItemCode($sellerSku, $item)) {
                    return $item;
                }
            }

            foreach ($this->shopeeLinkRowsForShopeeItemId($shopeeItemId, $shopRef) as $row) {
                $item = Item::query()->find((int) $row->item_id);
                if ($item !== null && $this->sellerSkuMatchesItemCode($sellerSku, $item)) {
                    return $item;
                }
            }

            foreach (
                Item::query()
                    ->where('shopee_item_id', $shopeeItemId)
                    ->orderBy('id')
                    ->get() as $item
            ) {
                if ($this->sellerSkuMatchesItemCode($sellerSku, $item)) {
                    return $item;
                }
            }

            return null;
        }

        $sellerSku = strtoupper(trim($sellerSku));
        if ($sellerSku === '') {
            return null;
        }

        if ($this->tableReady()) {
            foreach ($this->shopeeLinkRowsForPair($shopeeItemId, $shopeeModelId, $shopRef) as $row) {
                $item = Item::query()->find((int) $row->item_id);
                if ($item !== null && $this->sellerSkuMatchesItemCode($sellerSku, $item)) {
                    return $item;
                }
            }
        }

        foreach (
            Item::query()
                ->where('shopee_item_id', $shopeeItemId)
                ->where('shopee_model_id', $shopeeModelId)
                ->orderBy('id')
                ->get() as $item
        ) {
            if ($this->sellerSkuMatchesItemCode($sellerSku, $item)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @return list<ItemMarketplaceLink>
     */
    private function shopeeLinkRowsForPair(int $shopeeItemId, int $shopeeModelId, ?string $shopRef): array
    {
        if (! $this->tableReady()) {
            return [];
        }

        $shopRef = $this->normalizeShopRef($shopRef);
        $base = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shopee_item_id', $shopeeItemId)
            ->where('shopee_model_id', $shopeeModelId);

        if ($shopRef === '') {
            return $base->where('shop_ref', '')->orderBy('id')->get()->all();
        }

        $shopRows = (clone $base)->where('shop_ref', $shopRef)->orderBy('id')->get();
        if ($shopRows->isNotEmpty()) {
            return $shopRows->all();
        }

        return (clone $base)->where('shop_ref', '')->orderBy('id')->get()->all();
    }

    private function shopeeLinkRowForPair(int $shopeeItemId, int $shopeeModelId, ?string $shopRef): ?ItemMarketplaceLink
    {
        $rows = $this->shopeeLinkRowsForPair($shopeeItemId, $shopeeModelId, $shopRef);

        return $rows[0] ?? null;
    }

    private function resolveShopeeItemIdOnlyFromLinkTable(int $shopeeItemId, ?string $shopRef): ?Item
    {
        if (! $this->tableReady()) {
            return null;
        }

        $rows = $this->shopeeLinkRowsForItemIdOnly($shopeeItemId, $shopRef);
        $row = $rows[0] ?? null;
        if ($row === null) {
            return null;
        }

        return Item::query()->find((int) $row->item_id);
    }

    /**
     * Shopee API may send model_id 0 while catalog links store real model_ids on the same item_id.
     */
    private function resolveShopeeFromLinkTableWhenModelIdMissing(int $shopeeItemId, ?string $shopRef): ?Item
    {
        if (! $this->tableReady()) {
            return null;
        }

        $rows = $this->shopeeLinkRowsForShopeeItemId($shopeeItemId, $shopRef);
        if ($rows === []) {
            return null;
        }

        $itemIds = [];
        foreach ($rows as $row) {
            $itemIds[(int) $row->item_id] = true;
        }

        if (count($itemIds) !== 1) {
            return null;
        }

        $itemId = (int) array_key_first($itemIds);

        return Item::query()->find($itemId);
    }

    private function resolveShopeeLegacyWhenModelIdMissing(int $shopeeItemId): ?Item
    {
        $items = Item::query()
            ->where('shopee_item_id', $shopeeItemId)
            ->orderBy('id')
            ->get();

        if ($items->count() !== 1) {
            return null;
        }

        return $items->first();
    }

    /**
     * @return list<ItemMarketplaceLink>
     */
    private function shopeeLinkRowsForItemIdOnly(int $shopeeItemId, ?string $shopRef): array
    {
        if (! $this->tableReady()) {
            return [];
        }

        $shopRef = $this->normalizeShopRef($shopRef);
        $base = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shopee_item_id', $shopeeItemId)
            ->where(function ($q) {
                $q->where('shopee_model_id', '<=', 0);
            });

        if ($shopRef === '') {
            return $base->where('shop_ref', '')->orderBy('id')->get()->all();
        }

        $shopRows = (clone $base)->where('shop_ref', $shopRef)->orderBy('id')->get();
        if ($shopRows->isNotEmpty()) {
            return $shopRows->all();
        }

        return (clone $base)->where('shop_ref', '')->orderBy('id')->get()->all();
    }

    /**
     * All Shopee link rows for a catalog item_id (any model_id), shop-scoped when possible.
     *
     * @return list<ItemMarketplaceLink>
     */
    private function shopeeLinkRowsForShopeeItemId(int $shopeeItemId, ?string $shopRef): array
    {
        if (! $this->tableReady()) {
            return [];
        }

        $shopRef = $this->normalizeShopRef($shopRef);
        $base = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shopee_item_id', $shopeeItemId)
            ->where('shopee_model_id', '>', 0)
            ->orderByRaw('CASE WHEN label IS NULL OR label = ? OR LOWER(label) = ? THEN 0 ELSE 1 END', ['', 'utama'])
            ->orderBy('id');

        if ($shopRef === '') {
            return $base->where('shop_ref', '')->get()->all();
        }

        $shopRows = (clone $base)->where('shop_ref', $shopRef)->get();
        if ($shopRows->isNotEmpty()) {
            return $shopRows->all();
        }

        return (clone $base)->where('shop_ref', '')->get()->all();
    }

    private function sellerSkuMatchesItemCode(string $sellerSku, Item $item): bool
    {
        $code = strtoupper(trim((string) $item->code));
        $legacy = strtoupper(trim((string) ($item->legacy_code ?? '')));

        return $sellerSku === $code || ($legacy !== '' && $sellerSku === $legacy);
    }

    /**
     * Prefer the link row for this order shop; when seller SKU disagrees with the first hit, pick the row whose item code matches.
     */
    public function resolveTikTokItemForSellerSku(
        string $productId,
        string $skuId,
        string $sellerSku,
        ?string $shopRef = null,
    ): ?Item {
        $productId = trim($productId);
        $skuId = trim($skuId);
        if ($productId === '' || $skuId === '') {
            return null;
        }

        $sellerSku = strtoupper(trim($sellerSku));
        if ($sellerSku === '') {
            return null;
        }

        if ($this->tableReady()) {
            foreach ($this->tiktokLinkRowsForPair($productId, $skuId, $shopRef) as $row) {
                $item = Item::query()->find((int) $row->item_id);
                if ($item !== null && $this->sellerSkuMatchesItemCode($sellerSku, $item)) {
                    return $item;
                }
            }
        }

        foreach (
            Item::query()
                ->where('tiktok_shop_product_id', $productId)
                ->where('tiktok_shop_sku_id', $skuId)
                ->orderBy('id')
                ->get() as $item
        ) {
            if ($this->sellerSkuMatchesItemCode($sellerSku, $item)) {
                return $item;
            }
        }

        return null;
    }

    private function resolveTikTokFromLinkTable(string $productId, string $skuId, ?string $shopRef): ?Item
    {
        if (! $this->tableReady()) {
            return null;
        }

        $row = $this->tiktokLinkRowForPair($productId, $skuId, $shopRef);

        if ($row === null) {
            return null;
        }

        return Item::query()->find((int) $row->item_id);
    }

    /**
     * @return list<ItemMarketplaceLink>
     */
    private function tiktokLinkRowsForPair(string $productId, string $skuId, ?string $shopRef): array
    {
        if (! $this->tableReady()) {
            return [];
        }

        $productId = trim($productId);
        $skuId = trim($skuId);
        if ($productId === '' || $skuId === '') {
            return [];
        }

        $shopRef = $this->normalizeShopRef($shopRef);
        $base = ItemMarketplaceLink::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId);

        if ($shopRef === '') {
            return $base->orderBy('id')->get()->all();
        }

        $shopRows = (clone $base)->where('shop_ref', $shopRef)->orderBy('id')->get();
        if ($shopRows->isNotEmpty()) {
            return $shopRows->all();
        }

        $emptyRows = (clone $base)->where('shop_ref', '')->orderBy('id')->get();
        if ($emptyRows->isNotEmpty()) {
            return $emptyRows->all();
        }

        return $base->orderBy('id')->get()->all();
    }

    private function tiktokLinkRowForPair(string $productId, string $skuId, ?string $shopRef): ?ItemMarketplaceLink
    {
        $rows = $this->tiktokLinkRowsForPair($productId, $skuId, $shopRef);

        return $rows[0] ?? null;
    }

    private function normalizeShopRef(?string $shopRef): string
    {
        return trim((string) ($shopRef ?? ''));
    }
}
