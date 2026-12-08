<?php

namespace App\Services\Marketplace;

/**
 * Stable key for ops-bucket dashboard stats (list filters minus ops_bucket / sell_post).
 */
class OmnichannelOrdersStatsFingerprint
{
    /**
     * @param  array<string, mixed>  $filters
     */
    public static function fromFilters(array $filters): string
    {
        $payload = [
            'channel' => (string) ($filters['channel'] ?? 'all'),
            'date_from' => self::dateComponent($filters['date_from'] ?? null),
            'date_to' => self::dateComponent($filters['date_to'] ?? null),
            'warehouse_id' => (string) ($filters['warehouse_id'] ?? ''),
            'shop_ref' => (string) ($filters['shop_ref'] ?? ''),
            'order_ref' => (string) ($filters['order_ref'] ?? ''),
        ];

        return hash('xxh128', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private static function dateComponent(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if ($value instanceof \Carbon\CarbonInterface) {
            return $value->toIso8601String();
        }

        return (string) $value;
    }
}