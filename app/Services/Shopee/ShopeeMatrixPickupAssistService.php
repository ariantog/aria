<?php

namespace App\Services\Shopee;

use App\Models\MarketplaceWarehouseSync;
use Illuminate\Support\Collection;

/**
 * Maintainer helpers for Shopee marketplace warehouse matrix pickup_address_id fields.
 */
class ShopeeMatrixPickupAssistService
{
    public function __construct(
        private ShopeeWarehouseFilterConfigService $filterConfig,
        private ShopeeAdminOpenApiService $shopeeApi,
    ) {}

    public function resolveShopIdForMatrix(string $shopRef): int
    {
        $shopRef = trim($shopRef);
        if ($shopRef !== '' && $shopRef !== '_oauth' && ctype_digit($shopRef)) {
            return (int) $shopRef;
        }

        $status = $this->shopeeApi->getConnectionStatus();
        $primary = (int) ($status['shop_id'] ?? 0);
        if ($primary > 0) {
            return $primary;
        }

        $authorized = $status['authorized_shop_ids'] ?? [];
        if (is_array($authorized) && $authorized !== []) {
            return (int) $authorized[0];
        }

        return 0;
    }

    /**
     * @return array{ok: bool, shop_id: int, rows: list<array<string, mixed>>, filter_count: int, error?: string}
     */
    public function shopPickupSuggestions(string $shopRef, Collection $matrixRows): array
    {
        $shopId = $this->resolveShopIdForMatrix($shopRef);
        $fetch = $this->filterConfig->fetchForShop($shopId);

        if (! $fetch['ok'] && ($fetch['error'] ?? null) !== null) {
            return [
                'ok' => false,
                'shop_id' => $shopId,
                'rows' => [],
                'filter_count' => 0,
                'error' => $fetch['error'],
            ];
        }

        $filters = $fetch['filters'];
        $suggestions = $this->filterConfig->matrixRowSuggestions($shopId, $matrixRows);

        if ($filters === []) {
            return [
                'ok' => true,
                'shop_id' => $shopId,
                'rows' => $suggestions,
                'filter_count' => 0,
                'error' => 'Filter config kosong — tidak ada paket belum SHIPPED atau shop single-warehouse.',
            ];
        }

        return [
            'ok' => true,
            'shop_id' => $shopId,
            'rows' => $suggestions,
            'filter_count' => count($filters),
        ];
    }

    /**
     * Read-only get_shipping_parameter pickup.address_list for a sample order (no ship_order).
     *
     * @return array{ok: bool, shop_id: int|null, order_sn: string, address_list: list<array<string, mixed>>, error?: string}
     */
    public function sampleOrderPickupAddressList(string $orderSn, ?int $shopId = null): array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return [
                'ok' => false,
                'shop_id' => null,
                'order_sn' => '',
                'address_list' => [],
                'error' => 'order_sn kosong.',
            ];
        }

        if ($shopId === null || $shopId <= 0) {
            $shopId = $this->resolveShopIdForMatrix('_oauth');
        }

        if ($shopId <= 0 || ! $this->shopeeApi->hasShopAuthorizationFor($shopId)) {
            return [
                'ok' => false,
                'shop_id' => $shopId > 0 ? $shopId : null,
                'order_sn' => $orderSn,
                'address_list' => [],
                'error' => 'Shopee Admin OAuth tidak siap untuk shop ini.',
            ];
        }

        try {
            $response = $this->shopeeApi->shopApiGet(
                '/api/v2/logistics/get_shipping_parameter',
                ['order_sn' => $orderSn],
                $shopId,
            );
            $decoded = $this->shopeeApi->decodeShopResponse($response, 'get_shipping_parameter');
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'shop_id' => $shopId,
                'order_sn' => $orderSn,
                'address_list' => [],
                'error' => mb_substr($e->getMessage(), 0, 400),
            ];
        }

        if ($decoded === null) {
            return [
                'ok' => false,
                'shop_id' => $shopId,
                'order_sn' => $orderSn,
                'address_list' => [],
                'error' => 'get_shipping_parameter gagal — order harus pre-ship / siap logistik; tidak membuat AWB.',
            ];
        }

        $rawList = $decoded['response']['pickup']['address_list'] ?? [];
        $addressList = [];
        if (is_array($rawList)) {
            foreach ($rawList as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $addressId = (int) ($entry['address_id'] ?? 0);
                if ($addressId <= 0) {
                    continue;
                }
                $flags = $entry['address_flag'] ?? [];
                if (! is_array($flags)) {
                    $flags = [];
                }
                $addressList[] = [
                    'address_id' => $addressId,
                    'address' => trim((string) ($entry['address'] ?? '')),
                    'address_flag' => array_values(array_filter($flags, fn ($f) => is_string($f) && $f !== '')),
                ];
            }
        }

        if ($addressList === []) {
            return [
                'ok' => false,
                'shop_id' => $shopId,
                'order_sn' => $orderSn,
                'address_list' => [],
                'error' => 'Tidak ada pickup.address_list — order mungkin sudah shipped atau belum siap logistik.',
            ];
        }

        return [
            'ok' => true,
            'shop_id' => $shopId,
            'order_sn' => $orderSn,
            'address_list' => $addressList,
        ];
    }
}