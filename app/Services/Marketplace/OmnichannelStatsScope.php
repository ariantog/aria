<?php

namespace App\Services\Marketplace;

use Illuminate\Support\Carbon;

/**
 * Normalized scope dimensions for omnichannel_stats rows (HTTP + cron use the same shape).
 */
class OmnichannelStatsScope
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{channel: string, warehouse_id: int, shop_ref: string, order_ref: string, date_from: ?string, date_to: ?string}
     */
    public static function fromFilters(array $filters): array
    {
        return [
            'channel' => (string) ($filters['channel'] ?? 'all'),
            'warehouse_id' => self::normalizeWarehouseId($filters['warehouse_id'] ?? null),
            'shop_ref' => self::normalizeRefComponent($filters['shop_ref'] ?? null),
            'order_ref' => self::normalizeRefComponent($filters['order_ref'] ?? null),
            'date_from' => self::normalizeDate($filters['date_from'] ?? null),
            'date_to' => self::normalizeDate($filters['date_to'] ?? null),
        ];
    }

    /**
     * @param  array{channel: string, warehouse_id: int, shop_ref: string, order_ref: string, date_from: ?string, date_to: ?string}  $scope
     */
    public static function cacheKey(array $scope): string
    {
        $parts = [
            $scope['channel'],
            (string) $scope['warehouse_id'],
            $scope['shop_ref'],
            $scope['order_ref'],
            $scope['date_from'] ?? '',
            $scope['date_to'] ?? '',
        ];

        return hash('xxh128', implode("\0", $parts));
    }

    public static function normalizeWarehouseId(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_numeric($value) && (int) $value <= 0) {
            return 0;
        }

        return max(0, (int) $value);
    }

    private static function normalizeRefComponent(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? '' : $trimmed;
    }

    private static function normalizeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->toDateString();
        }

        if ($value instanceof \Carbon\CarbonInterface) {
            return $value->toDateString();
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        try {
            return Carbon::parse($trimmed)->toDateString();
        } catch (\Throwable) {
            return $trimmed;
        }
    }
}