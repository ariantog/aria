<?php

namespace App\Services\Shopee;

use App\Models\MarketplaceWarehouseSync;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Map order fulfilment (product_location_id / Aria gudang) → pickup address_id for ship_order.
 */
class ShopeeShipOrderPickupAddressResolver
{
    /** @var array<int, list<array<string, mixed>>> */
    private array $warehouseFiltersByShop = [];

    public function __construct(
        private ShopeeAdminOpenApiService $shopeeApi,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $addressList
     * @return array<string, mixed>
     */
    public function selectPickupAddress(
        int $shopId,
        array $addressList,
        ?ShopeeShipOrderPickupHints $hints,
    ): array {
        if ($addressList === []) {
            throw new \InvalidArgumentException('Shopee pickup address_list kosong.');
        }

        $explicitAddressId = $this->explicitMaintainerPickupAddressId($shopId, $hints);
        if ($explicitAddressId !== null) {
            $explicitMatch = $this->findAddressById($addressList, $explicitAddressId);
            if ($explicitMatch !== null) {
                Log::info('Shopee ship_order pickup: explicit maintainer mapping', [
                    'shop_id' => $shopId,
                    'shop_ref' => $hints?->shopRef,
                    'aria_warehouse_id' => $hints?->ariaWarehouseId,
                    'address_id' => $explicitAddressId,
                ]);

                return $explicitMatch;
            }

            throw new \RuntimeException(
                "Shopee get_shipping_parameter tidak menyertakan address_id {$explicitAddressId} "
                .'yang dikonfigurasi di matrix gudang marketplace — cek Seller Center atau ubah pickup address ID.'
            );
        }

        if ($hints === null || ! $hints->hasFulfilmentHint()) {
            $current = $this->findAddressWithFlag($addressList, 'current_address');
            if ($current !== null) {
                Log::info('Shopee ship_order pickup: no order hint — using Shopee current_address flag', [
                    'shop_id' => $shopId,
                    'address_id' => $current['address_id'] ?? null,
                ]);

                return $current;
            }

            Log::info('Shopee ship_order pickup: no fulfilment hint on order — using address_list[0]', [
                'shop_id' => $shopId,
            ]);

            return $this->firstAddress($addressList);
        }

        $targetLocationId = $this->resolveTargetProductLocationId($hints);
        if ($targetLocationId === '') {
            Log::info('Shopee ship_order pickup: fulfilment hint unresolved — using address_list[0]', [
                'shop_id' => $shopId,
                'shop_ref' => $hints->shopRef,
            ]);

            return $this->firstAddress($addressList);
        }

        $preferredAddressId = $this->addressIdForProductLocation($shopId, $targetLocationId);
        if ($preferredAddressId !== null) {
            $match = $this->findAddressById($addressList, $preferredAddressId);
            if ($match !== null) {
                return $match;
            }

            throw new \RuntimeException(
                "Shopee get_shipping_parameter tidak menyertakan address_id {$preferredAddressId} "
                ."untuk fulfilment {$targetLocationId} — cek Seller Center atau mapping gudang."
            );
        }

        $current = $this->findAddressWithFlag($addressList, 'current_address');
        if ($current !== null) {
            Log::info('Shopee ship_order pickup: filter_config miss — using Shopee current_address flag', [
                'shop_id' => $shopId,
                'product_location_id' => $targetLocationId,
                'address_id' => $current['address_id'] ?? null,
            ]);

            return $current;
        }

        if (count($addressList) === 1) {
            Log::warning('Shopee ship_order pickup: get_warehouse_filter_config tidak memetakan fulfilment, satu alamat pickup', [
                'shop_id' => $shopId,
                'product_location_id' => $targetLocationId,
            ]);

            return $addressList[0];
        }

        $default = $this->findAddressWithFlag($addressList, 'default_address');
        if ($default !== null) {
            Log::warning('Shopee ship_order pickup: fulfilment tanpa mapping filter_config — pakai default_address', [
                'shop_id' => $shopId,
                'product_location_id' => $targetLocationId,
                'address_id' => $default['address_id'] ?? null,
            ]);

            return $default;
        }

        throw new \RuntimeException(
            "Tidak bisa memilih pickup address_id untuk fulfilment {$targetLocationId} "
            .'(beberapa alamat pickup, tanpa mapping get_warehouse_filter_config).'
        );
    }

    private function explicitMaintainerPickupAddressId(int $shopId, ?ShopeeShipOrderPickupHints $hints): ?int
    {
        if ($hints === null || ! Schema::hasTable('marketplace_warehouse_syncs')
            || ! Schema::hasColumn('marketplace_warehouse_syncs', 'pickup_address_id')) {
            return null;
        }

        $shopRef = trim($hints->shopRef);
        if ($shopRef === '' && $shopId > 0) {
            $shopRef = (string) $shopId;
        }
        if ($shopRef === '') {
            return null;
        }

        $baseQuery = MarketplaceWarehouseSync::query()
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_SHOPEE)
            ->where('shop_ref', $shopRef)
            ->whereNotNull('pickup_address_id')
            ->where('pickup_address_id', '>', 0);

        if ($hints->platformLocationId !== null && $hints->platformLocationId !== '') {
            $locationId = strtoupper(trim($hints->platformLocationId));
            $byLocation = (clone $baseQuery)
                ->where('platform_location_id', $locationId)
                ->value('pickup_address_id');
            $byLocation = (int) $byLocation;
            if ($byLocation > 0) {
                return $byLocation;
            }
        }

        if ($hints->ariaWarehouseId <= 0) {
            return null;
        }

        $byWarehouse = (clone $baseQuery)
            ->where('warehouse_id', $hints->ariaWarehouseId)
            ->value('pickup_address_id');
        $byWarehouse = (int) $byWarehouse;

        return $byWarehouse > 0 ? $byWarehouse : null;
    }

    public function addressIdForProductLocation(int $shopId, string $productLocationId): ?int
    {
        $productLocationId = strtoupper(trim($productLocationId));
        if ($productLocationId === '') {
            return null;
        }

        foreach ($this->warehouseFilters($shopId) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $loc = strtoupper(trim((string) ($row['product_location_id'] ?? '')));
            if ($loc !== $productLocationId) {
                continue;
            }
            $addressId = (int) ($row['address_id'] ?? 0);

            return $addressId > 0 ? $addressId : null;
        }

        return null;
    }

    private function resolveTargetProductLocationId(ShopeeShipOrderPickupHints $hints): string
    {
        if ($hints->platformLocationId !== null && $hints->platformLocationId !== '') {
            return $hints->platformLocationId;
        }

        if ($hints->ariaWarehouseId <= 0 || ! Schema::hasTable('marketplace_warehouse_syncs')) {
            return '';
        }

        $shopRef = trim($hints->shopRef);
        $query = MarketplaceWarehouseSync::query()
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_SHOPEE)
            ->where('warehouse_id', $hints->ariaWarehouseId)
            ->where('platform_location_id', '!=', '');

        if ($shopRef !== '') {
            $query->where('shop_ref', $shopRef);
        }

        $locations = $query->pluck('platform_location_id')
            ->map(fn ($id) => strtoupper(trim((string) $id)))
            ->filter(fn ($id) => $id !== '')
            ->unique()
            ->values();

        if ($locations->count() === 1) {
            return (string) $locations->first();
        }

        return '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function warehouseFilters(int $shopId): array
    {
        if ($shopId <= 0) {
            return [];
        }

        if (isset($this->warehouseFiltersByShop[$shopId])) {
            return $this->warehouseFiltersByShop[$shopId];
        }

        $filters = [];
        try {
            $response = $this->shopeeApi->shopApiGet(
                '/api/v2/order/get_warehouse_filter_config',
                [],
                $shopId,
            );
            $decoded = $this->shopeeApi->decodeShopResponse($response, 'get_warehouse_filter_config');
            $raw = is_array($decoded) ? ($decoded['response']['warehouse_filters'] ?? []) : [];
            if (is_array($raw)) {
                foreach ($raw as $row) {
                    if (is_array($row)) {
                        $filters[] = $row;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Shopee get_warehouse_filter_config failed', [
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);
        }

        $this->warehouseFiltersByShop[$shopId] = $filters;

        return $filters;
    }

    /**
     * @param  list<array<string, mixed>>  $addressList
     * @return array<string, mixed>
     */
    private function firstAddress(array $addressList): array
    {
        $first = $addressList[0];
        if (! is_array($first)) {
            throw new \InvalidArgumentException('Shopee pickup address_list[0] tidak valid.');
        }

        return $first;
    }

    /**
     * @param  list<array<string, mixed>>  $addressList
     * @return array<string, mixed>|null
     */
    private function findAddressById(array $addressList, int $addressId): ?array
    {
        foreach ($addressList as $address) {
            if (! is_array($address)) {
                continue;
            }
            if ((int) ($address['address_id'] ?? 0) === $addressId) {
                return $address;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $addressList
     * @return array<string, mixed>|null
     */
    private function findAddressWithFlag(array $addressList, string $flag): ?array
    {
        foreach ($addressList as $address) {
            if (! is_array($address)) {
                continue;
            }
            $flags = $address['address_flag'] ?? [];
            if (! is_array($flags)) {
                continue;
            }
            if (in_array($flag, $flags, true)) {
                return $address;
            }
        }

        return null;
    }
}