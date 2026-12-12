<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Http\Client\Response;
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
        private ShopeeShippingParameterSnapshot $shippingParameterSnapshot,
        private \App\Services\Shopee\ShopeeShipOrderPayloadBuilder $shipOrderPayloadBuilder,
    ) {}

    /**
     * On-demand Shopee logistics get_shipping_parameter (courier pickup address_list — not product_location_id).
     *
     * @return array{ok: bool, fetched_at: string|null, source: string, body: mixed, query: array<string, string>, aria_ship_order_preview: mixed, error?: string}
     */
    public function shopeeShippingParameterJson(
        string $orderSn,
        ?string $packageNumber = null,
    ): array {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return $this->shippingParameterFailure('ordersn kosong.', 'validation', []);
        }

        $packageNumber = filled($packageNumber) ? trim((string) $packageNumber) : null;
        if ($packageNumber === '') {
            $packageNumber = null;
        }

        $shopId = $this->resolveShopeeShopId($orderSn);
        $query = ['order_sn' => $orderSn];
        if ($packageNumber !== null) {
            $query['package_number'] = $packageNumber;
        }

        try {
            $response = $this->shopeeApi->shopApiGet(
                '/api/v2/logistics/get_shipping_parameter',
                $query,
                $shopId,
            );
            $body = $this->shopeeApi->decodeShopResponse($response, 'get_shipping_parameter');
        } catch (Throwable $e) {
            return $this->shippingParameterFailure(mb_substr($e->getMessage(), 0, 500), 'get_shipping_parameter', $query);
        }

        $fetchedAt = now()->toIso8601String();

        if ($body === null) {
            return [
                'ok' => false,
                'fetched_at' => $fetchedAt,
                'source' => 'get_shipping_parameter',
                'body' => $this->logisticsResponseBodySnippet($response ?? null),
                'query' => $query,
                'aria_ship_order_preview' => null,
                'error' => 'get_shipping_parameter gagal — cek OAuth, shop_id, atau laravel.log (Shopee logistics API).',
            ];
        }

        $pickupHints = $this->pickupHintsForShopeeOrderSn($orderSn, (int) ($shopId ?? 0));
        $shipBody = $this->shipOrderPayloadBuilder->fromShippingParameter(
            $orderSn,
            $packageNumber,
            $body,
            $shopId > 0 ? $shopId : null,
            $pickupHints,
        );
        $ariaPreview = is_array($shipBody)
            ? array_merge($shipBody, [
                '_aria_note' => 'Aria memilih pickup address_id dari fulfilment order + get_warehouse_filter_config (bukan address_list[0] buta).',
            ])
            : $this->ariaShipOrderPreviewFromParameter($orderSn, $packageNumber, $body);
        $this->shippingParameterSnapshot->persistForShopeeOrder(
            $orderSn,
            $packageNumber,
            $query,
            $body,
            $shipBody,
            'order_detail_api',
        );

        return [
            'ok' => true,
            'fetched_at' => $fetchedAt,
            'source' => 'get_shipping_parameter',
            'body' => $body,
            'query' => $query,
            'aria_ship_order_preview' => $ariaPreview,
        ];
    }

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

    private function pickupHintsForShopeeOrderSn(string $orderSn, int $shopId): ?\App\Services\Shopee\ShopeeShipOrderPickupHints
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return null;
        }

        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return null;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderSn)
            ->orderByDesc('last_event_at')
            ->first();

        if ($order === null) {
            return null;
        }

        return \App\Services\Shopee\ShopeeShipOrderPickupHints::fromChannelOrder($order, $shopId);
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
    /**
     * Mirrors ShopeeShippingDocumentService::buildShipOrderBody (first pickup address / dropoff branch only).
     *
     * @param  array<string, mixed>  $parameters  Decoded get_shipping_parameter body
     * @return array<string, mixed>|null
     */
    private function ariaShipOrderPreviewFromParameter(
        string $orderSn,
        ?string $packageNumber,
        array $parameters,
    ): ?array {
        $response = $parameters['response'] ?? [];
        if (! is_array($response)) {
            return null;
        }

        $infoNeeded = $response['info_needed'] ?? [];
        if (! is_array($infoNeeded)) {
            return null;
        }

        $body = ['order_sn' => $orderSn];
        if ($packageNumber !== null && $packageNumber !== '') {
            $body['package_number'] = $packageNumber;
        }

        $pickupFields = $infoNeeded['pickup'] ?? null;
        if (is_array($pickupFields) && $pickupFields !== []) {
            $pickup = $response['pickup'] ?? [];
            if (! is_array($pickup)) {
                return null;
            }
            $addressList = $pickup['address_list'] ?? [];
            if (! is_array($addressList) || $addressList === []) {
                return null;
            }
            $address = $addressList[0];
            if (! is_array($address)) {
                return null;
            }
            $addressId = $address['address_id'] ?? null;
            $pickupTimeId = null;
            $timeSlots = $address['time_slot_list'] ?? [];
            if (is_array($timeSlots) && $timeSlots !== [] && is_array($timeSlots[0])) {
                $pickupTimeId = $timeSlots[0]['pickup_time_id'] ?? null;
            }
            if ($addressId === null || $pickupTimeId === null) {
                return null;
            }

            $body['pickup'] = [
                'address_id' => (int) $addressId,
                'pickup_time_id' => (string) $pickupTimeId,
            ];
            $body['_aria_note'] = 'Aria Minta AWB memakai address_list[0] — bukan product_location_id fulfilment.';

            return $body;
        }

        if (array_key_exists('dropoff', $infoNeeded)) {
            $dropoff = new \stdClass;
            $dropoffFields = $infoNeeded['dropoff'];
            if (is_array($dropoffFields) && in_array('branch_id', $dropoffFields, true)) {
                $branches = $response['dropoff']['branch_list'] ?? [];
                if (is_array($branches) && $branches !== [] && is_array($branches[0])) {
                    $branchId = $branches[0]['branch_id'] ?? null;
                    if ($branchId !== null) {
                        $dropoff = ['branch_id' => (int) $branchId];
                    }
                }
            }

            $body['dropoff'] = $dropoff;

            return $body;
        }

        return null;
    }

    /**
     * @param  array<string, string>  $query
     * @return array{ok: false, fetched_at: null, source: string, body: null, query: array<string, string>, aria_ship_order_preview: null, error: string}
     */
    private function shippingParameterFailure(string $message, string $source, array $query): array
    {
        return [
            'ok' => false,
            'fetched_at' => null,
            'source' => $source,
            'body' => null,
            'query' => $query,
            'aria_ship_order_preview' => null,
            'error' => $message,
        ];
    }

    private function logisticsResponseBodySnippet(?Response $response): mixed
    {
        if ($response === null || ! $response->successful()) {
            return null;
        }

        $decoded = json_decode($response->body(), true);

        return is_array($decoded) ? $decoded : mb_substr($response->body(), 0, 4000);
    }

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