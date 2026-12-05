<?php

namespace App\Services\Marketplace;

/**
 * Normalized courier tracking / resi comparison for omnichannel AWB scan.
 */
class OmnichannelTrackingCompare
{
    public static function normalize(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? $value;
        $value = strtoupper(trim($value));
        $value = str_replace([' ', '-'], '', $value);

        if ($value !== '' && preg_match('/^\d+$/', $value) === 1) {
            $stripped = ltrim($value, '0');
            if ($stripped !== '') {
                $value = $stripped;
            }
        }

        return $value;
    }

    public static function matches(string $barcode, string $storedTracking): bool
    {
        $left = self::normalize($barcode);
        $right = self::normalize($storedTracking);

        return $left !== '' && $right !== '' && $left === $right;
    }
}