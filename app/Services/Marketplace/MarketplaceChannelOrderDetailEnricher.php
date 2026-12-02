<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\TiktokShopSync;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Fetch marketplace order detail in memory and persist normalized warehouse keys on channel orders.
 */
class MarketplaceChannelOrderDetailEnricher
{
    public function __construct(
        protected ShopeeAdminOpenApiService $shopeeApi,
        protected TikTokShopOpenApiService $tikTokOpenApi,
        protected MarketplaceChannelOrderWarehousePersist $warehousePersist,
        protected MarketplaceTikTokCommercePlatformEnricher $commercePlatformEnricher,
    ) {}

    public function shouldAttemptEnrichment(string $channel): bool
    {
        $channel = strtolower(trim($channel));

        return in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true);
    }

    public function enrichByRefs(string $channel, string $orderRef): void
    {
        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($orderRef === '' || ! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return;
        }

        $this->enrichOrder($order);
    }

    public function enrichOrder(MarketplaceChannelOrder $order): void
    {
        $channel = strtolower((string) $order->channel);
        if (! $this->shouldAttemptEnrichment($channel)) {
            return;
        }

        if ($this->shouldSkip($order, $channel)) {
            return;
        }

        $error = null;

        try {
            $payload = match ($channel) {
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE => $this->fetchShopeeWarehousePayload($order),
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK => $this->fetchTikTokWarehousePayload($order),
                default => null,
            };
        } catch (Throwable $e) {
            $payload = null;
            $error = mb_substr($e->getMessage(), 0, 250);
            Log::warning('Marketplace channel order detail enrich failed', [
                'channel' => $channel,
                'order_ref' => $order->order_ref,
                'message' => $e->getMessage(),
            ]);
        }

        if ($payload === null) {
            $this->warehousePersist->resolveAndPersistAriaWarehouseFromAvailableContext($order);
            $this->warehousePersist->markDetailEnrichAttempt($order, success: false, error: $error ?? 'Detail tidak tersedia.');

            return;
        }

        $commercePlatform = null;
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $commercePlatform = $this->tikTokOpenApi->extractCommercePlatform($payload);
        }

        $this->warehousePersist->persistFromDetail($order, $payload, $commercePlatform);
        $this->warehousePersist->markDetailEnrichAttempt($order, success: true, error: null);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
            && filled($commercePlatform)
            && $this->commercePlatformEnricher->shouldAttemptEnrichment()) {
            $this->commercePlatformEnricher->persistCommercePlatform(
                $channel,
                (string) $order->order_ref,
                strtoupper((string) $commercePlatform),
                $order->fresh(),
            );
        }
    }

    protected function shouldSkip(MarketplaceChannelOrder $order, string $channel): bool
    {
        if ($this->warehousePersist->orderNeedsWarehouseHydration($order)) {
            return false;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
            && Schema::hasColumn('marketplace_channel_orders', 'commerce_platform')
            && ! filled($order->commerce_platform)) {
            return false;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')
            && ! filled($order->shipping_agent)) {
            return false;
        }

        return $order->detail_enriched_at !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchShopeeWarehousePayload(MarketplaceChannelOrder $order): ?array
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        $localPayload = $this->warehousePersist->localWarehousePayloadForOrder($order);
        if ($localPayload !== null) {
            return $localPayload;
        }

        $shopId = $this->shopRefToPositiveInt($order->shop_ref);
        $detail = $this->shopeeApi->getOrderDetail(
            $orderRef,
            $shopId,
            ShopeeFlexiOrderDetailFields::OPTIONAL,
        );

        $orderRow = is_array($detail) ? ($detail['response']['order_list'][0] ?? null) : null;
        if (! is_array($orderRow)) {
            return null;
        }

        $payload = [
            'item_list' => $orderRow['item_list'] ?? [],
        ];
        if (isset($orderRow['package_list'])) {
            $payload['package_list'] = $orderRow['package_list'];
        }
        if (isset($orderRow['shipping_carrier'])) {
            $payload['shipping_carrier'] = $orderRow['shipping_carrier'];
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchTikTokWarehousePayload(MarketplaceChannelOrder $order): ?array
    {
        if (! $this->tikTokOpenApi->isMock() && ! $this->tikTokOpenApi->liveAccessTokenAvailable()) {
            return null;
        }

        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
        $shopCipher = $this->resolveTikTokShopCipher($shopRef);

        if (! $this->tikTokOpenApi->isMock()
            && ! $this->tikTokOpenApi->liveCredentialsReady($shopCipher, $shopRef)) {
            return null;
        }

        $apiResponse = $this->tikTokOpenApi->getOrderDetail(
            (string) $order->order_ref,
            $shopCipher,
            $shopRef,
        );

        if ($apiResponse === null) {
            return null;
        }

        $orderRow = $this->tikTokOpenApi->extractFirstOrder($apiResponse);
        if ($orderRow === null) {
            return $apiResponse;
        }

        return array_merge($apiResponse, [
            'data' => array_replace_recursive(
                is_array($apiResponse['data'] ?? null) ? $apiResponse['data'] : [],
                ['orders' => [$orderRow]],
            ),
        ]);
    }

    protected function resolveTikTokShopCipher(?string $shopRef): ?string
    {
        if (filled($shopRef) && Schema::hasTable('tiktok_shop_syncs')) {
            $cipher = TiktokShopSync::query()
                ->where('shop_ref', $shopRef)
                ->value('shop_cipher');
            if (filled($cipher)) {
                return trim((string) $cipher);
            }
        }

        $fallback = trim((string) config('tiktok_shop.shop_cipher', ''));

        return $fallback !== '' ? $fallback : null;
    }

    private function shopRefToPositiveInt(?string $shopRef): ?int
    {
        $shopRef = trim((string) $shopRef);
        if ($shopRef === '' || ! ctype_digit($shopRef)) {
            return null;
        }

        $id = (int) $shopRef;

        return $id > 0 ? $id : null;
    }
}