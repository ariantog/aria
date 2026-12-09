<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * On-demand marketplace order-detail API JSON for maintainer debugging (not persisted on channel rows).
 */
class OmnichannelMarketplaceApiJsonService
{
    /** @var array<string, array{body: mixed, fetched_at: string, source: string}> */
    private array $requestCache = [];

    public function __construct(
        private ShopeeAdminOpenApiService $shopeeApi,
        private TikTokShopOpenApiService $tikTokOpenApi,
        private ShopeeOrderShadowRecorder $shopeeShadowRecorder,
    ) {}

    /**
     * @return array{ok: bool, fetched_at: string|null, source: string, body: mixed, error?: string}
     */
    public function shopeeOrderDetailJson(string $orderSn, bool $forceRefresh = false): array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return $this->failure('ordersn kosong.', 'validation');
        }

        $cacheKey = 'shopee:'.$orderSn;
        if (! $forceRefresh && isset($this->requestCache[$cacheKey])) {
            $cached = $this->requestCache[$cacheKey];

            return [
                'ok' => $cached['body'] !== null,
                'fetched_at' => $cached['fetched_at'],
                'source' => 'cache',
                'body' => $cached['body'],
                'error' => $cached['body'] === null ? 'Detail API kosong (cache).' : null,
            ];
        }

        $shopId = $this->resolveShopeeShopId($orderSn);

        try {
            $body = $this->shopeeApi->getOrderDetail(
                $orderSn,
                $shopId,
                ShopeeFlexiOrderDetailFields::OPTIONAL,
            );
        } catch (Throwable $e) {
            return $this->failure(mb_substr($e->getMessage(), 0, 500), 'get_order_detail');
        }

        $fetchedAt = now()->toIso8601String();
        $this->remember($cacheKey, $body, $fetchedAt, 'get_order_detail');

        if ($body === null) {
            return [
                'ok' => false,
                'fetched_at' => $fetchedAt,
                'source' => 'get_order_detail',
                'body' => null,
                'error' => 'get_order_detail mengembalikan null — cek OAuth, shop_id, atau laravel.log.',
            ];
        }

        if ($forceRefresh) {
            $this->persistShopeeOrderDetail($orderSn, $body);
        }

        return [
            'ok' => true,
            'fetched_at' => $fetchedAt,
            'source' => 'get_order_detail',
            'body' => $body,
        ];
    }

    /**
     * @return array{ok: bool, fetched_at: string|null, source: string, body: mixed, error?: string}
     */
    public function tikTokOrderDetailJson(string $orderRef, bool $forceRefresh = false): array
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return $this->failure('order_ref kosong.', 'validation');
        }

        $cacheKey = 'tiktok:'.$orderRef;
        if (! $forceRefresh && isset($this->requestCache[$cacheKey])) {
            $cached = $this->requestCache[$cacheKey];

            return [
                'ok' => $cached['body'] !== null,
                'fetched_at' => $cached['fetched_at'],
                'source' => 'cache',
                'body' => $cached['body'],
                'error' => $cached['body'] === null ? 'Detail API kosong (cache).' : null,
            ];
        }

        [$shopRef, $ariaWarehouseId] = $this->resolveTikTokShopContext($orderRef);
        $shopCipher = $this->tikTokOpenApi->resolveShopCipherForOrderDetail(null, $shopRef, $ariaWarehouseId);

        if (! $this->tikTokOpenApi->isMock()
            && ! $this->tikTokOpenApi->liveCredentialsReady($shopCipher, $shopRef)) {
            return $this->failure('Kredensial TikTok Shop belum siap (OAuth / shop_cipher).', 'credentials');
        }

        try {
            $body = $this->tikTokOpenApi->getOrderDetail(
                $orderRef,
                null,
                $shopRef,
                $ariaWarehouseId,
            );
        } catch (Throwable $e) {
            return $this->failure(mb_substr($e->getMessage(), 0, 500), 'getOrderDetail');
        }

        $fetchedAt = now()->toIso8601String();
        $this->remember($cacheKey, $body, $fetchedAt, 'getOrderDetail');

        if ($body === null) {
            return [
                'ok' => false,
                'fetched_at' => $fetchedAt,
                'source' => 'getOrderDetail',
                'body' => null,
                'error' => 'getOrderDetail mengembalikan null — cek OAuth, shop_cipher, atau laravel.log.',
            ];
        }

        return [
            'ok' => true,
            'fetched_at' => $fetchedAt,
            'source' => 'getOrderDetail',
            'body' => $body,
        ];
    }

    private function resolveShopeeShopId(string $orderSn): ?int
    {
        if (Schema::hasTable('marketplace_order_shadows')) {
            $shadow = MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', $orderSn)
                ->first();
            $shopId = (int) ($shadow?->shop_id ?? 0);
            if ($shopId > 0) {
                return $shopId;
            }
        }

        if (Schema::hasTable('marketplace_channel_orders')) {
            $order = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $orderSn)
                ->first();
            if ($order !== null) {
                return $this->shopRefToPositiveInt($order->shop_ref);
            }
        }

        return null;
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    private function resolveTikTokShopContext(string $orderRef): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return [null, null];
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order === null) {
            return [null, null];
        }

        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
        $ariaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);

        return [$shopRef, $ariaWarehouseId > 0 ? $ariaWarehouseId : null];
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

    /**
     * @return array{ok: false, fetched_at: null, source: string, body: null, error: string}
     */
    private function failure(string $message, string $source): array
    {
        return [
            'ok' => false,
            'fetched_at' => null,
            'source' => $source,
            'body' => null,
            'error' => $message,
        ];
    }

    private function remember(string $cacheKey, mixed $body, string $fetchedAt, string $source): void
    {
        $this->requestCache[$cacheKey] = [
            'body' => $body,
            'fetched_at' => $fetchedAt,
            'source' => $source,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function persistShopeeOrderDetail(string $orderSn, array $body): void
    {
        if (! Schema::hasTable('marketplace_order_shadows')) {
            return;
        }

        $shopId = $this->resolveShopeeShopId($orderSn);

        $shadow = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('external_order_sn', $orderSn)
            ->first();

        $pushStatus = $shadow?->channel_status;
        if ($pushStatus === null && Schema::hasTable('marketplace_channel_orders')) {
            $channelOrder = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $orderSn)
                ->first();
            $pushStatus = $channelOrder?->order_status;
        }

        $orderRow = $body['response']['order_list'][0] ?? null;
        if (is_array($orderRow) && filled($orderRow['order_status'] ?? null)) {
            $pushStatus = (string) $orderRow['order_status'];
        }

        $this->shopeeShadowRecorder->recordFromApiDetailResponse(
            $shopId,
            $orderSn,
            $pushStatus,
            (int) ($shadow?->last_push_code ?? 3),
            $body,
        );
    }
}