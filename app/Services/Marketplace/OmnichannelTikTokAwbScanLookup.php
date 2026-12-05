<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

/**
 * On-demand TikTok / Tokopedia-on-TikTok tracking fetch when AWB barcode scan misses local DB.
 */
class OmnichannelTikTokAwbScanLookup
{
    /** Max recent candidate rows per TikTok shop_cipher in one scan lookup. */
    private const MAX_ORDERS_PER_SHOP = 50;

    /** Max TikTok API detail/document fetches per shop per barcode scan. */
    private const MAX_API_TRACKING_ATTEMPTS = 12;

    public function __construct(
        private TikTokShopOpenApiService $openApi,
        private OmnichannelMarketplaceOrderTrackingPersist $trackingPersist,
    ) {}

    public function tryResolveOrderByTrackingBarcode(int $warehouseId, string $rawBarcode): ?MarketplaceChannelOrder
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')
            || $this->openApi->isMock()) {
            return null;
        }

        if (OmnichannelTrackingCompare::normalize($rawBarcode) === '') {
            return null;
        }

        $shopCiphers = $this->distinctShopCiphersForWarehouse($warehouseId);
        foreach ($shopCiphers as $shopCipher) {
            $order = $this->scanShopRecentOrders($warehouseId, $shopCipher, $rawBarcode);
            if ($order !== null) {
                return $order;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function distinctShopCiphersForWarehouse(int $warehouseId): array
    {
        return MarketplaceChannelOrder::query()
            ->where('aria_warehouse_id', $warehouseId)
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->whereNull('return_dismissed_at')
            ->where(fn ($query) => $this->applyTikTokCandidateScope($query))
            ->select('shop_ref')
            ->distinct()
            ->pluck('shop_ref')
            ->map(fn ($ref) => trim((string) $ref))
            ->filter(fn (string $ref) => $ref !== '')
            ->values()
            ->all();
    }

    private function scanShopRecentOrders(int $warehouseId, string $shopCipher, string $rawBarcode): ?MarketplaceChannelOrder
    {
        $orders = MarketplaceChannelOrder::query()
            ->where('aria_warehouse_id', $warehouseId)
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('shop_ref', $shopCipher)
            ->whereNull('return_dismissed_at')
            ->where(fn ($query) => $this->applyTikTokCandidateScope($query))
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

            $orderId = trim((string) $order->order_ref);
            if ($orderId === '' || OmnichannelTrackingCompare::matches($orderId, $rawBarcode)) {
                continue;
            }

            $fetched = $this->fetchTrackingForOrder($shopCipher, $orderId, self::MAX_API_TRACKING_ATTEMPTS - $apiAttempts);
            $apiAttempts += $fetched['attempts'];
            $tracking = $fetched['tracking'];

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

    /**
     * @return array{tracking: string, attempts: int}
     */
    private function fetchTrackingForOrder(string $shopCipher, string $orderId, int $attemptBudget): array
    {
        if ($attemptBudget <= 0) {
            return ['tracking' => '', 'attempts' => 0];
        }

        $attempts = 0;
        $detail = $this->openApi->getOrderDetail($orderId, $shopCipher);
        $attempts++;
        if ($detail === null) {
            return ['tracking' => '', 'attempts' => $attempts];
        }

        $tracking = $this->trackingPersist->trackingFromTikTokOrderDetail($detail, $orderId);
        if ($tracking !== '') {
            return ['tracking' => $tracking, 'attempts' => $attempts];
        }

        $packageIds = $this->extractPackageIdsFromOrderDetail($detail, $orderId);
        foreach ($packageIds as $packageId) {
            if ($attempts >= $attemptBudget) {
                break;
            }

            $doc = $this->openApi->getPackageShippingDocument($shopCipher, $packageId);
            $attempts++;
            if ($doc === null) {
                continue;
            }

            $tracking = $this->trackingPersist->trackingFromTikTokPackageShippingDocument($doc);
            if ($tracking !== '') {
                return ['tracking' => $tracking, 'attempts' => $attempts];
            }
        }

        return ['tracking' => '', 'attempts' => $attempts];
    }

    /**
     * @return list<string>
     */
    private function extractPackageIdsFromOrderDetail(array $response, string $orderId): array
    {
        $order = $this->openApi->extractFirstOrder($response);
        if ($order === null) {
            return [];
        }

        $ids = [];
        $packages = $order['packages'] ?? $order['package_list'] ?? [];
        if (is_array($packages)) {
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                $id = trim((string) ($package['id'] ?? $package['package_id'] ?? ''));
                if ($id !== '') {
                    $ids[] = $id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyTikTokCandidateScope($query): void
    {
        $query->where(function ($outer): void {
            $outer->where(function ($minta): void {
                $minta->whereNotNull('awb_document_requested_at')
                    ->orWhereNotNull('awb_printed_at');
                if (Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')) {
                    $minta->orWhereNotNull('awb_document_ready_at');
                }
            })->orWhereIn('order_status', ['AWAITING_COLLECTION', 'AWAITING_SHIPMENT']);
        });
    }

    private function localTrackingMatches(MarketplaceChannelOrder $order, string $barcode): bool
    {
        return OmnichannelTrackingCompare::matches(
            $barcode,
            (string) ($order->tracking_number ?? ''),
        );
    }
}