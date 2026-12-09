<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceOnOrderReservation;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * After FLEXI on_order reserve: optional auto MOVE to staging + cross-channel listing sync.
 */
class ShopeeFlexiOnOrderFollowUp
{
    public function __construct(
        private ShopeeFlexiStagingMovePoster $stagingMove,
        private ShopeeFlexiOnOrderListingSync $listingSync,
        private OmnichannelPostSellItemMatcher $itemMatcher,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $lines  Shopee line summary (sku/qty)
     */
    public function afterReserve(?int $shopId, string $orderRef, int $warehouseId, array $lines): void
    {
        if ($shopId === null || $shopId <= 0 || trim($orderRef) === '' || $warehouseId <= 0) {
            return;
        }

        try {
            $this->stagingMove->postIfNeeded($shopId, $orderRef, $warehouseId, $lines);
        } catch (Throwable $e) {
            Log::warning('FLEXI staging move follow-up failed', [
                'order_ref' => $orderRef,
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);
        }

        try {
            $itemIds = $this->reservedItemIds($orderRef, $warehouseId);
            if ($itemIds === []) {
                $itemIds = $this->itemIdsFromLines($lines);
            }
            $this->listingSync->pushForReservedItems($warehouseId, $itemIds, $orderRef);
        } catch (Throwable $e) {
            Log::warning('FLEXI on_order listing sync failed', [
                'order_ref' => $orderRef,
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return list<int>
     */
    private function reservedItemIds(string $orderRef, int $warehouseId): array
    {
        return MarketplaceOnOrderReservation::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $warehouseId)
            ->pluck('item_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<int>
     */
    private function itemIdsFromLines(array $lines): array
    {
        $ids = [];
        foreach ($lines as $line) {
            $item = $this->itemMatcher->resolveItemForOnOrderReservation(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $line);
            if ($item !== null) {
                $ids[] = (int) $item->id;
            }
        }

        return array_values(array_unique($ids));
    }
}