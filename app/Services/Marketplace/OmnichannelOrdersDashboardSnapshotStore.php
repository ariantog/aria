<?php

namespace App\Services\Marketplace;

use App\Models\OmnichannelOrdersDashboardSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class OmnichannelOrdersDashboardSnapshotStore
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

  /**
   * @param  array<string, mixed>  $filters
   * @return array{counts: array<string, int>, computed_at: Carbon}|null
   */
    public function readForFilters(array $filters): ?array
    {
        if (! $this->tableReady()) {
            return null;
        }

        $fingerprint = OmnichannelOrdersStatsFingerprint::fromFilters($filters);
        $row = OmnichannelOrdersDashboardSnapshot::query()->find($fingerprint);
        if ($row === null || ! is_array($row->bucket_counts)) {
            return null;
        }

        $counts = $this->normalizeBucketCounts($row->bucket_counts);
        $computedAt = $row->computed_at instanceof Carbon
            ? $row->computed_at
            : Carbon::parse((string) $row->computed_at);

        return [
            'counts' => $counts,
            'computed_at' => $computedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, int>  $counts
     */
    public function upsertForFilters(array $filters, array $counts): OmnichannelOrdersDashboardSnapshot
    {
        $fingerprint = OmnichannelOrdersStatsFingerprint::fromFilters($filters);
        $channel = (string) ($filters['channel'] ?? 'all');
        $warehouseId = (int) ($filters['warehouse_id'] ?? 0);
        $shopRef = filled($filters['shop_ref'] ?? null) ? (string) $filters['shop_ref'] : null;
        $orderRef = filled($filters['order_ref'] ?? null) ? (string) $filters['order_ref'] : null;
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;

        $normalized = $this->normalizeBucketCounts($counts);
        $now = now();

        OmnichannelOrdersDashboardSnapshot::query()->updateOrCreate(
            ['fingerprint' => $fingerprint],
            [
                'channel' => $channel,
                'warehouse_id' => max(0, $warehouseId),
                'shop_ref' => $shopRef,
                'order_ref' => $orderRef,
                'date_from' => $dateFrom instanceof Carbon ? $dateFrom->toDateString() : $this->dateStringOrNull($dateFrom),
                'date_to' => $dateTo instanceof Carbon ? $dateTo->toDateString() : $this->dateStringOrNull($dateTo),
                'bucket_counts' => $normalized,
                'computed_at' => $now,
            ],
        );

        return OmnichannelOrdersDashboardSnapshot::query()->findOrFail($fingerprint);
    }

    public function tableReady(): bool
    {
        return Schema::hasTable('omnichannel_orders_dashboard_snapshots')
            && Schema::hasTable('marketplace_channel_orders');
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, int>
     */
    private function normalizeBucketCounts(array $raw): array
    {
        $counts = $this->opsBucket->emptyBucketCounts();
        foreach (MarketplaceChannelOrderOpsBucket::ALLOWED as $bucket) {
            if (array_key_exists($bucket, $raw)) {
                $counts[$bucket] = max(0, (int) $raw[$bucket]);
            }
        }

        return $counts;
    }

    private function dateStringOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->toDateString();
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}