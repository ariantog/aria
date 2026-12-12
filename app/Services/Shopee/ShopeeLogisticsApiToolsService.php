<?php

namespace App\Services\Shopee;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\ShopeeShippingParameterSnapshot;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Maintainer Shopee logistics v2 API presets (read-only in Aria DB; calls Shopee Open API).
 */
class ShopeeLogisticsApiToolsService
{
    public const PRESET_GET_SHIPPING_PARAMETER = 'get_shipping_parameter';

    public const PRESET_GET_TRACKING_NUMBER = 'get_tracking_number';

    public const PRESET_GET_SHIPPING_DOCUMENT_PARAMETER = 'get_shipping_document_parameter';

    public const PRESET_GET_SHIPPING_DOCUMENT_RESULT = 'get_shipping_document_result';

    public const PRESET_CREATE_SHIPPING_DOCUMENT = 'create_shipping_document';

    public const PRESET_DOWNLOAD_SHIPPING_DOCUMENT = 'download_shipping_document';

    /** @var list<string> */
    public const SAFE_PRESETS = [
        self::PRESET_GET_SHIPPING_PARAMETER,
        self::PRESET_GET_TRACKING_NUMBER,
        self::PRESET_GET_SHIPPING_DOCUMENT_PARAMETER,
        self::PRESET_GET_SHIPPING_DOCUMENT_RESULT,
        self::PRESET_CREATE_SHIPPING_DOCUMENT,
        self::PRESET_DOWNLOAD_SHIPPING_DOCUMENT,
    ];

    private const PATH_BY_PRESET = [
        self::PRESET_GET_SHIPPING_PARAMETER => '/api/v2/logistics/get_shipping_parameter',
        self::PRESET_GET_TRACKING_NUMBER => '/api/v2/logistics/get_tracking_number',
        self::PRESET_GET_SHIPPING_DOCUMENT_PARAMETER => '/api/v2/logistics/get_shipping_document_parameter',
        self::PRESET_GET_SHIPPING_DOCUMENT_RESULT => '/api/v2/logistics/get_shipping_document_result',
        self::PRESET_CREATE_SHIPPING_DOCUMENT => '/api/v2/logistics/create_shipping_document',
        self::PRESET_DOWNLOAD_SHIPPING_DOCUMENT => '/api/v2/logistics/download_shipping_document',
    ];

    public function __construct(
        private ShopeeAdminOpenApiService $shopeeApi,
        private ShopeeShippingDocumentTypeResolver $documentTypeResolver,
        private ShopeeShippingParameterSnapshot $shippingParameterSnapshot,
        private ShopeeShipOrderPayloadBuilder $shipOrderPayloadBuilder,
    ) {}

    /**
     * @return array<string, string> preset key => human label
     */
    public function presetLabels(): array
    {
        return [
            self::PRESET_GET_SHIPPING_PARAMETER => 'GET get_shipping_parameter',
            self::PRESET_GET_TRACKING_NUMBER => 'GET get_tracking_number',
            self::PRESET_GET_SHIPPING_DOCUMENT_PARAMETER => 'POST get_shipping_document_parameter',
            self::PRESET_GET_SHIPPING_DOCUMENT_RESULT => 'POST get_shipping_document_result',
            self::PRESET_CREATE_SHIPPING_DOCUMENT => 'POST create_shipping_document (Shopee task — no Aria DB write)',
            self::PRESET_DOWNLOAD_SHIPPING_DOCUMENT => 'POST download_shipping_document',
        ];
    }

    public function presetIsAllowed(string $preset): bool
    {
        return in_array($preset, self::SAFE_PRESETS, true);
    }

    /**
     * @return array{
     *     ok: bool,
     *     fetched_at: string|null,
     *     preset: string,
     *     shop_id: int|null,
     *     shop_id_source: string,
     *     http_status: int|null,
     *     query: array<string, string>|null,
     *     body_sent: array<string, mixed>|null,
     *     body: mixed,
     *     download_token: string|null,
     *     error: string|null,
     * }
     */
    public function invoke(
        string $preset,
        string $orderSn,
        ?int $shopId = null,
        ?string $packageNumber = null,
    ): array {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return $this->failure('order_sn wajib diisi.', $preset, null, null, null);
        }

        if (! $this->presetIsAllowed($preset)) {
            return $this->failure('Preset endpoint tidak dikenal.', $preset, null, null, null);
        }

        $packageNumber = filled($packageNumber) ? trim((string) $packageNumber) : null;
        if ($packageNumber === '') {
            $packageNumber = null;
        }

        $shopSource = 'request';
        if ($shopId === null || $shopId <= 0) {
            $resolved = $this->resolveShopeeShopId($orderSn);
            $shopId = $resolved;
            $shopSource = $resolved !== null ? 'shadow_or_channel_order' : 'oauth_primary_fallback';
        }

        $query = null;
        $bodySent = null;

        try {
            if (in_array($preset, [self::PRESET_GET_SHIPPING_PARAMETER, self::PRESET_GET_TRACKING_NUMBER], true)) {
                $query = ['order_sn' => $orderSn];
                if ($packageNumber !== null) {
                    $query['package_number'] = $packageNumber;
                }
                $response = $this->shopeeApi->shopApiGet(self::PATH_BY_PRESET[$preset], $query, $shopId);
            } else {
                $bodySent = $this->buildPostBody($preset, $orderSn, $packageNumber);
                $response = $this->shopeeApi->shopApiPost(self::PATH_BY_PRESET[$preset], $bodySent, $shopId);
            }
        } catch (Throwable $e) {
            return $this->failure(mb_substr($e->getMessage(), 0, 500), $preset, $shopId, $query, $bodySent);
        }

        $fetchedAt = now()->toIso8601String();
        $httpStatus = $response->status();
        [$body, $downloadToken] = $this->bodyFromResponse($preset, $response);

        $ok = $this->responseLooksSuccessful($response, $body);

        $error = null;
        if (! $ok) {
            $error = $this->summarizeError($response, $body);
        }

        if (
            $preset === self::PRESET_GET_SHIPPING_PARAMETER
            && $ok
            && is_array($query)
        ) {
            $decoded = $this->shopeeApi->decodeShopResponse($response, 'get_shipping_parameter');
            if ($decoded !== null) {
                $pickupHints = $this->pickupHintsForOrderSn($orderSn, (int) ($shopId ?? 0));
                $shipBody = $this->shipOrderPayloadBuilder->fromShippingParameter(
                    $orderSn,
                    $packageNumber,
                    $decoded,
                    $shopId > 0 ? $shopId : null,
                    $pickupHints,
                );
                $this->shippingParameterSnapshot->persistForShopeeOrder(
                    $orderSn,
                    $packageNumber,
                    $query,
                    $decoded,
                    $shipBody,
                    'logistics_tools',
                );
            }
        }

        return [
            'ok' => $ok,
            'fetched_at' => $fetchedAt,
            'preset' => $preset,
            'shop_id' => $shopId > 0 ? $shopId : null,
            'shop_id_source' => $shopSource,
            'http_status' => $httpStatus,
            'query' => $query,
            'body_sent' => $bodySent,
            'body' => $body,
            'download_token' => $downloadToken,
            'error' => $error,
        ];
    }

    public function consumeDownloadToken(string $token, int $userId): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $key = $this->downloadCacheKey($token);
        /** @var array{user_id: int, filename: string, content_type: string, binary: string}|null $payload */
        $payload = Cache::get($key);

        if (! is_array($payload) || (int) ($payload['user_id'] ?? 0) !== $userId) {
            return null;
        }

        Cache::forget($key);

        return $payload;
    }

    /**
     * @return array{0: mixed, 1: string|null}
     */
    private function bodyFromResponse(string $preset, Response $response): array
    {
        if ($preset === self::PRESET_DOWNLOAD_SHIPPING_DOCUMENT) {
            $contentType = strtolower((string) $response->header('Content-Type'));
            if (! str_contains($contentType, 'json')) {
                $binary = $response->body();
                if ($binary === '') {
                    return [['_aria_binary' => true, 'byte_length' => 0], null];
                }

                $token = Str::random(40);
                Cache::put($this->downloadCacheKey($token), [
                    'user_id' => 0,
                    'filename' => 'shopee-awb-'.now()->format('Ymd-His').'.pdf',
                    'content_type' => $contentType !== '' ? $contentType : 'application/pdf',
                    'binary' => $binary,
                ], now()->addMinutes(10));

                return [
                    [
                        '_aria_binary' => true,
                        'byte_length' => strlen($binary),
                        'content_type' => $contentType !== '' ? $contentType : 'application/pdf',
                        'magic' => str_starts_with($binary, '%PDF') ? '%PDF' : bin2hex(substr($binary, 0, 4)),
                        'preview_hex' => bin2hex(substr($binary, 0, 32)),
                    ],
                    $token,
                ];
            }
        }

        $json = $response->json();
        if (is_array($json)) {
            return [$json, null];
        }

        $snippet = mb_substr($response->body(), 0, 8000);

        return [$snippet === '' ? null : ['_raw' => $snippet], null];
    }

    public function bindDownloadTokenToUser(string $token, int $userId): void
    {
        $key = $this->downloadCacheKey($token);
        /** @var array<string, mixed>|null $payload */
        $payload = Cache::get($key);
        if (! is_array($payload)) {
            return;
        }
        $payload['user_id'] = $userId;
        Cache::put($key, $payload, now()->addMinutes(10));
    }

    private function downloadCacheKey(string $token): string
    {
        return 'omnichannel:shopee-logistics-download:'.$token;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPostBody(string $preset, string $orderSn, ?string $packageNumber): array
    {
        $orderRow = ['order_sn' => $orderSn];
        if ($packageNumber !== null) {
            $orderRow['package_number'] = $packageNumber;
        }

        if ($preset === self::PRESET_GET_SHIPPING_DOCUMENT_PARAMETER) {
            return ['order_list' => [$orderRow]];
        }

        $docType = $this->documentTypeResolver->defaultType();

        if ($preset === self::PRESET_GET_SHIPPING_DOCUMENT_RESULT) {
            return [
                'order_list' => [
                    array_merge($orderRow, ['shipping_document_type' => $docType]),
                ],
            ];
        }

        if ($preset === self::PRESET_CREATE_SHIPPING_DOCUMENT) {
            return [
                'order_list' => [
                    array_merge($orderRow, [
                        'shipping_document_type' => $docType,
                    ]),
                ],
            ];
        }

        if ($preset === self::PRESET_DOWNLOAD_SHIPPING_DOCUMENT) {
            return [
                'shipping_document_type' => $docType,
                'order_list' => [$orderRow],
            ];
        }

        return ['order_list' => [$orderRow]];
    }

    private function responseLooksSuccessful(Response $response, mixed $body): bool
    {
        if (! $response->successful()) {
            return false;
        }

        if (is_array($body) && isset($body['_aria_binary'])) {
            return ((int) ($body['byte_length'] ?? 0)) > 0;
        }

        if (! is_array($body)) {
            return false;
        }

        $error = trim((string) ($body['error'] ?? ''));
        if ($error === '') {
            return true;
        }

        if ($error === 'common.batch_api_all_failed') {
            $list = $body['response']['result_list'] ?? null;

            return is_array($list) && $list !== [];
        }

        return false;
    }

    private function summarizeError(Response $response, mixed $body): string
    {
        if (is_array($body)) {
            $error = trim((string) ($body['error'] ?? ''));
            $message = trim((string) ($body['message'] ?? ''));
            if ($error !== '' || $message !== '') {
                $detail = $message !== '' ? "{$error} — {$message}" : $error;
                $requestId = trim((string) ($body['request_id'] ?? ''));
                if ($requestId !== '') {
                    $detail .= " (request_id: {$requestId})";
                }

                return $detail !== '' ? $detail : 'Shopee API error.';
            }
        }

        if (! $response->successful()) {
            return 'HTTP '.$response->status().' — '.mb_substr($response->body(), 0, 400);
        }

        return 'Shopee response tidak OK — cek body JSON.';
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
     * @param  array<string, string>|null  $query
     * @param  array<string, mixed>|null  $bodySent
     * @return array{
     *     ok: false,
     *     fetched_at: null,
     *     preset: string,
     *     shop_id: int|null,
     *     shop_id_source: string,
     *     http_status: null,
     *     query: array<string, string>|null,
     *     body_sent: array<string, mixed>|null,
     *     body: null,
     *     download_token: null,
     *     error: string,
     * }
     */
    private function pickupHintsForOrderSn(string $orderSn, int $shopId): ?ShopeeShipOrderPickupHints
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

        return ShopeeShipOrderPickupHints::fromChannelOrder($order, $shopId);
    }

    private function failure(
        string $message,
        string $preset,
        ?int $shopId,
        ?array $query,
        ?array $bodySent,
    ): array {
        return [
            'ok' => false,
            'fetched_at' => null,
            'preset' => $preset,
            'shop_id' => $shopId !== null && $shopId > 0 ? $shopId : null,
            'shop_id_source' => 'n/a',
            'http_status' => null,
            'query' => $query,
            'body_sent' => $bodySent,
            'body' => null,
            'download_token' => null,
            'error' => $message,
        ];
    }
}