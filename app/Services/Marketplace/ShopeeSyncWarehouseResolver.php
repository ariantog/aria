<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Facades\Schema;

/**
 * Map Shopee pickup location → Aria warehouse via marketplace_warehouse_syncs / shopee_syncs matrix.
 * No sole-shop fallback when product_location_id is missing — ops must refresh order detail.
 */
class ShopeeSyncWarehouseResolver
{
    public function __construct(
        private MarketplaceWarehouseSyncResolver $warehouseSyncResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $pushData
     * @param  array<string, mixed>|null  $orderRow
     */
    public function ariaWarehouseIdForIngest(
        ?int $shopId,
        array $pushData = [],
        ?array $orderRow = null,
    ): int {
        if (! Schema::hasTable('shopee_syncs')) {
            return 0;
        }

        return $this->ariaWarehouseIdFromPickupPayload($shopId, $pushData, $orderRow);
    }

    /**
     * Map only when product_location_id is present in the payload — never sole-shop fallback.
     *
     * @param  array<string, mixed>  $pushData
     * @param  array<string, mixed>|null  $orderRow
     */
    public function ariaWarehouseIdFromPickupPayload(
        ?int $shopId,
        array $pushData = [],
        ?array $orderRow = null,
    ): int {
        if (! Schema::hasTable('shopee_syncs')) {
            return 0;
        }

        $pickup = app(ShopeeOrderPickupLocation::class)->extract($pushData, $orderRow);
        if ($pickup === null) {
            return 0;
        }

        return (int) $this->warehouseSyncResolver->ariaWarehouseForShopeePickup($shopId, $pickup);
    }
}