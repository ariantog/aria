<?php

namespace App\Services\TikTokShop;

use App\Models\MarketplaceWarehouseSync;
use App\Models\TiktokShopSync;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only TikTok Shop Order Open API (Get Order Detail).
 */
class TikTokShopOpenApiService
{
    /** Key added to a Get Package Shipping Document answer: the document_type TikTok returned a doc_url for. */
    public const SHIPPING_DOCUMENT_TYPE_KEY = 'aria_document_type';

    /** TikTok's own label with the item list (Seller Center "Label pengiriman + Daftar pengemasan"). */
    public const SHIPPING_DOCUMENT_TYPE_LABEL_AND_PACKING_SLIP = 'SHIPPING_LABEL_AND_PACKING_SLIP';

    /** @var array{http_status: int|null, code: int|string|null, message: string|null, path: string}|null */
    private ?array $lastOpenApiError = null;

    private ?int $lastHttpStatus = null;

    public function __construct(
        protected TikTokShopOAuthService $oauthService,
    ) {}

    /**
     * Last failure from {@see liveSignedGet()} (HTTP status, API code, message, path).
     *
     * @return array{http_status: int|null, code: int|string|null, message: string|null, path: string}|null
     */
    public function getLastOpenApiError(): ?array
    {
        return $this->lastOpenApiError;
    }

    public function getLastHttpStatus(): int
    {
        return (int) ($this->lastHttpStatus ?? 0);
    }

    public function isMock(): bool
    {
        return (string) config('tiktok_shop.driver', 'mock') !== 'live';
    }

    /**
     * @return array<string, mixed>|null Decoded API JSON on success.
     */
    public function getOrderDetail(
        string $orderId,
        ?string $shopCipher = null,
        ?string $shopRef = null,
        ?int $ariaWarehouseId = null,
    ): ?array {
        $orderId = trim($orderId);
        if ($orderId === '') {
            return null;
        }

        if ($this->isMock()) {
            return $this->mockOrderDetail($orderId);
        }

        $cipher = $this->resolveShopCipherForOrderDetail($shopCipher, $shopRef, $ariaWarehouseId);

        return $this->liveOrderDetail($orderId, $cipher);
    }

    /**
     * One page of the shop's own order list (Get Order List: POST /order/{version}/orders/search), oldest
     * first. TikTok Shop and Tokopedia orders of the shop come in the same list. Read-only.
     *
     * @param  array<string, mixed>  $filters  Body filters: create_time_ge, create_time_lt, update_time_ge,
     *                                         update_time_lt (unix seconds), order_status.
     * @return array<string, mixed>|null Decoded API JSON (`data.orders`, `data.next_page_token`), null when
     *                                   TikTok did not answer ({@see getLastOpenApiError()}).
     */
    public function searchOrders(string $shopCipher, array $filters, int $pageSize = 50, ?string $pageToken = null): ?array
    {
        if ($this->isMock()) {
            return ['code' => 0, 'data' => ['orders' => [], 'total_count' => 0]];
        }

        $shopCipher = trim($shopCipher);
        if ($shopCipher === '') {
            return null;
        }

        $query = [
            'shop_cipher' => $shopCipher,
            'page_size' => (string) max(1, min(100, $pageSize)),
            'sort_field' => 'create_time',
            'sort_order' => 'ASC',
        ];
        if (filled($pageToken)) {
            $query['page_token'] = (string) $pageToken;
        }

        $version = (string) config('tiktok_shop.order_search_api_version', '202309');

        return $this->liveSignedPost('/order/'.$version.'/orders/search', $query, $filters);
    }

    /**
     * @return array<string, mixed>|null First order object from Get Order Detail JSON.
     */
    public function extractFirstOrder(?array $response): ?array
    {
        if ($response === null) {
            return null;
        }

        $orders = $response['data']['orders'] ?? null;
        if (! is_array($orders) || $orders === []) {
            $orders = $response['data']['order_list'] ?? null;
        }
        if (! is_array($orders) || $orders === []) {
            $single = $response['data']['order'] ?? null;

            return is_array($single) ? $single : null;
        }

        $first = $orders[0] ?? null;

        return is_array($first) ? $first : null;
    }

    /**
     * Safe display fields for omnichannel order detail (no PII dump).
     *
     * @return array<string, mixed>
     */
    public function buildDisplaySnippet(?array $response): array
    {
        $order = $this->extractFirstOrder($response);
        if ($order === null) {
            return [];
        }

        $snippet = [];

        foreach (['status', 'order_status'] as $key) {
            if (filled($order[$key] ?? null)) {
                $snippet['status'] = (string) $order[$key];
                break;
            }
        }

        if (filled($order['commerce_platform'] ?? null)) {
            $snippet['commerce_platform'] = strtoupper((string) $order['commerce_platform']);
        }

        foreach (['payment_method', 'payment_method_name'] as $key) {
            if (filled($order[$key] ?? null)) {
                $snippet['payment_method'] = (string) $order[$key];
                break;
            }
        }

        $totalBags = [$order];
        if (is_array($order['payment'] ?? null)) {
            $totalBags[] = $order['payment'];
        }
        foreach ($totalBags as $bag) {
            foreach (['total_amount', 'payment_total_amount', 'order_amount', 'sub_total'] as $key) {
                if (isset($bag[$key]) && $bag[$key] !== '' && $bag[$key] !== null) {
                    $snippet['total_amount'] = $bag[$key];
                    break 2;
                }
            }
        }

        if (filled($order['currency'] ?? null)) {
            $snippet['currency'] = (string) $order['currency'];
        }

        $trackingNumbers = app(\App\Services\Marketplace\OmnichannelMarketplaceTrackingExtractor::class)
            ->extractAll(\App\Services\Marketplace\MarketplaceWebhookRecorder::CHANNEL_TIKTOK, is_array($response) ? $response : []);
        if ($trackingNumbers !== []) {
            $snippet['tracking_number'] = $trackingNumbers[0];
            if (count($trackingNumbers) > 1) {
                $snippet['tracking_numbers'] = $trackingNumbers;
            }
        }

        return $snippet;
    }

    /**
     * Compact JSON-safe subset for optional UI expand (strips buyer/shipping PII keys).
     *
     * @return array<string, mixed>|null
     */
    public function redactDetailForDisplay(?array $response): ?array
    {
        if ($response === null) {
            return null;
        }

        $order = $this->extractFirstOrder($response);
        if ($order === null) {
            return [
                'code' => $response['code'] ?? null,
                'message' => $response['message'] ?? null,
            ];
        }

        $stripKeys = [
            'buyer_email', 'buyer_message', 'recipient_address', 'shipping_address',
            'full_address', 'phone_number', 'buyer_phone', 'name', 'buyer_name',
        ];

        $redactedOrder = $order;
        foreach ($stripKeys as $key) {
            unset($redactedOrder[$key]);
        }

        if (isset($redactedOrder['line_items']) && is_array($redactedOrder['line_items'])) {
            $redactedOrder['line_items'] = array_map(function ($line) {
                if (! is_array($line)) {
                    return $line;
                }
                foreach (['product_image', 'product_name', 'sku_image'] as $drop) {
                    unset($line[$drop]);
                }

                return $line;
            }, $redactedOrder['line_items']);
        }

        return [
            'code' => $response['code'] ?? null,
            'order' => $redactedOrder,
        ];
    }

    public function liveAccessTokenAvailable(): bool
    {
        if ($this->isMock()) {
            return true;
        }

        return filled($this->oauthService->getAccessToken());
    }

    public function partnerListReady(): bool
    {
        if ($this->isMock()) {
            return true;
        }

        $appKey = (string) config('tiktok_shop.app_key', '');
        $appSecret = (string) config('tiktok_shop.app_secret', '');

        return $appKey !== '' && $appSecret !== '' && $this->liveAccessTokenAvailable();
    }

    /**
     * Authorized shops for the seller token (Partner GET /authorization/{version}/shops).
     *
     * @return list<array{id: string, cipher: string, name: string}>
     */
    public function listAuthorizedShops(): array
    {
        if ($this->isMock()) {
            return $this->mockAuthorizedShops();
        }

        $version = (string) config('tiktok_shop.api_version', '202309');
        $json = $this->liveSignedGet('/authorization/'.$version.'/shops', []);

        return $this->normalizeAuthorizedShops($json);
    }

    /**
     * Seller warehouses for a shop cipher (read-only helper for mapping UI).
     *
     * @return list<array{id: string, name: string, type: string, effect_status: string}>
     */
    public function listSellerWarehouses(?string $shopCipher): array
    {
        $shopCipher = trim((string) $shopCipher);
        if ($shopCipher === '') {
            return [];
        }

        if ($this->isMock()) {
            return $this->mockSellerWarehouses($shopCipher);
        }

        $version = (string) config('tiktok_shop.api_version', '202309');
        $json = $this->liveSignedGet('/logistics/'.$version.'/warehouses', [
            'shop_cipher' => $shopCipher,
        ]);

        return $this->normalizeSellerWarehouses($json);
    }

    /**
     * @return array<string, list<array{id: string, name: string, type: string, effect_status: string}>>
     */
    public function listSellerWarehousesByShopCipher(array $shops): array
    {
        $map = [];
        foreach ($shops as $shop) {
            $cipher = trim((string) ($shop['cipher'] ?? ''));
            if ($cipher === '') {
                continue;
            }
            $map[$cipher] = $this->listSellerWarehouses($cipher);
        }

        return $map;
    }

    public function liveCredentialsReady(?string $shopCipher = null, ?string $shopRef = null): bool
    {
        $appKey = (string) config('tiktok_shop.app_key', '');
        $appSecret = (string) config('tiktok_shop.app_secret', '');
        $accessToken = (string) ($this->oauthService->getAccessToken() ?? '');
        $cipher = $this->resolveShopCipherForOrderDetail($shopCipher, $shopRef) ?? '';

        return $appKey !== '' && $appSecret !== '' && $accessToken !== '' && $cipher !== '';
    }

    /**
     * Resolve TikTok shop_cipher for order detail and post-sell flows.
     *
     * Priority: explicit cipher → marketplace_warehouse_syncs → tiktok_shop_syncs → authorized shops API → config.
     */
    public function resolveShopCipherForOrderDetail(
        ?string $shopCipher,
        ?string $shopRef,
        ?int $ariaWarehouseId = null,
    ): ?string {
        $cipher = filled($shopCipher) ? trim((string) $shopCipher) : '';
        if ($cipher !== '') {
            return $cipher;
        }

        $shopRef = filled($shopRef) ? trim((string) $shopRef) : '';
        if ($shopRef === '') {
            $fallback = trim((string) config('tiktok_shop.shop_cipher', ''));

            return $fallback !== '' ? $fallback : null;
        }

        $fromMarketplace = $this->resolveShopCipherFromMarketplaceWarehouseSyncs($shopRef, $ariaWarehouseId);
        if ($fromMarketplace !== null && $fromMarketplace !== '') {
            return $fromMarketplace;
        }

        if (Schema::hasTable('tiktok_shop_syncs')) {
            $fromSync = TiktokShopSync::query()->where('shop_ref', $shopRef)->value('shop_cipher');
            if (filled($fromSync)) {
                return trim((string) $fromSync);
            }
        }

        if ($this->partnerListReady()) {
            foreach ($this->listAuthorizedShops() as $shop) {
                $id = trim((string) ($shop['id'] ?? ''));
                $shopCipherFromApi = trim((string) ($shop['cipher'] ?? ''));
                if ($id === $shopRef && $shopCipherFromApi !== '') {
                    return $shopCipherFromApi;
                }
            }
        }

        $fallback = trim((string) config('tiktok_shop.shop_cipher', ''));

        return $fallback !== '' ? $fallback : null;
    }

    protected function resolveShopCipherFromMarketplaceWarehouseSyncs(string $shopRef, ?int $ariaWarehouseId = null): ?string
    {
        if ($shopRef === '' || ! Schema::hasTable('marketplace_warehouse_syncs')) {
            return null;
        }

        $rows = MarketplaceWarehouseSync::query()
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_TIKTOK)
            ->where('shop_ref', $shopRef)
            ->get()
            ->filter(fn (MarketplaceWarehouseSync $row) => filled(trim((string) ($row->shop_cipher ?? ''))));

        if ($rows->isEmpty()) {
            return null;
        }

        $ariaWarehouseId = $ariaWarehouseId !== null && $ariaWarehouseId > 0 ? $ariaWarehouseId : null;

        if ($ariaWarehouseId !== null) {
            $match = $rows->first(fn (MarketplaceWarehouseSync $row) => (int) $row->warehouse_id === $ariaWarehouseId);
            if ($match !== null) {
                return trim((string) $match->shop_cipher);
            }
        }

        $withWarehouse = $rows->filter(fn (MarketplaceWarehouseSync $row) => (int) $row->warehouse_id > 0);
        if ($withWarehouse->isNotEmpty()) {
            return trim((string) $withWarehouse->first()->shop_cipher);
        }

        return trim((string) $rows->first()->shop_cipher);
    }

    /**
     * Search activated products by seller SKU codes (Partner Product API).
     *
     * @param  list<string>  $sellerSkus  Max 10 per request (caller may chunk).
     * @return list<array<string, mixed>>
     */
    /**
     * Update SKU warehouse listing quantity (Partner Product API).
     *
     * POST /product/{version}/products/{product_id}/inventory/update
     *
     * @return array{ok: bool, http_status: int, snippet: ?string, error: ?string}
     */
    public function updateProductInventory(
        string $shopCipher,
        string $productId,
        string $skuId,
        string $warehouseId,
        int $quantity,
    ): array {
        $shopCipher = trim($shopCipher);
        $productId = trim($productId);
        $skuId = trim($skuId);
        $warehouseId = trim($warehouseId);
        $quantity = max(0, min(99999, $quantity));

        if ($shopCipher === '' || $productId === '' || $skuId === '' || $warehouseId === '') {
            return [
                'ok' => false,
                'http_status' => 0,
                'snippet' => null,
                'error' => 'Parameter TikTok inventory tidak lengkap (shop_cipher / product / sku / warehouse).',
            ];
        }

        if ($this->isMock()) {
            return [
                'ok' => true,
                'http_status' => 200,
                'snippet' => json_encode(['code' => 0, 'message' => 'Success'], JSON_UNESCAPED_SLASHES),
                'error' => null,
            ];
        }

        $versionsToTry = $this->inventoryApiVersionsToTry();
        $lastFailure = null;

        foreach ($versionsToTry as $attemptIndex => $version) {
            $attempt = $this->postProductInventoryUpdate(
                $version,
                $shopCipher,
                $productId,
                $skuId,
                $warehouseId,
                $quantity,
            );

            if ($attempt['ok']) {
                if ($attemptIndex > 0) {
                    Log::info('TikTok Shop inventory update succeeded after API version fallback', [
                        'version' => $version,
                        'product_id' => $productId,
                        'sku_id' => $skuId,
                    ]);
                }

                return $attempt;
            }

            $lastFailure = $attempt;

            if ($attemptIndex === 0 && $this->openApiErrorIndicatesInvalidInventoryVersion($attempt['error'] ?? null)) {
                Log::warning('TikTok Shop inventory update invalid API version, retrying fallbacks', [
                    'version' => $version,
                    'product_id' => $productId,
                    'error' => $attempt['error'] ?? null,
                ]);

                continue;
            }

            break;
        }

        return $lastFailure ?? [
            'ok' => false,
            'http_status' => 0,
            'snippet' => null,
            'error' => 'Update inventory gagal',
        ];
    }

    /**
     * @return list<string>
     */
    protected function inventoryApiVersionsToTry(): array
    {
        $primary = (string) config('tiktok_shop.inventory_api_version', config('tiktok_shop.api_version', '202309'));

        return array_values(array_unique(array_merge([$primary], ['202309', '202502'])));
    }

    /**
     * @return array{ok: bool, http_status: int, snippet: ?string, error: ?string}
     */
    protected function postProductInventoryUpdate(
        string $version,
        string $shopCipher,
        string $productId,
        string $skuId,
        string $warehouseId,
        int $quantity,
    ): array {
        $path = '/product/'.$version.'/products/'.$productId.'/inventory/update';

        $inventoryEntry = ['quantity' => $quantity];
        if ($warehouseId !== '') {
            $inventoryEntry['warehouse_id'] = $warehouseId;
        }

        $body = [
            'skus' => [
                [
                    'id' => $skuId,
                    'inventory' => [$inventoryEntry],
                ],
            ],
        ];

        $json = $this->liveSignedPost($path, ['shop_cipher' => $shopCipher], $body);
        $httpStatus = $this->getLastHttpStatus() ?? 0;
        $snippet = $json !== null
            ? mb_substr(json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', 0, 500)
            : null;

        if ($json === null) {
            $err = $this->lastOpenApiError;
            $message = is_array($err) ? (string) ($err['message'] ?? 'Update inventory gagal') : 'Update inventory gagal';

            return [
                'ok' => false,
                'http_status' => $httpStatus,
                'snippet' => $snippet,
                'error' => $message,
            ];
        }

        $dataErrors = $json['data']['errors'] ?? [];
        if (is_array($dataErrors) && $dataErrors !== []) {
            $first = $dataErrors[0];
            $message = is_array($first)
                ? (string) ($first['message'] ?? $first['detail'] ?? 'SKU/warehouse inventory error')
                : 'SKU/warehouse inventory error';

            return [
                'ok' => false,
                'http_status' => $httpStatus,
                'snippet' => $snippet,
                'error' => $message,
            ];
        }

        return [
            'ok' => true,
            'http_status' => $httpStatus > 0 ? $httpStatus : 200,
            'snippet' => $snippet,
            'error' => null,
        ];
    }

    protected function openApiErrorIndicatesInvalidInventoryVersion(?string $message): bool
    {
        if ($message === null || $message === '') {
            return false;
        }

        $normalized = strtolower($message);

        return str_contains($normalized, 'invalid api version')
            || str_contains($normalized, "'version' query parameter is invalid");
    }

    public function searchProductsBySellerSkus(string $shopCipher, array $sellerSkus, int $pageSize = 50): array
    {
        $shopCipher = trim($shopCipher);
        $sellerSkus = array_values(array_filter(array_map(
            fn ($sku) => trim((string) $sku),
            $sellerSkus,
        )));

        if ($shopCipher === '' || $sellerSkus === []) {
            return [];
        }

        if ($this->isMock()) {
            return $this->mockSearchProducts($sellerSkus);
        }

        $version = (string) config('tiktok_shop.product_api_version', config('tiktok_shop.api_version', '202309'));
        $path = '/product/'.$version.'/products/search';
        $body = [
            'status' => 'ACTIVATE',
            'seller_skus' => array_slice($sellerSkus, 0, 10),
        ];

        $json = $this->liveSignedPost($path, [
            'shop_cipher' => $shopCipher,
            'page_size' => (string) max(1, min(100, $pageSize)),
        ], $body);

        if ($json === null) {
            return [];
        }

        $products = $json['data']['products'] ?? $json['data']['product_list'] ?? [];

        return is_array($products) ? array_values(array_filter($products, 'is_array')) : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function extractCommercePlatform(?array $response): ?string
    {
        if ($response === null) {
            return null;
        }

        $orders = $response['data']['orders'] ?? null;
        if (! is_array($orders) || $orders === []) {
            $single = $response['data']['order'] ?? null;
            $orders = is_array($single) ? [$single] : [];
        }

        $first = $orders[0] ?? null;
        if (! is_array($first)) {
            return null;
        }

        $platform = $first['commerce_platform'] ?? null;
        if (! filled($platform)) {
            return null;
        }

        return strtoupper((string) $platform);
    }

    /**
     * @return array<string, mixed>
     */
    protected function mockOrderDetail(string $orderId): array
    {
        $platform = str_starts_with(strtoupper($orderId), 'TOKO-') ? 'TOKOPEDIA' : 'TIKTOK_SHOP';

        $order = [
            'id' => $orderId,
            'commerce_platform' => $platform,
        ];

        if (str_starts_with(strtoupper($orderId), 'AWB-') || str_starts_with(strtoupper($orderId), 'TOKO-AWB-')) {
            $order['packages'] = [
                ['id' => 'PKG-'.$orderId],
            ];
        }

        if (str_starts_with(strtoupper($orderId), 'WH-ENRICH-')) {
            $order['warehouse_id'] = '7392489215199020821';
        }

        if (str_starts_with(strtoupper($orderId), 'ONORDER-')) {
            $order['order_status'] = 'AWAITING_SHIPMENT';
            $order['payment_method_name'] = 'COD';
            $order['total_amount'] = '128000';
            $order['currency'] = 'IDR';
            $order['line_items'] = [
                [
                    'seller_sku' => 'SKU-TTS-ON-1',
                    'product_id' => 'PROD-ONORDER-MOCK',
                    'sku_id' => 'SKU-ONORDER-MOCK',
                    'quantity' => 2,
                ],
            ];
        }

        if (str_starts_with(strtoupper($orderId), 'TOKOPEDIA-DATA-LEVEL-')) {
            return [
                'code' => 0,
                'data' => [
                    'orders' => [array_merge($order, [
                        'order_status' => 'AWAITING_SHIPMENT',
                    ])],
                    'line_items' => [
                        [
                            'seller_sku' => 'ANKLESTRAP-03-BLACK',
                            'sku_id' => '1731317803947230727',
                            'product_id' => '1731162595051210247',
                            'qty' => 1,
                        ],
                    ],
                ],
            ];
        }

        return [
            'code' => 0,
            'data' => [
                'orders' => [$order],
            ],
        ];
    }

    /**
     * Ship a package (TikTok Shipping SEA / arrange before label).
     *
     * POST /fulfillment/{version}/packages/{package_id}/ship
     */
    public function shipPackage(string $shopCipher, string $packageId): array
    {
        $shopCipher = trim($shopCipher);
        $packageId = trim($packageId);
        if ($shopCipher === '' || $packageId === '') {
            throw new \InvalidArgumentException('shop_cipher / package_id wajib.');
        }

        if ($this->isMock()) {
            return ['code' => 0, 'message' => 'Success', 'data' => []];
        }

        $version = (string) config('tiktok_shop.fulfillment_api_version', '202309');
        $path = '/fulfillment/'.$version.'/packages/'.$packageId.'/ship';
        $handover = strtoupper(trim((string) config('tiktok_shop.ship_handover_method', 'PICKUP')));
        $body = [];
        if (in_array($handover, ['PICKUP', 'DROP_OFF'], true)) {
            $body['handover_method'] = $handover;
        }

        $json = $this->liveSignedPost($path, ['shop_cipher' => $shopCipher], $body);
        if ($json === null) {
            $err = $this->lastOpenApiError;
            $message = is_array($err) ? (string) ($err['message'] ?? 'Ship Package gagal') : 'Ship Package gagal';

            throw new \RuntimeException('TikTok Ship Package: '.$message);
        }

        return $json;
    }

    /**
     * Get Package Shipping Document — returns doc_url (valid ~24h).
     *
     * GET /fulfillment/{version}/packages/{package_id}/shipping_documents
     *
     * The answer also carries {@see SHIPPING_DOCUMENT_TYPE_KEY}: the candidate document type that worked.
     *
     * @return array<string, mixed>|null
     */
    public function getPackageShippingDocument(string $shopCipher, string $packageId): ?array
    {
        $shopCipher = trim($shopCipher);
        $packageId = trim($packageId);
        if ($shopCipher === '' || $packageId === '') {
            return null;
        }

        if ($this->isMock()) {
            return [
                'code' => 0,
                'data' => [
                    'doc_url' => 'https://mock.tiktok.local/labels/'.$packageId.'.pdf',
                    'tracking_number' => 'MOCK-'.$packageId,
                ],
            ];
        }

        $version = (string) config('tiktok_shop.fulfillment_api_version', '202309');
        $path = '/fulfillment/'.$version.'/packages/'.$packageId.'/shipping_documents';

        $documentTypes = config('tiktok_shop.shipping_document_type_candidates');
        if (! is_array($documentTypes) || $documentTypes === []) {
            $documentTypes = [(string) config('tiktok_shop.shipping_document_type', 'SHIPPING_LABEL')];
        }

        $size = (string) config('tiktok_shop.shipping_document_size', 'A6');
        $format = (string) config('tiktok_shop.shipping_document_format', 'PDF');

        foreach ($documentTypes as $documentType) {
            $documentType = trim((string) $documentType);
            if ($documentType === '') {
                continue;
            }

            $json = $this->liveSignedGet($path, [
                'shop_cipher' => $shopCipher,
                'document_type' => $documentType,
                'document_size' => $size,
                'document_format' => $format,
            ]);

            if ($json !== null && trim((string) ($json['data']['doc_url'] ?? '')) !== '') {
                // Which candidate TikTok answered: the caller keeps a label + packing slip untouched.
                $json[self::SHIPPING_DOCUMENT_TYPE_KEY] = strtoupper($documentType);

                return $json;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $extraQuery
     * @return array<string, mixed>|null
     */
    protected function liveSignedGet(string $path, array $extraQuery = []): ?array
    {
        return $this->liveSignedRequest('GET', $path, $extraQuery);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $extraQuery
     * @return array<string, mixed>|null
     */
    protected function liveSignedPost(string $path, array $extraQuery, ?array $body): ?array
    {
        return $this->liveSignedRequest('POST', $path, $extraQuery, $body);
    }

    /**
     * @param  array<string, string>  $extraQuery
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>|null
     */
    protected function liveSignedRequest(string $method, string $path, array $extraQuery = [], ?array $body = null): ?array
    {
        $this->lastOpenApiError = null;
        $this->lastHttpStatus = null;

        $appKey = (string) config('tiktok_shop.app_key', '');
        $appSecret = (string) config('tiktok_shop.app_secret', '');
        $accessToken = (string) ($this->oauthService->getAccessToken() ?? '');

        if ($appKey === '' || $appSecret === '' || $accessToken === '') {
            Log::info('TikTok Shop Open API request skipped — missing credentials', ['path' => $path, 'method' => $method]);
            $this->lastOpenApiError = [
                'http_status' => null,
                'code' => 'missing_credentials',
                'message' => 'App key, app secret, atau access token OAuth kosong.',
                'path' => $path,
            ];

            return null;
        }

        $timestamp = time();
        $query = array_merge([
            'app_key' => $appKey,
            'timestamp' => (string) $timestamp,
        ], $extraQuery);

        $bodyJson = null;
        if ($body !== null && $method !== 'GET') {
            $bodyJson = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($bodyJson === false) {
                throw new \RuntimeException('TikTok Open API body JSON encode gagal.');
            }
        }

        $sign = $this->signOpenApiRequest($path, $query, $appSecret, $bodyJson);
        $query['sign'] = $sign;

        $base = rtrim((string) config('tiktok_shop.api_base_url'), '/');
        $url = $base.$path;

        try {
            $client = Http::timeout(20)
                ->acceptJson()
                ->withHeaders([
                    'x-tts-access-token' => $accessToken,
                ]);

            $response = match (strtoupper($method)) {
                'POST' => $client
                    ->withQueryParameters($query)
                    ->withBody($bodyJson ?? '', 'application/json')
                    ->post($url),
                default => $client->get($url, $query),
            };

            $this->lastHttpStatus = $response->status();

            if (! $response->successful()) {
                $json = $response->json();
                $this->recordOpenApiGetFailure($path, $response->status(), $json);

                Log::warning('TikTok Shop Open API HTTP error', [
                    'path' => $path,
                    'method' => $method,
                    'status' => $response->status(),
                    'code' => is_array($json) ? ($json['code'] ?? null) : null,
                    'message' => is_array($json) ? ($json['message'] ?? null) : null,
                ]);

                return null;
            }

            $json = $response->json();
            if (! is_array($json)) {
                $this->lastOpenApiError = [
                    'http_status' => $response->status(),
                    'code' => 'invalid_json',
                    'message' => 'Respons bukan JSON.',
                    'path' => $path,
                ];

                return null;
            }

            $apiCode = $json['code'] ?? null;
            if ($apiCode !== null && (int) $apiCode !== 0) {
                $this->recordOpenApiGetFailure($path, $response->status(), $json);

                Log::warning('TikTok Shop Open API API error', [
                    'path' => $path,
                    'method' => $method,
                    'code' => $apiCode,
                    'message' => $json['message'] ?? null,
                ]);

                return null;
            }

            return $json;
        } catch (\Throwable $e) {
            $this->lastOpenApiError = [
                'http_status' => null,
                'code' => 'exception',
                'message' => $e->getMessage(),
                'path' => $path,
            ];

            Log::warning('TikTok Shop Open API request failed', [
                'path' => $path,
                'method' => $method,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function liveOrderDetail(string $orderId, ?string $shopCipherOverride = null): ?array
    {
        $appKey = (string) config('tiktok_shop.app_key', '');
        $appSecret = (string) config('tiktok_shop.app_secret', '');
        $shopCipher = filled($shopCipherOverride)
            ? trim((string) $shopCipherOverride)
            : (string) config('tiktok_shop.shop_cipher', '');
        $accessToken = (string) ($this->oauthService->getAccessToken() ?? '');

        if ($appKey === '' || $appSecret === '' || $shopCipher === '' || $accessToken === '') {
            Log::info('TikTok Shop getOrderDetail skipped — missing credentials', ['order_id' => $orderId]);

            return null;
        }

        $version = (string) config('tiktok_shop.order_api_version', '202507');
        $path = '/order/'.$version.'/orders';

        return $this->liveSignedGet($path, [
            'shop_cipher' => $shopCipher,
            'ids' => $orderId,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $response
     * @return list<array{id: string, cipher: string, name: string}>
     */
    protected function normalizeAuthorizedShops(?array $response): array
    {
        if ($response === null) {
            return [];
        }

        $shops = $response['data']['shops'] ?? $response['data']['shop_list'] ?? [];
        if (! is_array($shops)) {
            return [];
        }

        $normalized = [];
        foreach ($shops as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = (string) ($row['id'] ?? $row['shop_id'] ?? '');
            $cipher = (string) ($row['cipher'] ?? $row['shop_cipher'] ?? '');
            $name = (string) ($row['name'] ?? $row['shop_name'] ?? $row['region'] ?? '');
            if ($id === '' && $cipher === '') {
                continue;
            }

            $normalized[] = [
                'id' => $id,
                'cipher' => $cipher,
                'name' => $name !== '' ? $name : ($id !== '' ? $id : $cipher),
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>|null  $response
     * @return list<array{id: string, name: string, type: string, effect_status: string}>
     */
    protected function normalizeSellerWarehouses(?array $response): array
    {
        if ($response === null) {
            return [];
        }

        $data = $response['data'] ?? null;
        if (is_array($data) && array_is_list($data)) {
            $rows = $data;
        } else {
            $rows = $response['data']['warehouses'] ?? $response['data']['warehouse_list'] ?? [];
        }
        if (! is_array($rows)) {
            return [];
        }

        $normalized = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = (string) ($row['id'] ?? $row['warehouse_id'] ?? '');
            if ($id === '') {
                continue;
            }

            $normalized[] = [
                'id' => $id,
                'name' => (string) ($row['name'] ?? $row['warehouse_name'] ?? $id),
                'type' => (string) ($row['type'] ?? $row['warehouse_type'] ?? ''),
                'effect_status' => (string) ($row['effect_status'] ?? $row['status'] ?? ''),
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $sellerSkus
     * @return list<array<string, mixed>>
     */
    protected function mockSearchProducts(array $sellerSkus): array
    {
        $products = [];

        foreach ($sellerSkus as $index => $sellerSku) {
            $sellerSku = trim((string) $sellerSku);
            if ($sellerSku === '') {
                continue;
            }

            $suffix = strtoupper(preg_replace('/[^A-Z0-9]+/', '-', $sellerSku) ?? (string) $index);
            $productId = '7490000000000001'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT);
            $skuId = '7491000000000001'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT);

            $products[] = [
                'id' => $productId,
                'title' => 'Mock TikTok product '.$suffix,
                'skus' => [
                    [
                        'id' => $skuId,
                        'seller_sku' => strtoupper($sellerSku),
                    ],
                ],
            ];
        }

        return $products;
    }

    /**
     * @return list<array{id: string, cipher: string, name: string}>
     */
    protected function mockAuthorizedShops(): array
    {
        return [
            [
                'id' => '7490000000000000123',
                'cipher' => 'MOCK_TTS_SHOP_CIPHER',
                'name' => 'Mock TikTok Shop (dev)',
            ],
            [
                'id' => '7490000000000000456',
                'cipher' => 'MOCK_TOKO_SHOP_CIPHER',
                'name' => 'Mock Tokopedia via TikTok (dev)',
            ],
        ];
    }

    public function extractActiveCancellationId(?array $orderDetailResponse, string $orderId): ?string
    {
        $order = $this->extractFirstOrder($orderDetailResponse);
        if ($order === null) {
            return null;
        }

        foreach (['cancellation_id', 'cancel_id', 'cancel_order_id'] as $key) {
            $value = $order[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        $candidates = $order['cancel_records'] ?? $order['cancellations'] ?? $order['cancel_info'] ?? null;
        if (is_array($candidates)) {
            foreach ($candidates as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $id = $row['cancellation_id'] ?? $row['cancel_id'] ?? null;
                if (is_string($id) && trim($id) !== '') {
                    return trim($id);
                }
            }
        }

        if ($this->isMock()) {
            return 'MOCK-CANCEL-'.trim($orderId);
        }

        return null;
    }

    /**
     * The open buyer request of one order, asked from TikTok itself. Get Order Detail carries no cancel id.
     */
    public function findPendingBuyerCancellationId(string $shopCipher, string $orderId): ?string
    {
        $shopCipher = trim($shopCipher);
        $orderId = trim($orderId);
        if ($shopCipher === '' || $orderId === '' || $this->isMock()) {
            return null;
        }

        $json = $this->liveSignedPost($this->cancellationsPath().'/search', [
            'shop_cipher' => $shopCipher,
            'page_size' => '10',
        ], [
            'order_ids' => [$orderId],
            'cancel_types' => ['BUYER_CANCEL'],
            'cancel_status' => ['CANCELLATION_REQUEST_PENDING'],
        ]);

        foreach ((array) ($json['data']['cancellations'] ?? []) as $row) {
            if (! is_array($row)
                || (string) ($row['order_id'] ?? '') !== $orderId
                || ($row['cancel_status'] ?? null) !== 'CANCELLATION_REQUEST_PENDING') {
                continue;
            }

            $id = trim((string) ($row['cancel_id'] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        return null;
    }

    /**
     * The reasons TikTok offers the seller for rejecting this request. TikTok requires one of them on a reject.
     *
     * @return list<array{name: string, text: string}>|null Null when TikTok did not answer.
     */
    public function getCancellationRejectReasons(string $shopCipher, string $cancellationId): ?array
    {
        $shopCipher = trim($shopCipher);
        $cancellationId = trim($cancellationId);
        if ($shopCipher === '' || $cancellationId === '') {
            return null;
        }

        if ($this->isMock()) {
            return [['name' => 'mock_reject_reason', 'text' => 'Pesanan sudah dikemas (mock)']];
        }

        $path = '/return_refund/'.$this->returnRefundVersion().'/reject_reasons';
        $query = ['shop_cipher' => $shopCipher, 'return_or_cancel_id' => $cancellationId];

        // Indonesian text when TikTok has it, otherwise TikTok's default language.
        $json = $this->liveSignedGet($path, $query + ['locale' => 'id-ID']) ?? $this->liveSignedGet($path, $query);
        if ($json === null) {
            return null;
        }

        $reasons = [];
        foreach ((array) ($json['data']['reasons'] ?? []) as $row) {
            $name = is_array($row) ? trim((string) ($row['name'] ?? '')) : '';
            if ($name === '') {
                continue;
            }

            $text = trim((string) ($row['text'] ?? ''));
            $reasons[] = ['name' => $name, 'text' => $text !== '' ? $text : $name];
        }

        return $reasons;
    }

    public function approveBuyerCancellation(string $shopCipher, string $cancellationId): bool
    {
        return $this->postBuyerCancellationDecision($shopCipher, $cancellationId, 'approve');
    }

    /**
     * @param  string  $rejectReason  A reason name from {@see getCancellationRejectReasons()}.
     */
    public function rejectBuyerCancellation(string $shopCipher, string $cancellationId, string $rejectReason): bool
    {
        return $this->postBuyerCancellationDecision($shopCipher, $cancellationId, 'reject', [
            'reject_reason' => $rejectReason,
        ]);
    }

    /**
     * TikTok names the request in the path, not in the body. Approve takes no body at all.
     *
     * @param  array<string, mixed>|null  $body
     */
    private function postBuyerCancellationDecision(string $shopCipher, string $cancellationId, string $action, ?array $body = null): bool
    {
        $shopCipher = trim($shopCipher);
        $cancellationId = trim($cancellationId);
        if ($shopCipher === '' || $cancellationId === '') {
            return false;
        }

        if ($this->isMock()) {
            return true;
        }

        $path = $this->cancellationsPath().'/'.rawurlencode($cancellationId).'/'.$action;
        $json = $this->liveSignedPost($path, ['shop_cipher' => $shopCipher], $body);

        if (! is_array($json)) {
            return false;
        }

        $code = $json['code'] ?? null;

        return $code === 0 || $code === '0';
    }

    private function cancellationsPath(): string
    {
        return '/return_refund/'.$this->returnRefundVersion().'/cancellations';
    }

    private function returnRefundVersion(): string
    {
        return (string) config('tiktok_shop.api_version', '202309');
    }

    /**
     * @return list<array{id: string, name: string, type: string, effect_status: string}>
     */
    protected function mockSellerWarehouses(string $shopCipher): array
    {
        return [
            [
                'id' => 'WH-MOCK-'.$shopCipher,
                'name' => 'Seller warehouse (mock)',
                'type' => 'SALES_WAREHOUSE',
                'effect_status' => 'ENABLED',
            ],
            [
                'id' => 'WH-MOCK-RETURN-'.$shopCipher,
                'name' => 'Return warehouse (mock)',
                'type' => 'RETURN_WAREHOUSE',
                'effect_status' => 'ENABLED',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    protected function recordOpenApiGetFailure(string $path, ?int $httpStatus, ?array $json): void
    {
        $message = null;
        $code = null;
        if (is_array($json)) {
            $message = isset($json['message']) ? (string) $json['message'] : null;
            $code = $json['code'] ?? null;
        }

        $this->lastOpenApiError = [
            'http_status' => $httpStatus,
            'code' => $code,
            'message' => $message,
            'path' => $path,
        ];
    }

    /**
     * TikTok Shop Open API request sign (Partner Center v202309+).
     *
     * @param  array<string, string>  $query
     */
    protected function signOpenApiRequest(string $path, array $query, string $appSecret, ?string $bodyJson = null): string
    {
        unset($query['sign'], $query['access_token']);
        ksort($query);

        $input = $path;
        foreach ($query as $key => $value) {
            $input .= $key.$value;
        }

        if ($bodyJson !== null && $bodyJson !== '') {
            $input .= $bodyJson;
        }

        $wrapped = $appSecret.$input.$appSecret;

        return hash_hmac('sha256', $wrapped, $appSecret);
    }
}
