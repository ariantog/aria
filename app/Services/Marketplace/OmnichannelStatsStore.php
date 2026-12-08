<?php

namespace App\Services\Marketplace;

use App\Models\OmnichannelStat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class OmnichannelStatsStore
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{counts: array<string, int>, refreshed_at: Carbon}|null
     */
    public function readForFilters(array $filters): ?array
    {
        if (! $this->tableReady()) {
            return null;
        }

        $scope = OmnichannelStatsScope::fromFilters($filters);
        $rows = $this->queryScope($scope)->get();
        if ($rows->isEmpty()) {
            return null;
        }

        $counts = $this->countsFromRows($rows);
        $refreshedAt = $rows->max('refreshed_at');
        if (! $refreshedAt instanceof Carbon) {
            $refreshedAt = Carbon::parse((string) $refreshedAt);
        }

        return [
            'counts' => $counts,
            'refreshed_at' => $refreshedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, int>  $counts
     */
    public function upsertForFilters(array $filters, array $counts): void
    {
        if (! $this->tableReady()) {
            return;
        }

        $scope = OmnichannelStatsScope::fromFilters($filters);
        $now = now();
        $normalized = $this->normalizeBucketCounts($counts);

        foreach (MarketplaceChannelOrderOpsBucket::ALLOWED as $statCode) {
            $row = $this->queryScope($scope)->where('stat_code', $statCode)->first();
            $payload = [
                'count' => max(0, (int) ($normalized[$statCode] ?? 0)),
                'refreshed_at' => $now,
            ];
            if ($row !== null) {
                $row->update($payload);

                continue;
            }

            OmnichannelStat::query()->create(array_merge($scope, ['stat_code' => $statCode], $payload));
        }
    }

    public function tableReady(): bool
    {
        return Schema::hasTable('omnichannel_stats')
            && Schema::hasTable('marketplace_channel_orders');
    }

    /**
     * @param  array{channel: string, warehouse_id: int, shop_ref: string, order_ref: string, date_from: ?string, date_to: ?string}  $scope
     */
    private function queryScope(array $scope): \Illuminate\Database\Eloquent\Builder
    {
        $query = OmnichannelStat::query()
            ->where('channel', $scope['channel'])
            ->where('warehouse_id', $scope['warehouse_id'])
            ->where('shop_ref', $scope['shop_ref'])
            ->where('order_ref', $scope['order_ref']);

        if ($scope['date_from'] === null) {
            $query->whereNull('date_from');
        } else {
            $query->whereDate('date_from', $scope['date_from']);
        }

        if ($scope['date_to'] === null) {
            $query->whereNull('date_to');
        } else {
            $query->whereDate('date_to', $scope['date_to']);
        }

        return $query;
    }

    /**
     * @param  iterable<OmnichannelStat>  $rows
     * @return array<string, int>
     */
    private function countsFromRows(iterable $rows): array
    {
        $counts = $this->opsBucket->emptyBucketCounts();

        foreach ($rows as $row) {
            $code = (string) $row->stat_code;
            $value = max(0, (int) $row->count);

            switch ($code) {
                case MarketplaceChannelOrderOpsBucket::BUCKET_ALL:
                case MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED:
                case MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP:
                case MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT:
                case MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED:
                case MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL:
                case MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED:
                case MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT:
                    $counts[$code] = $value;
                    break;
                default:
                    break;
            }
        }

        return $counts;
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
}