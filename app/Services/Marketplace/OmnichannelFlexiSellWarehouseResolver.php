<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\ShopeeFlexiShop;
use App\Support\PageLookupMemo;
use Illuminate\Support\Facades\Schema;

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
     * FLEXI shop the order was sold in, also when the row now carries the Indonesian shop: both shops can
     * push the same order_sn and the unified row keeps the shop of the last push.
     */
    public function flexiShopIdForOrder(MarketplaceChannelOrder $order): int
    {
        if ($this->isFlexiExportOrder($order)) {
            return (int) $order->shop_ref;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '' || strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return 0;
        }

        $shopRefs = $this->flexiShopRefs();
        if ($shopRefs === [] || ! Schema::hasTable('marketplace_webhook_events')) {
            return 0;
        }

        return (int) MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->whereIn('shop_ref', $shopRefs)
            ->value('shop_ref');
    }

    /**
     * @return list<string>
     */
    public function flexiShopRefs(): array
    {
        if (! Schema::hasTable('shopee_flexi_shops')) {
            return [];
        }

        return PageLookupMemo::remember('shopee_flexi_shop_refs', static fn (): array => ShopeeFlexiShop::query()
            ->where('shop_id', '>', 0)
            ->pluck('shop_id')
            ->map(static fn ($id): string => (string) (int) $id)
            ->all());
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
