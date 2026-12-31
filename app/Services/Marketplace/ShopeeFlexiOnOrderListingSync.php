<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceWarehouseSync;
use Illuminate\Support\Facades\Log;

/**
 * OMN-95 slice: after FLEXI on_order reserve, push sellable listing to other channels only.
 *
 * Shopee FLEXI export and Shopee Indonesia domestic share the same physical stock pool — never
 * push listing qty down on domestic Shopee shops ({@see ShopeeSyncInvoicePrefix::isFlexiExportShop}
 * is false). TikTok, Tokopedia, and other mapped channels still receive sellable updates.
 */
class ShopeeFlexiOnOrderListingSync
{
    public function __construct(
        private MarketplaceListingPushTargetResolver $targets,
        private MarketplaceListingStockPusher $pusher,
        private ShopeeSyncInvoicePrefix $invoicePrefix,
        private OmnichannelOnOrderListingSyncSettings $listingSyncSettings,
        private OmnichannelFlexiStagingMovePostSyncSettings $postMoveSyncSettings,
    ) {}

    public function enabled(): bool
    {
        return $this->listingSyncSettings->flexiEnabled();
    }

    /**
     * @param  list<int>  $itemIds
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushForReservedItems(int $pickupWarehouseId, array $itemIds, ?string $orderRef = null): array
    {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];

        if (! $this->enabled() || $pickupWarehouseId <= 0 || $itemIds === []) {
            return $stats;
        }

        $targets = $this->targetsExcludingShopeeIndonesia($pickupWarehouseId);
        $targets = $this->filterTargetsForOnOrderReserve($targets);
        if ($targets === []) {
            $stats['skipped']++;

            return $stats;
        }

        foreach (array_values(array_unique(array_map('intval', $itemIds))) as $itemId) {
            if ($itemId <= 0) {
                continue;
            }
            $item = Item::query()->find($itemId);
            if ($item === null) {
                $stats['skipped']++;
                $stats['errors'][] = 'Item #'.$itemId.' tidak ditemukan.';

                continue;
            }

            foreach ($targets as $target) {
                $result = $this->pusher->pushFlexiOnOrderReserveTarget(
                    $item,
                    $target,
                    $orderRef,
                );
                $stats['pushed'] += $result['pushed'];
                $stats['skipped'] += $result['skipped'];
                $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            }
        }

        if ($stats['errors'] !== []) {
            Log::debug('FLEXI on_order listing sync completed with messages', [
                'order_ref' => $orderRef,
                'warehouse_id' => $pickupWarehouseId,
                'stats' => $stats,
            ]);
        }

        return $stats;
    }

    /**
     * @return list<array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}>
     */
    public function targetsExcludingShopeeIndonesia(int $warehouseId): array
    {
        return array_values(array_filter(
            $this->targets->targetsForWarehouse($warehouseId),
            fn (array $target): bool => ! $this->isShopeeIndonesiaDomesticTarget($target),
        ));
    }

    /**
     * Domestic Shopee target (not a FLEXI export shop). The domestic Shopee entries are ONE shop with
     * several mapped gudang — each gudang has its own quantity / on_order, and Shopee deducts its own
     * sale — so an order from domestic Shopee never pushes to them (ari, 2026-12-31; not a "shared pool").
     *
     * @param  array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}  $target
     */
    public function isShopeeIndonesiaDomesticTarget(array $target): bool
    {
        if (strtolower((string) ($target['channel'] ?? '')) !== MarketplaceWarehouseSync::CHANNEL_SHOPEE) {
            return false;
        }

        $shopId = (int) ($target['shop_ref'] ?? 0);
        if ($shopId <= 0) {
            return false;
        }

        return ! $this->invoicePrefix->isFlexiExportShop($shopId);
    }

    /**
     * When post-move TikTok sync is enabled, TikTok listing runs after staging MOVE (pickup + staging gudang).
     *
     * @param  list<array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}>  $targets
     * @return list<array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}>
     */
    private function filterTargetsForOnOrderReserve(array $targets): array
    {
        if (! $this->postMoveSyncSettings->tiktokEnabled()) {
            return $targets;
        }

        return array_values(array_filter(
            $targets,
            fn (array $target): bool => strtolower((string) ($target['channel'] ?? ''))
                !== MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        ));
    }
}
