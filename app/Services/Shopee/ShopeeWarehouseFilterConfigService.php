<?php

namespace App\Services\Shopee;

use Illuminate\Support\Facades\Log;

/**
 * Shopee order API get_warehouse_filter_config — product_location_id → pickup address_id (+ address label).
 */
class ShopeeWarehouseFilterConfigService
{
    /** @var array<int, list<array<string, mixed>>> */
    private array $filtersByShop = [];

    /** @var array<int, string|null> */
    private array $lastFetchErrorByShop = [];

    public function __construct(
        private ShopeeAdminOpenApiService $shopeeApi,
    ) {}

    /**
     * @return array{ok: bool, filters: list<array<string, mixed>>, error?: string}
     */
    public function fetchForShop(int $shopId): array
    {
        if ($shopId <= 0) {
            return [
                'ok' => false,
                'filters' => [],
                'error' => 'shop_id tidak valid — authorize Shopee Admin OAuth untuk shop ini.',
            ];
        }

        if (! $this->shopeeApi->hasShopAuthorizationFor($shopId)) {
            return [
                'ok' => false,
                'filters' => [],
                'error' => 'Shopee Admin OAuth belum terhubung untuk shop_id '.$shopId.'.',
            ];
        }

        if (isset($this->filtersByShop[$shopId])) {
            $error = $this->lastFetchErrorByShop[$shopId] ?? null;

            return [
                'ok' => $error === null,
                'filters' => $this->filtersByShop[$shopId],
                'error' => $error,
            ];
        }

        $filters = [];
        $error = null;

        try {
            $response = $this->shopeeApi->shopApiGet(
                '/api/v2/order/get_warehouse_filter_config',
                [],
                $shopId,
            );
            $decoded = $this->shopeeApi->decodeShopResponse($response, 'get_warehouse_filter_config');
            if ($decoded === null) {
                $error = 'get_warehouse_filter_config gagal — cek laravel.log atau OAuth shop.';
            } else {
                $raw = $decoded['response']['warehouse_filters'] ?? [];
                if (is_array($raw)) {
                    foreach ($raw as $row) {
                        if (is_array($row)) {
                            $filters[] = $row;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Shopee get_warehouse_filter_config failed', [
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);
            $error = mb_substr($e->getMessage(), 0, 400);
        }

        $this->filtersByShop[$shopId] = $filters;
        $this->lastFetchErrorByShop[$shopId] = $error;

        return [
            'ok' => $error === null,
            'filters' => $filters,
            'error' => $error,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function cachedFilters(int $shopId): array
    {
        if (! isset($this->filtersByShop[$shopId])) {
            $this->fetchForShop($shopId);
        }

        return $this->filtersByShop[$shopId] ?? [];
    }

    public function addressIdForProductLocation(int $shopId, string $productLocationId): ?int
    {
        $match = $this->matchFilterRow($productLocationId, $this->cachedFilters($shopId));
        if ($match === null) {
            return null;
        }
        $addressId = (int) ($match['address_id'] ?? 0);

        return $addressId > 0 ? $addressId : null;
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     * @return array{address_id: int, address: string, warehouse_name: string, product_location_id: string}|null
     */
    public function normalizedSuggestion(string $platformLocationId, array $filters): ?array
    {
        $row = $this->matchFilterRow($platformLocationId, $filters);
        if ($row === null) {
            return null;
        }

        $addressId = (int) ($row['address_id'] ?? 0);
        if ($addressId <= 0) {
            return null;
        }

        return [
            'address_id' => $addressId,
            'address' => trim((string) ($row['address'] ?? '')),
            'warehouse_name' => trim((string) ($row['warehouse_name'] ?? '')),
            'product_location_id' => strtoupper(trim((string) ($row['product_location_id'] ?? ''))),
        ];
    }

    /**
     * @param  iterable<int, \App\Models\MarketplaceWarehouseSync>  $rows
     * @return list<array<string, mixed>>
     */
    public function matrixRowSuggestions(int $shopId, iterable $rows): array
    {
        $fetch = $this->fetchForShop($shopId);
        $filters = $fetch['filters'];

        $out = [];
        foreach ($rows as $row) {
            $locationId = strtoupper(trim((string) $row->platform_location_id));
            $suggestion = $locationId !== ''
                ? $this->normalizedSuggestion($locationId, $filters)
                : null;

            $out[] = [
                'matrix_row_id' => (int) $row->id,
                'platform_location_id' => $locationId,
                'platform_warehouse_id' => (string) $row->platform_warehouse_id,
                'suggestion' => $suggestion,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     * @return array<string, mixed>|null
     */
    private function matchFilterRow(string $platformLocationId, array $filters): ?array
    {
        $platformLocationId = strtoupper(trim($platformLocationId));
        if ($platformLocationId === '') {
            return null;
        }

        foreach ($filters as $row) {
            if (! is_array($row)) {
                continue;
            }
            $loc = strtoupper(trim((string) ($row['product_location_id'] ?? '')));
            if ($loc === $platformLocationId) {
                return $row;
            }
        }

        return null;
    }
}