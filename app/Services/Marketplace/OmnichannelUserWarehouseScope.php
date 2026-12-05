<?php

namespace App\Services\Marketplace;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

class OmnichannelUserWarehouseScope
{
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

        if ((bool) $user->all_omnichannel_warehouses) {
            return true;
        }

        // Subset mode: ACL is active only when at least one warehouse is selected.
        return $this->pivotWarehouseIdsForUser($user) === [];
    }

    /**
     * @return list<int>
     */
    public function allowedWarehouseIdsForUser(User $user): array
    {
        if ($this->seesAllWarehousesIncludingUnmapped($user)) {
            return [];
        }

        return $this->pivotWarehouseIdsForUser($user);
    }

    /**
     * Row ACL uses persisted aria_warehouse_id only. Unmapped rows stay visible to every
     * omnichannel viewer until enrich sets a positive gudang id.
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
            return;
        }

        $query->where(function (Builder $outer) use ($allowed): void {
            $outer->where(function (Builder $unmapped): void {
                $unmapped->whereNull('aria_warehouse_id')
                    ->orWhere('aria_warehouse_id', '<=', 0);
            })->orWhereIn('aria_warehouse_id', $allowed);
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

    /**
     * @return list<int>
     */
    private function pivotWarehouseIdsForUser(User $user): array
    {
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
}