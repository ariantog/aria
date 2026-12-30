<?php

namespace App\Services\TikTokShop;

use App\Models\Item;
use App\Services\Marketplace\ItemMarketplaceLinkResolver;
use App\Services\Marketplace\MarketplaceItemLinkCollisionGuard;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;

/**
 * Persist TikTok Shop / Tokopedia (Partner) product + SKU IDs on an Aria item — link only.
 */
class TikTokShopItemLinkApplier
{
    public function __construct(
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private MarketplaceItemLinkCollisionGuard $linkCollisionGuard,
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
    ) {}

    /**
     * @param  list<array<string, mixed>>|null  $prefetchedSkuRows  Rows with product_id, sku_id, seller_sku
     * @return array{ok: bool, unchanged?: bool, message?: string, tiktok_shop_sku_id?: ?string}
     */
    public function apply(
        Item $item,
        string $productId,
        ?string $skuId = null,
        ?array $prefetchedSkuRows = null,
    ): array {
        $productId = trim($productId);
        if ($productId === '') {
            return ['ok' => false, 'message' => 'TikTok product ID tidak valid.'];
        }

        $skuId = trim((string) ($skuId ?? ''));
        $skus = $prefetchedSkuRows ?? [];

        if ($skuId === '' && $skus !== []) {
            $picked = $this->pickSkuBySellerCode($skus, (string) $item->code, (string) ($item->legacy_code ?? ''));
            if ($picked === null && count($skus) > 1) {
                return [
                    'ok' => false,
                    'message' => 'SKU tidak jelas — pilih baris SKU yang cocok atau isi tiktok_shop_sku_id (seller_sku harus = '.$item->code.').',
                ];
            }
            $skuId = (string) ($picked['sku_id'] ?? ($skus[0]['sku_id'] ?? ''));
        }

        if ($skuId === '') {
            return ['ok' => false, 'message' => 'TikTok SKU ID wajib ketika produk punya beberapa variasi.'];
        }

        if ($skus !== []) {
            $valid = $this->findSkuRow($skus, $productId, $skuId);
            if ($valid === null) {
                return ['ok' => false, 'message' => 'tiktok_shop_sku_id tidak valid untuk product ID ini.'];
            }
        }

        $existingProduct = trim((string) ($item->tiktok_shop_product_id ?? ''));
        $existingSku = trim((string) ($item->tiktok_shop_sku_id ?? ''));

        if ($existingProduct === $productId && $existingSku === $skuId) {
            $this->refreshPostSellFlags($item);

            return ['ok' => true, 'unchanged' => true, 'tiktok_shop_sku_id' => $skuId];
        }

        $collision = $this->linkCollisionGuard->tiktokPairOwnedByOtherItem($item, $productId, $skuId);
        if ($collision !== null) {
            return ['ok' => false, 'message' => $collision];
        }

        $listingSku = null;
        $listingName = null;
        if ($skus !== []) {
            $matched = $this->findSkuRow($skus, $productId, $skuId);
            if ($matched !== null) {
                $listingSku = (string) ($matched['seller_sku'] ?? '');
                $listingName = (string) ($matched['product_name'] ?? '');
            }
        }

        $this->persistLinkOnly($item, $productId, $skuId, $listingSku, $listingName);
        $this->refreshPostSellFlags($item);

        return ['ok' => true, 'tiktok_shop_sku_id' => $skuId];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function pickSkuBySellerCode(array $rows, string $code, string $legacyCode): ?array
    {
        $needles = array_values(array_filter(array_unique([
            strtoupper(trim($code)),
            strtoupper(trim($legacyCode)),
        ])));

        if ($needles === []) {
            return null;
        }

        $matches = [];
        foreach ($rows as $row) {
            $sellerSku = strtoupper(trim((string) ($row['seller_sku'] ?? '')));
            if ($sellerSku !== '' && in_array($sellerSku, $needles, true)) {
                $matches[] = $row;
            }
        }

        if (count($matches) === 1) {
            return $matches[0];
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function findSkuRow(array $rows, string $productId, string $skuId): ?array
    {
        foreach ($rows as $row) {
            $rowProduct = (string) ($row['product_id'] ?? '');
            $rowSku = (string) ($row['sku_id'] ?? '');
            if ($rowProduct === $productId && $rowSku === $skuId) {
                return $row;
            }
        }

        return null;
    }

    private function refreshPostSellFlags(Item $item): void
    {
        $this->postSellFlagsRefresher->refreshOrdersAffectedByItemLinkChange($item, [
            'tiktok_shop_product_id',
            'tiktok_shop_sku_id',
        ]);
    }

    private function persistLinkOnly(
        Item $item,
        string $productId,
        string $skuId,
        ?string $marketplaceSellerSku = null,
        ?string $marketplaceProductName = null,
    ): void {
        $item->tiktok_shop_product_id = $productId;
        $item->tiktok_shop_sku_id = $skuId;
        $item->save();

        $this->marketplaceLinkResolver->upsertTikTokLink(
            $item,
            $productId,
            $skuId,
            null,
            null,
            $marketplaceSellerSku,
            $marketplaceProductName,
        );
    }
}