<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;

/**
 * FLEXI export shops SELL from gudang staging (after MOVE), not pickup / online aria_warehouse_id.
 */
class OmnichannelFlexiSellWarehouseResolver
{
    public function __construct(
        private ShopeeSyncInvoicePrefix $invoicePrefix,
        private ShopeeFlexiStagingWarehouse $stagingWarehouse,
    ) {}

    public function isFlexiExportOrder(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        return $this->isFlexiExportShopRef((string) ($order->shop_ref ?? ''));
    }

    public function isFlexiExportShopRef(?string $shopRef): bool
    {
        $shopId = (int) trim((string) ($shopRef ?? ''));

        return $shopId > 0 && $this->invoicePrefix->isFlexiExportShop($shopId);
    }

    /**
     * Sender warehouse + native stock panel checks for marketplace SELL on this order.
     */
    public function resolveSellWarehouseId(MarketplaceChannelOrder $order): int
    {
        $pickupWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if (! $this->isFlexiExportOrder($order)) {
            return $pickupWarehouseId;
        }

        $staging = $this->stagingWarehouse->resolveWarehouse();
        if ($staging !== null) {
            return (int) $staging->id;
        }

        return $pickupWarehouseId;
    }
}