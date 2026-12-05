<?php

namespace App\Services\Marketplace;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class OmnichannelUserWarehouseScope
{
    public function __construct(
        private MarketplaceWebhookShopWarehouseResolver $shopWarehouseResolver,
    ) {}
    public function seesAllWarehousesIncludingUnmapped(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->is_superadmin) {
            return true;
        }

        if (! Schema::hasColumn('users', 'all_omnichannel_warehouses')) {
            return true;
        }

        // Null on unsaved/fresh models matches DB default true — do not treat as scoped-off.
        if ($user->all_omnichannel_warehouses === null) {
            return true;
        }

        return (bool) $user->all_omnichannel_warehouses;
    }

    /**
     * @return list<int>
     */
    public function allowedWarehouseIdsForUser(User $user): array
    {
        if ($this->seesAllWarehousesIncludingUnmapped($user)) {
            return [];
        }

        if (! Schema::hasTable('user_omnichannel_warehouses')) {
            return [];
        }

        if ($user->relationLoaded('omnichannelWarehouses')) {
            return $user->omnichannelWarehouses
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->values()
                ->all();
        }

        return $user->omnichannelWarehouses()
            ->pluck('user_omnichannel_warehouses.warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->values()
            ->all();
    }

    /**
     * Restrict current-orders list + stats to warehouses the viewer may see.
     * Mapped rows: aria_warehouse_id in the user's allowed set.
     * Unmapped rows (null/0 aria_warehouse_id): all-warehouse viewers, or scoped viewers when
     * shop_ref maps to one of their warehouses (same rule as the list warehouse filter).
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function applyOrdersScope(Builder $query, ?User $user): void
    {
        if ($user === null || $this->seesAllWarehousesIncludingUnmapped($user)) {
            return;
        }

        $allowed = $this->allowedWarehouseIdsForUser($user);
        if ($allowed === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $shopRefsForAllowed = [];
        foreach ($allowed as $warehouseId) {
            $shopRefsForAllowed = array_merge(
                $shopRefsForAllowed,
                $this->shopWarehouseResolver->shopRefsForWarehouse($warehouseId),
            );
        }
        $shopRefsForAllowed = array_values(array_unique(array_filter($shopRefsForAllowed)));

        $query->where(function (Builder $outer) use ($allowed, $shopRefsForAllowed): void {
            $outer->whereIn('aria_warehouse_id', $allowed);

            if ($shopRefsForAllowed === []) {
                return;
            }

            $outer->orWhere(function (Builder $unmapped) use ($shopRefsForAllowed): void {
                $unmapped->where(function (Builder $nullish): void {
                    $nullish->whereNull('aria_warehouse_id')
                        ->orWhere('aria_warehouse_id', '<=', 0);
                })->whereIn('shop_ref', $shopRefsForAllowed);
            });
        });
    }

    /**
     * @param  array<int, string>  $warehouseOptions
     * @return array<int, string>
     */
    public function filterWarehouseOptionsForUser(array $warehouseOptions, ?User $user): array
    {
        if ($user === null || $this->seesAllWarehousesIncludingUnmapped($user)) {
            return $warehouseOptions;
        }

        $allowed = array_flip($this->allowedWarehouseIdsForUser($user));

        return array_filter(
            $warehouseOptions,
            fn (string $name, int $id) => isset($allowed[$id]),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}