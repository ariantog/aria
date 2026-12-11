<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceWarehouseSync;
use Illuminate\Support\Facades\Log;

/**
 * OMN-95: after domestic Shopee ID or TikTok on_order reserve, push sellable listing to other mapped shops.
 */
class OmnichannelOnOrderCrossChannelListingSync
{
    public function __construct(
        private OmnichannelOnOrderListingSyncSettings $syncSettings,
        private MarketplaceListingPushTargetResolver $targets,
        private MarketplaceListingStockPusher $pusher,
        private ShopeeFlexiOnOrderListingSync $flexiListingHelpers,
        private ShopeeSyncInvoicePrefix $invoicePrefix,
    ) {}

    public function enabled(): bool
    {
        return $this->syncSettings->crossChannelEnabled();
    }

    /**
     * @param  list<int>  $itemIds
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushAfterReserve(
        string $originChannel,
        ?string $originShopRef,
        int $warehouseId,
        array $itemIds,
        ?string $orderRef = null,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];

        if (! $this->enabled() || $warehouseId <= 0 || $itemIds === []) {
            return $stats;
        }

        $targets = $this->targetsAfterReserve($originChannel, $originShopRef, $warehouseId);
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
                $result = $this->pusher->pushOnOrderCrossChannelTarget($item, $target, $orderRef);
                $stats['pushed'] += $result['pushed'];
                $stats['skipped'] += $result['skipped'];
                $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            }
        }

        if ($stats['errors'] !== []) {
            Log::debug('on_order cross-channel listing sync completed with messages', [
                'order_ref' => $orderRef,
                'origin_channel' => $originChannel,
                'origin_shop_ref' => $originShopRef,
                'warehouse_id' => $warehouseId,
                'stats' => $stats,
            ]);
        }

        return $stats;
    }

    /**
     * Hook 2: after Shopee pickup moves on_order between gudang, refresh cross-channel sellable on both warehouses.
     *
     * @param  list<int>  $itemIds
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushAfterPickupRealign(
        string $originChannel,
        ?string $originShopRef,
        int $oldWarehouseId,
        int $newWarehouseId,
        array $itemIds,
        ?string $orderRef = null,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];

        if (! $this->syncSettings->pickupRealignCrossChannelEnabled() || $itemIds === []) {
            return $stats;
        }

        foreach ([$oldWarehouseId, $newWarehouseId] as $warehouseId) {
            if ($warehouseId <= 0) {
                continue;
            }

            $batch = $this->pushAfterReserve(
                $originChannel,
                $originShopRef,
                $warehouseId,
                $itemIds,
                $orderRef,
            );
            $stats['pushed'] += $batch['pushed'];
            $stats['skipped'] += $batch['skipped'];
            $stats['errors'] = array_merge($stats['errors'], $batch['errors']);
        }

        return $stats;
    }

    /**
     * @return list<array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}>
     */
    public function targetsAfterReserve(string $originChannel, ?string $originShopRef, int $warehouseId): array
    {
        $originChannel = strtolower(trim($originChannel));
        $originShopRef = trim((string) $originShopRef);

        $originIsDomesticShopee = $originChannel === MarketplaceWarehouseSync::CHANNEL_SHOPEE
            && $originShopRef !== ''
            && (int) $originShopRef > 0
            && ! $this->invoicePrefix->isFlexiExportShop((int) $originShopRef);

        return array_values(array_filter(
            $this->targets->targetsForWarehouse($warehouseId),
            function (array $target) use ($originChannel, $originShopRef, $originIsDomesticShopee): bool {
                $targetChannel = strtolower((string) ($target['channel'] ?? ''));
                $targetShopRef = trim((string) ($target['shop_ref'] ?? ''));

                if ($targetChannel === $originChannel && $targetShopRef === $originShopRef) {
                    return false;
                }

                if ($originIsDomesticShopee && $this->flexiListingHelpers->isShopeeIndonesiaDomesticTarget($target)) {
                    return false;
                }

                return true;
            },
        ));
    }

}