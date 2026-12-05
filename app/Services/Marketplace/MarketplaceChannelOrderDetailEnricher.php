<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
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
    /** @var array<string, mixed>|null */
    private ?array $lastShopeeOrderDetailRow = null;

    /** @var array<string, mixed>|null */
    private ?array $lastTikTokOrderDetailResponse = null;

    public function __construct(
        protected ShopeeAdminOpenApiService $shopeeApi,
        protected TikTokShopOpenApiService $tikTokOpenApi,
        protected MarketplaceChannelOrderWarehousePersist $warehousePersist,
        protected MarketplaceTikTokCommercePlatformEnricher $commercePlatformEnricher,
        protected ShopeePushWebhookOnOrderApplicator $shopeeOnOrderApplicator,
        protected TikTokShopWebhookOnOrderApplicator $tikTokOnOrderApplicator,
        protected MarketplaceWebhookStatusPresenter $statusPresenter,
        protected OmnichannelTikTokAwbStaleHeal $tikTokAwbStaleHeal,
        protected OmnichannelShopeeAwbStaleHeal $shopeeAwbStaleHeal,
        protected OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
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

    public function enrichOrder(MarketplaceChannelOrder $order, bool $forceRefresh = false): void
    {
        $channel = strtolower((string) $order->channel);
        if (! $this->shouldAttemptEnrichment($channel)) {
            return;
        }

        if (! $forceRefresh && $this->shouldSkip($order, $channel)) {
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

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $this->persistTikTokOrderStatusFromDetail($order, $payload);
            $this->tikTokAwbStaleHeal->healFromApiDetail($order->fresh() ?? $order, $payload);
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $this->shopeeAwbStaleHeal->attemptHeal($order->fresh() ?? $order);
        }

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

        $this->applyOnOrderAfterEnrich($order->fresh() ?? $order);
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

        if ($this->needsTrackingBackfill($order)) {
            return false;
        }

        return $order->detail_enriched_at !== null;
    }

    private function needsTrackingBackfill(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            return false;
        }

        return ! filled($order->tracking_number ?? null);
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
            $this->lastShopeeOrderDetailRow = array_merge(
                ['order_status' => $order->order_status],
                $localPayload,
            );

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

        $this->lastShopeeOrderDetailRow = $orderRow;

        $payload = [
            'item_list' => $orderRow['item_list'] ?? [],
        ];
        if (isset($orderRow['package_list'])) {
            $payload['package_list'] = $orderRow['package_list'];
        }
        if (isset($orderRow['shipping_carrier'])) {
            $payload['shipping_carrier'] = $orderRow['shipping_carrier'];
        }
        if (isset($orderRow['tracking_number'])) {
            $payload['tracking_number'] = $orderRow['tracking_number'];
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
        $ariaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $ariaWarehouseId = $ariaWarehouseId > 0 ? $ariaWarehouseId : null;
        $shopCipher = $this->tikTokOpenApi->resolveShopCipherForOrderDetail(null, $shopRef, $ariaWarehouseId);

        if (! $this->tikTokOpenApi->isMock()
            && ! $this->tikTokOpenApi->liveCredentialsReady($shopCipher, $shopRef)) {
            return null;
        }

        $apiResponse = $this->tikTokOpenApi->getOrderDetail(
            (string) $order->order_ref,
            null,
            $shopRef,
            $ariaWarehouseId,
        );

        if ($apiResponse === null) {
            return null;
        }

        $this->lastTikTokOrderDetailResponse = $apiResponse;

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

    private function shopRefToPositiveInt(?string $shopRef): ?int
    {
        $shopRef = trim((string) $shopRef);
        if ($shopRef === '' || ! ctype_digit($shopRef)) {
            return null;
        }

        $id = (int) $shopRef;

        return $id > 0 ? $id : null;
    }

    protected function applyOnOrderAfterEnrich(MarketplaceChannelOrder $order): void
    {
        if (! (bool) config('marketplace.on_order.enabled', true)) {
            $this->resetEnrichDetailCache();

            return;
        }

        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            $this->resetEnrichDetailCache();

            return;
        }

        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;

        try {
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                $this->shopeeOnOrderApplicator->applyFromEnrichedChannelOrder(
                    $this->shopRefToPositiveInt($shopRef),
                    $orderRef,
                    $order->order_status,
                    $this->lastShopeeOrderDetailRow,
                    $warehouseId,
                );
            } elseif ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
                $this->tikTokOnOrderApplicator->applyFromEnrichedChannelOrder(
                    $orderRef,
                    $order->order_status,
                    $shopRef,
                    $warehouseId,
                    $this->lastTikTokOrderDetailResponse,
                );
            }
        } catch (Throwable $e) {
            Log::warning('Marketplace on_order after detail enrich failed', [
                'channel' => $channel,
                'order_ref' => $orderRef,
                'message' => $e->getMessage(),
            ]);
        }

        $this->resetEnrichDetailCache();
    }

    private function resetEnrichDetailCache(): void
    {
        $this->lastShopeeOrderDetailRow = null;
        $this->lastTikTokOrderDetailResponse = null;
    }

    /**
     * @param  array<string, mixed>  $apiResponse
     */
    private function persistTikTokOrderStatusFromDetail(MarketplaceChannelOrder $order, array $apiResponse): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'order_status')) {
            return;
        }

        $orderRow = $this->tikTokOpenApi->extractFirstOrder($apiResponse);
        if (! is_array($orderRow)) {
            return;
        }

        $ingestStatus = isset($orderRow['order_status']) ? trim((string) $orderRow['order_status']) : '';
        if ($ingestStatus === '') {
            return;
        }

        $summaryStatus = $this->statusPresenter->resolveSummaryStatusForChannelOrder(
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            $ingestStatus,
            $apiResponse,
        );

        if ($summaryStatus === null
            || ! $this->statusPresenter->shouldReplaceChannelOrderStatus(
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                $order->order_status,
                $summaryStatus,
            )) {
            return;
        }

        $order->order_status = $summaryStatus;
        $order->save();
        $this->postSellFlagsRefresher->refreshOrder($order);
    }
}