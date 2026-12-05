<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Shopee\ShopeeShippingDocumentService;
use Illuminate\Support\Facades\Schema;

/**
 * On-demand Shopee tracking fetch when AWB barcode scan misses local DB (bounded API use).
 */
class OmnichannelShopeeAwbScanLookup
{
    private const MAX_ORDERS_PER_SHOP = 40;

    private const MAX_API_TRACKING_ATTEMPTS = 10;

    public function __construct(
        private ShopeeShippingDocumentService $shopeeShippingDocuments,
        private OmnichannelShopeeOrderTrackingPersist $trackingPersist,
    ) {}

    public function tryResolveOrderByTrackingBarcode(int $warehouseId, string $normalizedBarcode): ?MarketplaceChannelOrder
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')
            || ! Schema::hasColumn('marketplace_channel_orders', 'awb_document_requested_at')) {
            return null;
        }

        $barcode = $this->normalizeComparableTracking($normalizedBarcode);
        if ($barcode === '') {
            return null;
        }

        $shops = $this->distinctShopRefsForWarehouse($warehouseId);
        foreach ($shops as $shopRef) {
            $shopId = (int) $shopRef;
            if ($shopId <= 0) {
                continue;
            }

            $order = $this->scanShopRecentOrders($warehouseId, $shopId, $barcode);
            if ($order !== null) {
                return $order;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function distinctShopRefsForWarehouse(int $warehouseId): array
    {
        return MarketplaceChannelOrder::query()
            ->where('aria_warehouse_id', $warehouseId)
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereNotNull('awb_document_requested_at')
            ->whereNull('return_dismissed_at')
            ->select('shop_ref')
            ->distinct()
            ->pluck('shop_ref')
            ->map(fn ($ref) => trim((string) $ref))
            ->filter(fn (string $ref) => $ref !== '')
            ->values()
            ->all();
    }

    private function scanShopRecentOrders(int $warehouseId, int $shopId, string $barcode): ?MarketplaceChannelOrder
    {
        $orders = MarketplaceChannelOrder::query()
            ->where('aria_warehouse_id', $warehouseId)
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shop_ref', (string) $shopId)
            ->whereNotNull('awb_document_requested_at')
            ->whereNull('return_dismissed_at')
            ->orderByDesc('last_event_at')
            ->limit(self::MAX_ORDERS_PER_SHOP)
            ->get();

        $apiAttempts = 0;

        foreach ($orders as $order) {
            if ($apiAttempts >= self::MAX_API_TRACKING_ATTEMPTS) {
                break;
            }

            if ($this->localTrackingMatches($order, $barcode)) {
                return $order;
            }

            $orderSn = trim((string) $order->order_ref);
            if ($orderSn === '' || strcasecmp($orderSn, $barcode) === 0) {
                continue;
            }

            $trackingMap = $this->shopeeShippingDocuments->collectTrackingForOrderSns($shopId, [$orderSn]);
            $apiAttempts++;

            if ($trackingMap === []) {
                continue;
            }

            $tracking = trim((string) ($trackingMap[$orderSn] ?? ''));
            if ($tracking === '') {
                continue;
            }

            $this->trackingPersist->applyTrackingIfAllowed($order, $tracking);
            $order->refresh();

            if ($this->localTrackingMatches($order, $barcode)) {
                return $order;
            }
        }

        return null;
    }

    private function localTrackingMatches(MarketplaceChannelOrder $order, string $barcode): bool
    {
        $stored = $this->normalizeComparableTracking((string) ($order->tracking_number ?? ''));

        return $stored !== '' && strcasecmp($stored, $barcode) === 0;
    }

    private function normalizeComparableTracking(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? $value;

        return strtoupper(trim($value));
    }
}