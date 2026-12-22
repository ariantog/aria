<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cross-channel listing sync after FLEXI staging MOVE (physical qty path — no on_order).
 */
class ShopeeFlexiOnOrderFollowUp
{
    public function __construct(
        private ShopeeFlexiOnOrderListingSync $listingSync,
        private OmnichannelPostSellItemMatcher $itemMatcher,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $lines  Shopee line summary (sku/qty)
     */
    public function afterStagingMove(int $shopId, string $orderRef, int $warehouseId, array $lines): void
    {
        if ($shopId <= 0 || trim($orderRef) === '' || $warehouseId <= 0 || $lines === []) {
            return;
        }

        try {
            $itemIds = $this->itemIdsFromLines($lines);
            if ($itemIds === []) {
                return;
            }
            $this->listingSync->pushForReservedItems($warehouseId, $itemIds, $orderRef);
        } catch (Throwable $e) {
            Log::warning('FLEXI listing sync after staging move failed', [
                'order_ref' => $orderRef,
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @deprecated FLEXI no longer reserves on_order on arrival; MOVE runs on Minta AWB.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function afterReserve(?int $shopId, string $orderRef, int $warehouseId, array $lines): void
    {
        unset($shopId, $orderRef, $warehouseId, $lines);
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
