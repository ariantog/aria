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
    /** Max recent candidate rows per Shopee shop_ref in one scan lookup. */
    private const MAX_ORDERS_PER_SHOP = 50;

    /** Max Shopee API tracking fetches per shop per barcode scan. */
    private const MAX_API_TRACKING_ATTEMPTS = 12;

    public function __construct(
        private ShopeeShippingDocumentService $shopeeShippingDocuments,
        private OmnichannelMarketplaceOrderTrackingPersist $trackingPersist,
    ) {}

    public function tryResolveOrderByTrackingBarcode(int $warehouseId, string $normalizedBarcode): ?MarketplaceChannelOrder
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            return null;
        }

        $barcode = OmnichannelTrackingCompare::normalize($normalizedBarcode);
        if ($barcode === '') {
            return null;
        }

        $shops = $this->distinctShopRefsForWarehouse($warehouseId);
        foreach ($shops as $shopRef) {
            $shopId = (int) $shopRef;
            if ($shopId <= 0) {
                continue;
            }

            $order = $this->scanShopRecentOrders($warehouseId, $shopId, $barcode, $normalizedBarcode);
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
            ->whereNull('return_dismissed_at')
            ->where(function ($query): void {
                $query->whereNotNull('awb_document_requested_at')
                    ->orWhereNotNull('awb_printed_at')
                    ->orWhere(function ($ready): void {
                        if (Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')) {
                            $ready->whereNotNull('awb_document_ready_at');
                        }
                    });
            })
            ->select('shop_ref')
            ->distinct()
            ->pluck('shop_ref')
            ->map(fn ($ref) => trim((string) $ref))
            ->filter(fn (string $ref) => $ref !== '')
            ->values()
            ->all();
    }

    private function scanShopRecentOrders(
        int $warehouseId,
        int $shopId,
        string $normalizedBarcode,
        string $rawBarcode,
    ): ?MarketplaceChannelOrder {
        $orders = MarketplaceChannelOrder::query()
            ->where('aria_warehouse_id', $warehouseId)
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shop_ref', (string) $shopId)
            ->whereNull('return_dismissed_at')
            ->where(function ($query): void {
                $query->whereNotNull('awb_document_requested_at')
                    ->orWhereNotNull('awb_printed_at')
                    ->orWhere(function ($ready): void {
                        if (Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')) {
                            $ready->whereNotNull('awb_document_ready_at');
                        }
                    });
            })
            ->orderByDesc('last_event_at')
            ->limit(self::MAX_ORDERS_PER_SHOP)
            ->get();

        $apiAttempts = 0;

        foreach ($orders as $order) {
            if ($apiAttempts >= self::MAX_API_TRACKING_ATTEMPTS) {
                break;
            }

            if ($this->localTrackingMatches($order, $rawBarcode)) {
                return $order;
            }

            $orderSn = trim((string) $order->order_ref);
            if ($orderSn === '' || OmnichannelTrackingCompare::matches($orderSn, $rawBarcode)) {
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

            if ($this->localTrackingMatches($order, $rawBarcode)) {
                return $order;
            }
        }

        return null;
    }

    private function localTrackingMatches(MarketplaceChannelOrder $order, string $barcode): bool
    {
        return OmnichannelTrackingCompare::matches(
            $barcode,
            (string) ($order->tracking_number ?? ''),
        );
    }
}