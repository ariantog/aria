<?php

namespace App\Services\Marketplace;

use App\Models\Item;

/**
 * Reject linking when another Aria item already holds the same marketplace identity pair.
 */
class MarketplaceItemLinkCollisionGuard
{
    public function shopeePairOwnedByOtherItem(Item $item, int $shopeeItemId, ?int $shopeeModelId): ?string
    {
        if ($shopeeItemId <= 0) {
            return null;
        }

        $modelId = (int) ($shopeeModelId ?? 0);
        $query = Item::query()->where('id', '!=', (int) $item->id);

        if ($modelId > 0) {
            $existing = (clone $query)
                ->where('shopee_item_id', $shopeeItemId)
                ->where('shopee_model_id', $modelId)
                ->orderBy('id')
                ->first();
            if ($existing !== null) {
                return 'Pasangan Shopee item '.$shopeeItemId.' / model '.$modelId
                    .' sudah terhubung ke SKU '.$existing->code.' (item #'.$existing->id.').';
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
            return 'Shopee item '.$shopeeItemId.' (tanpa model_id) sudah terhubung ke SKU '.$existing->code.' (item #'.$existing->id.').';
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

        $existing = Item::query()
            ->where('id', '!=', (int) $item->id)
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->orderBy('id')
            ->first();

        if ($existing === null) {
            return null;
        }

        return 'Pasangan TikTok product '.$productId.' / SKU '.$skuId
            .' sudah terhubung ke SKU '.$existing->code.' (item #'.$existing->id.').';
    }
}