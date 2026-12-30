<?php

namespace App\Support;

use App\Models\ItemMarketplaceLink;

/**
 * Resolved marketplace listing SKU + product title for item link UI rows.
 */
class ItemMarketplaceLinkListingLabels
{
    /**
     * @param  array<int, array{sku: ?string, name: ?string}>  $overrides  keyed by link id (API enrich or merged)
     * @return array{sku: ?string, name: ?string}
     */
    public static function forLink(ItemMarketplaceLink $link, array $overrides = []): array
    {
        $id = (int) $link->id;
        if (isset($overrides[$id])) {
            return [
                'sku' => self::normalizeSku($overrides[$id]['sku'] ?? null),
                'name' => self::normalizeName($overrides[$id]['name'] ?? null),
            ];
        }

        return [
            'sku' => self::normalizeSku($link->marketplace_seller_sku ?? null),
            'name' => self::normalizeName($link->marketplace_product_name ?? null),
        ];
    }

    public static function normalizeSku(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    public static function normalizeName(mixed $value): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        return mb_strlen($text) > 255 ? mb_substr($text, 0, 252).'…' : $text;
    }
}