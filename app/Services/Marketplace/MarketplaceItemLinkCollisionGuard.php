<?php

namespace App\Services\Marketplace;

use App\Models\Item;

/**
 * Reject linking when another Aria item already holds the same marketplace identity pair.
 */
class MarketplaceItemLinkCollisionGuard
{
    public function __construct(
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
    ) {}

    public function shopeePairOwnedByOtherItem(Item $item, int $shopeeItemId, ?int $shopeeModelId): ?string
    {
        if ($shopeeItemId <= 0) {
            return null;
        }

        $modelId = (int) ($shopeeModelId ?? 0);

        $otherItemId = $this->marketplaceLinkResolver->shopeePairOwnedByOtherItemId(
            (int) $item->id,
            $shopeeItemId,
            $modelId,
        );
        if ($otherItemId !== null) {
            $existing = Item::query()->find($otherItemId);

            return $this->shopeeCollisionMessage($shopeeItemId, $modelId, $existing);
        }
        $query = Item::query()->where('id', '!=', (int) $item->id);

        if ($modelId > 0) {
            $existing = (clone $query)
                ->where('shopee_item_id', $shopeeItemId)
                ->where('shopee_model_id', $modelId)
                ->orderBy('id')
                ->first();
            if ($existing !== null) {
                return $this->shopeeCollisionMessage($shopeeItemId, $modelId, $existing);
            }

            return null;
        }

        $existing = (clone $query)
            ->where('shopee_item_id', $shopeeItemId)
            ->where(function ($q) {
                $q->whereNull('shopee_model_id')
                    ->orWhere('shopee_model_id', '<=', 0);
            })
            ->orderBy('id')
            ->first();
        if ($existing !== null) {
            return $this->shopeeCollisionMessage($shopeeItemId, 0, $existing);
        }

        return null;
    }

    public function tiktokPairOwnedByOtherItem(Item $item, string $productId, string $skuId): ?string
    {
        $productId = trim($productId);
        $skuId = trim($skuId);
        if ($productId === '' || $skuId === '') {
            return null;
        }

        $otherItemId = $this->marketplaceLinkResolver->tiktokPairOwnedByOtherItemId(
            (int) $item->id,
            $productId,
            $skuId,
        );
        if ($otherItemId !== null) {
            $existing = Item::query()->find($otherItemId);

            return $this->tiktokCollisionMessage($productId, $skuId, $existing);
        }

        $existing = Item::query()
            ->where('id', '!=', (int) $item->id)
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->orderBy('id')
            ->first();

        if ($existing === null) {
            return null;
        }

        return $this->tiktokCollisionMessage($productId, $skuId, $existing);
    }

    private function shopeeCollisionMessage(int $shopeeItemId, int $modelId, ?Item $existing): string
    {
        if ($modelId > 0) {
            $base = 'Pasangan Shopee item '.$shopeeItemId.' / model '.$modelId;
        } else {
            $base = 'Shopee item '.$shopeeItemId.' (tanpa model_id)';
        }

        if ($existing !== null) {
            return $base.' sudah terhubung ke SKU '.$existing->code.' (item #'.$existing->id.').';
        }

        return $base.' sudah terhubung ke SKU lain.';
    }

    private function tiktokCollisionMessage(string $productId, string $skuId, ?Item $existing): string
    {
        $base = 'Pasangan TikTok product '.$productId.' / SKU '.$skuId;
        if ($existing !== null) {
            return $base.' sudah terhubung ke SKU '.$existing->code.' (item #'.$existing->id.').';
        }

        return $base.' sudah terhubung ke SKU lain.';
    }
}