<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\ShopeeFlexiShop;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
        private ShopeeFlexiIndonesiaCompletedGate $indonesiaCompletedGate,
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
     * Retry FLEXI staging MOVE when Indonesia domestic webhook reaches COMPLETED.
     */
    public function afterDomesticIndonesiaCompleted(string $orderRef): void
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '' || ! $this->indonesiaCompletedGate->allowsFlexiPosting($orderRef, true)) {
            return;
        }

        $normalized = $this->indonesiaCompletedGate->normalizeOrderSn($orderRef);
        $refs = array_values(array_unique([$orderRef, $normalized]));

        if (! Schema::hasTable('shopee_flexi_shops')) {
            return;
        }

        $flexiShopIds = ShopeeFlexiShop::query()->pluck('shop_id')->map(fn ($id) => (int) $id)->all();
        foreach ($flexiShopIds as $shopId) {
            if ($shopId <= 0) {
                continue;
            }

            $warehouseId = (int) (MarketplaceOnOrderReservation::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->whereIn('order_ref', $refs)
                ->orderByDesc('id')
                ->value('warehouse_id') ?? 0);

            if ($warehouseId <= 0) {
                continue;
            }

            $lines = $this->linesFromReservations($refs, $warehouseId);
            if ($lines === []) {
                continue;
            }

            try {
                $this->stagingMove->postIfNeeded($shopId, $normalized, $warehouseId, $lines, true);
            } catch (Throwable $e) {
                Log::warning('FLEXI staging move retry after Indonesia COMPLETED failed', [
                    'order_ref' => $orderRef,
                    'shop_id' => $shopId,
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $orderRefs
     * @return list<array<string, mixed>>
     */
    private function linesFromReservations(array $orderRefs, int $warehouseId): array
    {
        $rows = MarketplaceOnOrderReservation::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereIn('order_ref', $orderRefs)
            ->where('warehouse_id', $warehouseId)
            ->get(['item_id', 'qty']);

        $lines = [];
        foreach ($rows as $row) {
            $item = Item::find((int) $row->item_id);
            if ($item === null) {
                continue;
            }
            $qty = (float) $row->qty;
            if ($qty <= 0) {
                continue;
            }
            $lines[] = [
                'sku' => (string) $item->code,
                'qty' => $qty,
            ];
        }

        return $lines;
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