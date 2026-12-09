<?php

namespace App\Models;

/**
 * Item detail tab: compare Aria sellable vs marketplace listing stock and push qty.
 */
class ItemMarketplaceStockSync
{
    /**
     * @return array<string, string>
     */
    public static function getPermissions(): array
    {
        return [
            'view' => 'item-marketplace-stock-sync-view',
            'push' => 'item-marketplace-stock-sync-push',
        ];
    }

    public static function userCanView(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->is_superadmin) {
            return true;
        }

        return $user->can(self::getPermissions()['view']);
    }

    public static function userCanPush(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->is_superadmin) {
            return true;
        }

        return $user->can(self::getPermissions()['push']);
    }
}