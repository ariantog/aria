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
     * Omnichannel order visibility is gated by permission only; user warehouse pivot does not hide rows.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function applyOrdersScope(Builder $query, ?User $user): void
    {
        // no-op
    }

    /**
     * @param  array<int, string>  $warehouseOptions
     * @return array<int, string>
     */
    public function filterWarehouseOptionsForUser(array $warehouseOptions, ?User $user): array
    {
        return $warehouseOptions;
    }
}