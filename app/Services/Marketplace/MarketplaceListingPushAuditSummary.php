<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceWarehouseSync;
use Illuminate\Support\Facades\Schema;

/**
 * Roll up latest listing-push audit rows per order × channel for UI status / retry.
 */
class MarketplaceListingPushAuditSummary
{
    /**
     * @param  list<int>  $itemIds
     * @return array{status: ?string, error: ?string, last_at: ?string, success_count: int, failed_count: int}
     */
    public function summarizeChannelBatch(
        string $orderRef,
        string $trigger,
        string $channel,
        array $itemIds = [],
    ): array {
        $empty = [
            'status' => null,
            'error' => null,
            'last_at' => null,
            'success_count' => 0,
            'failed_count' => 0,
        ];

        if (! Schema::hasTable('marketplace_listing_stock_pushes') || $orderRef === '') {
            return $empty;
        }

        $channel = strtolower($channel);

        $latest = $this->baseQuery($orderRef, $trigger, $channel, $itemIds)
            ->orderByDesc('id')
            ->first();

        if ($latest === null) {
            return $empty;
        }

        $windowStart = $latest->created_at->copy()->subSeconds(90);

        $batch = $this->baseQuery($orderRef, $trigger, $channel, $itemIds)
            ->where('created_at', '>=', $windowStart)
            ->get();

        $failed = $batch->where('outcome', 'failed');
        $success = $batch->where('outcome', 'success');

        $error = null;
        if ($failed->isNotEmpty()) {
            $status = 'failed';
            $error = $failed->pluck('error_message')->filter()->first();
            if ($error === null || $error === '') {
                $error = $failed->pluck('response_snippet')->filter()->first();
            }
            if (is_string($error) && mb_strlen($error) > 240) {
                $error = mb_substr($error, 0, 240).'…';
            }
        } elseif ($success->isNotEmpty()) {
            $status = 'success';
        } else {
            $status = 'warning';
        }

        $lastAt = $latest->pushed_at ?? $latest->created_at;

        return [
            'status' => $status,
            'error' => is_string($error) && $error !== '' ? $error : null,
            'last_at' => $lastAt?->format('Y-m-d H:i'),
            'success_count' => $success->count(),
            'failed_count' => $failed->count(),
        ];
    }

    /**
     * Latest batch outcome for an order + trigger across all channels.
     *
     * @return array{status: ?string, error: ?string, last_at: ?string, success_count: int, failed_count: int}
     */
    public function summarizeTriggerBatch(string $orderRef, string $trigger): array
    {
        $empty = [
            'status' => null,
            'error' => null,
            'last_at' => null,
            'success_count' => 0,
            'failed_count' => 0,
        ];

        if (! Schema::hasTable('marketplace_listing_stock_pushes') || $orderRef === '') {
            return $empty;
        }

        $latest = MarketplaceListingStockPush::query()
            ->where('order_ref', $orderRef)
            ->where('trigger', $trigger)
            ->orderByDesc('id')
            ->first();

        if ($latest === null) {
            return $empty;
        }

        $windowStart = $latest->created_at->copy()->subSeconds(90);

        $batch = MarketplaceListingStockPush::query()
            ->where('order_ref', $orderRef)
            ->where('trigger', $trigger)
            ->where('created_at', '>=', $windowStart)
            ->get();

        $failed = $batch->where('outcome', 'failed');
        $success = $batch->where('outcome', 'success');

        $error = null;
        if ($failed->isNotEmpty()) {
            $status = 'failed';
            $error = $failed->pluck('error_message')->filter()->first();
        } elseif ($success->isNotEmpty()) {
            $status = 'success';
        } else {
            $status = 'warning';
        }

        $lastAt = $latest->pushed_at ?? $latest->created_at;

        return [
            'status' => $status,
            'error' => is_string($error) && $error !== '' ? $error : null,
            'last_at' => $lastAt?->format('Y-m-d H:i'),
            'success_count' => $success->count(),
            'failed_count' => $failed->count(),
        ];
    }

    /**
     * @return list<array{channel: string, label: string}>
     */
    public function distinctChannelsForWarehouse(int $warehouseId, MarketplaceListingPushTargetResolver $targets): array
    {
        $seen = [];
        $out = [];

        foreach ($targets->targetsForWarehouse($warehouseId) as $target) {
            $channel = strtolower((string) ($target['channel'] ?? ''));
            if ($channel === '' || isset($seen[$channel])) {
                continue;
            }
            $seen[$channel] = true;
            $out[] = [
                'channel' => $channel,
                'label' => $this->channelLabel($channel),
            ];
        }

        return $out;
    }

    public function channelLabel(string $channel): string
    {
        return match (strtolower($channel)) {
            MarketplaceWarehouseSync::CHANNEL_SHOPEE => 'Shopee',
            MarketplaceWarehouseSync::CHANNEL_TIKTOK => 'TikTok Shop',
            default => ucfirst($channel),
        };
    }

    /**
     * @param  list<int>  $itemIds
     */
    private function baseQuery(string $orderRef, string $trigger, string $channel, array $itemIds)
    {
        $query = MarketplaceListingStockPush::query()
            ->where('order_ref', $orderRef)
            ->where('trigger', $trigger)
            ->where('channel', $channel);

        if ($itemIds !== []) {
            $query->whereIn('item_id', $itemIds);
        }

        return $query;
    }
}