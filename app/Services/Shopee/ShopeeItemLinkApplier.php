<?php

namespace App\Services\Shopee;

use App\Models\Item;
use App\Services\Marketplace\ItemMarketplaceLinkResolver;
use App\Services\Marketplace\MarketplaceItemLinkCollisionGuard;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;

/**
 * Persist Shopee marketplace IDs on an Aria item — link only.
 *
 * Writes {@see Item::$shopee_item_id} and {@see Item::$shopee_model_id} only;
 * does not change SKU, catalog, price, stock, or other item fields.
 */
class ShopeeItemLinkApplier
{
    public function __construct(
        private ShopeeStockApiService $stockApi,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private MarketplaceItemLinkCollisionGuard $linkCollisionGuard,
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
    ) {}

    /**
     * @param  list<array<string, mixed>>|null  $prefetchedModels
     * @return array{ok: bool, unchanged?: bool, message?: string, shopee_model_id?: ?int}
     */
    public function apply(Item $item, int $shopeeItemId, ?int $explicitModelId = null, ?array $prefetchedModels = null): array
    {
        if ($shopeeItemId <= 0) {
            return ['ok' => false, 'message' => 'Shopee item ID tidak valid.'];
        }

        $models = $prefetchedModels;
        if ($models === null) {
            $models = $this->stockApi->isReady()
                ? $this->stockApi->modelsForItem($shopeeItemId)
                : [];
        }

        $modelId = (int) ($explicitModelId ?? 0);

        if ($modelId <= 0 && $models !== []) {
            $picked = ShopeeModelStock::pickModelBySku($models, (string) $item->code);
            if ($picked === null && count($models) > 1) {
                return [
                    'ok' => false,
                    'message' => 'Variasi tidak jelas — isi shopee_model_id atau pastikan Kode Variasi = '.$item->code,
                ];
            }
            $modelId = (int) ($picked['model_id'] ?? ($models[0]['model_id'] ?? 0));
        }

        if ($models !== [] && $modelId > 0) {
            $picked = ShopeeModelStock::pickModel($models, $modelId, (string) $item->code);
            if ($picked === null) {
                return ['ok' => false, 'message' => 'shopee_model_id tidak valid untuk item Shopee ini.'];
            }
        }

        $storedModelId = $modelId > 0 ? $modelId : null;
        $existingItemId = (int) ($item->shopee_item_id ?? 0);
        $existingModelId = (int) ($item->shopee_model_id ?? 0);
        $newModelId = (int) ($storedModelId ?? 0);

        if ($existingItemId === $shopeeItemId && $existingModelId === $newModelId) {
            $this->refreshPostSellFlags($item);

            return ['ok' => true, 'unchanged' => true, 'shopee_model_id' => $storedModelId];
        }

        $collision = $this->linkCollisionGuard->shopeePairOwnedByOtherItem($item, $shopeeItemId, $storedModelId);
        if ($collision !== null) {
            return ['ok' => false, 'message' => $collision];
        }

        // Callers that pass $prefetchedModels (bulk link, auto-link) have opted out of extra
        // Shopee calls: bulk runs handle 1000 rows per batch and auto-link has an hourly API
        // budget. Only look up listing labels from the API when this method fetched the models
        // itself; otherwise use what the prefetched models already tell us. Missing labels are
        // filled in later by ItemMarketplaceLinkListingEnricher on the item's Shopee tab.
        $listingSku = null;
        $listingName = null;
        $resolvedModelId = (int) ($storedModelId ?? 0);
        if ($resolvedModelId > 0 && $prefetchedModels !== null) {
            foreach ($models as $model) {
                if ((int) ($model['model_id'] ?? 0) === $resolvedModelId) {
                    $sku = trim((string) ($model['model_sku'] ?? ''));
                    $listingSku = $sku !== '' ? $sku : null;
                    break;
                }
            }
        } elseif ($resolvedModelId > 0 && $this->stockApi->isReady()) {
            $labelRow = $this->stockApi->listingLabelsForPairs([
                ['item_id' => $shopeeItemId, 'model_id' => $resolvedModelId],
            ]);
            $merged = $labelRow[$shopeeItemId.':'.$resolvedModelId] ?? null;
            if (is_array($merged)) {
                $listingSku = $merged['marketplace_sku'] ?? null;
                $listingName = $merged['marketplace_name'] ?? null;
            }
        }

        $this->persistLinkOnly($item, $shopeeItemId, $storedModelId, $listingSku, $listingName);
        $this->refreshPostSellFlags($item);

        return ['ok' => true, 'shopee_model_id' => $storedModelId];
    }

    private function refreshPostSellFlags(Item $item): void
    {
        $this->postSellFlagsRefresher->refreshOrdersAffectedByItemLinkChange($item, [
            'shopee_item_id',
            'shopee_model_id',
        ]);
    }

    private function persistLinkOnly(
        Item $item,
        int $shopeeItemId,
        ?int $shopeeModelId,
        ?string $marketplaceSellerSku = null,
        ?string $marketplaceProductName = null,
    ): void {
        $item->shopee_item_id = $shopeeItemId;
        $item->shopee_model_id = $shopeeModelId;
        $item->save();

        $modelId = (int) ($shopeeModelId ?? 0);
        if ($modelId > 0) {
            $this->marketplaceLinkResolver->upsertShopeeLink(
                $item,
                $shopeeItemId,
                $modelId,
                null,
                null,
                $marketplaceSellerSku,
                $marketplaceProductName,
            );
        }
    }
}
