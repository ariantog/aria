<?php

namespace App\Services\Shopee;

use App\Models\MarketplaceChannelOrder;

/**
 * Fulfilment keys on a channel order used to pick courier pickup address_id for ship_order.
 */
final class ShopeeShipOrderPickupHints
{
    public function __construct(
        public readonly ?string $platformLocationId,
        public readonly int $ariaWarehouseId,
        public readonly string $shopRef,
    ) {}

    public static function fromChannelOrder(MarketplaceChannelOrder $order, int $fallbackShopId = 0): self
    {
        $loc = trim((string) ($order->platform_location_id ?? ''));
        $platformLocationId = $loc !== '' ? strtoupper($loc) : null;

        $shopRef = trim((string) ($order->shop_ref ?? ''));
        if ($shopRef === '' && $fallbackShopId > 0) {
            $shopRef = (string) $fallbackShopId;
        }

        return new self(
            $platformLocationId,
            (int) ($order->aria_warehouse_id ?? 0),
            $shopRef,
        );
    }

    public function hasFulfilmentHint(): bool
    {
        return $this->platformLocationId !== null || $this->ariaWarehouseId > 0;
    }
}