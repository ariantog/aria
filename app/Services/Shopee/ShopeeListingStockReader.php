<?php

namespace App\Services\Shopee;

use App\Models\Item;

/**
 * Read marketplace listing sellable qty at a Shopee warehouse location (Stock Open API).
 */
class ShopeeListingStockReader
{
    public function __construct(
        private ShopeeStockApiService $stockApi,
    ) {}

    public function isReady(): bool
    {
        return $this->stockApi->isReady();
    }

    /**
     * Sellable stock for one linked SKU at a pickup location_id (from shopee_syncs / MWS).
     */
    public function locationSellable(Item $item, string $locationId): ?int
    {
        $shopeeItemId = (int) ($item->shopee_item_id ?? 0);
        $modelId = (int) ($item->shopee_model_id ?? 0);
        $locationId = trim($locationId);

        if ($shopeeItemId <= 0 || $modelId <= 0 || $locationId === '') {
            return null;
        }

        if (! $this->stockApi->isReady()) {
            return null;
        }

        $snapshot = $this->stockApi->stockSnapshotForItem(
            $shopeeItemId,
            $modelId,
            $locationId,
            (string) ($item->code ?? ''),
        );

        if ($snapshot === null) {
            return null;
        }

        $sellable = $snapshot['sellable'] ?? null;

        return $sellable !== null ? (int) $sellable : null;
    }
}