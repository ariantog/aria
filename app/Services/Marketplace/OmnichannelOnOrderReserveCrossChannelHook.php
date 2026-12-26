<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fan-out cross-marketplace listing sync after on_order reserve or release (OMN-95).
 */
class OmnichannelOnOrderReserveCrossChannelHook
{
    public function __construct(
        private OmnichannelOnOrderCrossChannelListingSync $crossChannelListingSync,
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
    ) {}

    /**
     * @param  list<int>  $newItemIds  Newly created reservation item ids only
     */
    public function afterNewReservations(
        string $channel,
        string $orderRef,
        int $warehouseId,
        array $newItemIds,
    ): void {
        if ($newItemIds === [] || $warehouseId <= 0) {
            return;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return;
        }

        $shopRef = $this->originShopRefForOrder($channel, $orderRef);
        if ($this->skipShopeeFlexiOrigin($channel, $shopRef)) {
            return;
        }

        $this->pushListing($channel, $shopRef, $warehouseId, $newItemIds, $orderRef);
    }

    /**
     * Refresh peer marketplace listings after on_order release (cancel, unlink, qty drop to zero).
     *
     * @param  array<int, list<int>>  $itemIdsByWarehouse  warehouse_id => item ids
     */
    public function afterReleasedReservations(
        string $channel,
        string $orderRef,
        array $itemIdsByWarehouse,
    ): void {
        if ($itemIdsByWarehouse === []) {
            return;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return;
        }

        $shopRef = $this->originShopRefForOrder($channel, $orderRef);
        if ($this->skipShopeeFlexiOrigin($channel, $shopRef)) {
            return;
        }

        foreach ($itemIdsByWarehouse as $warehouseId => $itemIds) {
            $warehouseId = (int) $warehouseId;
            $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
            $itemIds = array_values(array_filter($itemIds, static fn (int $id) => $id > 0));
            if ($warehouseId <= 0 || $itemIds === []) {
                continue;
            }
            $this->pushListing($channel, $shopRef, $warehouseId, $itemIds, $orderRef);
        }
    }

    private function originShopRefForOrder(string $channel, string $orderRef): ?string
    {
        $shopRef = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->value('shop_ref');

        $shopRef = trim((string) ($shopRef ?? ''));

        return $shopRef !== '' ? $shopRef : null;
    }

    private function skipShopeeFlexiOrigin(string $channel, ?string $shopRef): bool
    {
        if ($channel !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE || $shopRef === null) {
            return false;
        }

        $shopId = (int) $shopRef;

        return $shopId > 0 && $this->shopeeInvoicePrefix->isFlexiExportShop($shopId);
    }

    /**
     * @param  list<int>  $itemIds
     */
    private function pushListing(
        string $originChannel,
        ?string $originShopRef,
        int $warehouseId,
        array $itemIds,
        string $orderRef,
    ): void {
        try {
            $this->crossChannelListingSync->pushAfterReserve(
                $originChannel,
                $originShopRef,
                $warehouseId,
                $itemIds,
                $orderRef,
            );
        } catch (Throwable $e) {
            Log::warning('on_order cross-channel listing sync failed', [
                'order_ref' => $orderRef,
                'origin_channel' => $originChannel,
                'origin_shop_ref' => $originShopRef,
                'warehouse_id' => $warehouseId,
                'message' => $e->getMessage(),
            ]);
        }
    }
}