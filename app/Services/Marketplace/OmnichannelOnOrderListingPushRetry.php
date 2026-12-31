<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceWarehouseSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Retries failed on_order cross-channel listing pushes so a shop does not stay on a wrong number
 * until the next order for that SKU.
 *
 * - Only while the listing sync switch is on.
 * - A target (item + channel + shop + location) is retried only when its LATEST push is a failure.
 * - Each retry sends Aria's sellable qty as it is at that moment (never the number of the failed push).
 * - At most {@see MAX_RETRIES} retries per target inside {@see WINDOW_HOURS}, with a growing wait.
 */
class OmnichannelOnOrderListingPushRetry
{
    public const MAX_RETRIES = 3;

    public const WINDOW_HOURS = 24;

    /** Minutes to wait after the latest failure before retry 1, 2, 3. */
    public const WAIT_MINUTES = [5, 15, 60];

    public function __construct(
        private OmnichannelOnOrderListingSyncSettings $syncSettings,
        private MarketplaceListingPushTargetResolver $targets,
        private MarketplaceListingStockPusher $pusher,
    ) {}

    public function enabled(): bool
    {
        return $this->syncSettings->crossChannelEnabled()
            && Schema::hasTable('marketplace_listing_stock_pushes');
    }

    /**
     * @return array{candidates: int, retried: int, succeeded: int, failed: int, waiting: int, gave_up: int, unresolved: int, lines: list<array<string, mixed>>}
     */
    public function run(int $limit = 50, bool $dryRun = false): array
    {
        $stats = ['candidates' => 0, 'retried' => 0, 'succeeded' => 0, 'failed' => 0, 'waiting' => 0, 'gave_up' => 0, 'unresolved' => 0, 'lines' => []];

        if (! $this->enabled()) {
            return $stats;
        }

        $since = Carbon::now()->subHours(self::WINDOW_HOURS);
        $triggers = [
            MarketplaceListingStockPusher::TRIGGER_ON_ORDER_CROSS_CHANNEL_RESERVE,
            MarketplaceListingStockPusher::TRIGGER_ON_ORDER_CROSS_CHANNEL_RETRY,
            MarketplaceListingStockPusher::TRIGGER_FLEXI_STAGING_MOVE_BACK,
        ];

        $failedTargets = MarketplaceListingStockPush::query()
            ->whereIn('trigger', $triggers)
            ->where('outcome', 'failed')
            ->where('created_at', '>=', $since)
            ->orderBy('id')
            ->get(['id', 'item_id', 'channel', 'shop_ref', 'platform_location_id', 'order_ref'])
            ->groupBy(fn (MarketplaceListingStockPush $row) => implode('|', [
                (int) $row->item_id,
                strtolower((string) $row->channel),
                (string) $row->shop_ref,
                (string) $row->platform_location_id,
            ]));

        foreach ($failedTargets as $rows) {
            if ($stats['retried'] >= $limit) {
                break;
            }

            /** @var MarketplaceListingStockPush $first */
            $first = $rows->first();
            $scope = fn () => MarketplaceListingStockPush::query()
                ->where('item_id', (int) $first->item_id)
                ->where('channel', (string) $first->channel)
                ->where('shop_ref', (string) $first->shop_ref)
                ->where('platform_location_id', (string) $first->platform_location_id);

            // Any later push to this target (whatever triggered it) already carried Aria's number.
            $latest = $scope()->whereIn('outcome', ['success', 'failed'])->orderByDesc('id')->first();
            if ($latest === null || $latest->outcome !== 'failed') {
                continue;
            }

            $stats['candidates']++;
            $line = [
                'item_id' => (int) $first->item_id,
                'channel' => (string) $first->channel,
                'shop_ref' => (string) $first->shop_ref,
                'platform_location_id' => (string) $first->platform_location_id,
                'order_ref' => $latest->order_ref,
            ];

            $retriesDone = $scope()
                ->where('trigger', MarketplaceListingStockPusher::TRIGGER_ON_ORDER_CROSS_CHANNEL_RETRY)
                ->where('created_at', '>=', $since)
                ->count();
            if ($retriesDone >= self::MAX_RETRIES) {
                $stats['gave_up']++;
                $stats['lines'][] = $line + ['result' => 'gave_up'];

                continue;
            }

            $waitMinutes = self::WAIT_MINUTES[$retriesDone] ?? 60;
            if ($latest->created_at !== null && $latest->created_at->gt(Carbon::now()->subMinutes($waitMinutes))) {
                $stats['waiting']++;
                $stats['lines'][] = $line + ['result' => 'waiting'];

                continue;
            }

            $item = Item::query()->find((int) $first->item_id);
            $target = $this->resolveTarget($line);
            if ($item === null || $target === null) {
                $stats['unresolved']++;
                $stats['lines'][] = $line + ['result' => 'unresolved'];

                continue;
            }

            if ($dryRun) {
                $stats['lines'][] = $line + ['result' => 'would_retry', 'retry_no' => $retriesDone + 1];

                continue;
            }

            $result = $this->pusher->pushOnOrderCrossChannelRetryTarget(
                $item,
                $target,
                filled($latest->order_ref) ? (string) $latest->order_ref : null,
            );
            $stats['retried']++;
            $ok = (int) ($result['pushed'] ?? 0) > 0;
            $stats[$ok ? 'succeeded' : 'failed']++;
            $stats['lines'][] = $line + ['result' => $ok ? 'succeeded' : 'failed', 'retry_no' => $retriesDone + 1];
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}|null
     */
    private function resolveTarget(array $line): ?array
    {
        if (! Schema::hasTable('marketplace_warehouse_syncs')) {
            return null;
        }

        $warehouseIds = MarketplaceWarehouseSync::query()
            ->where('channel', $line['channel'])
            ->where('shop_ref', $line['shop_ref'])
            ->pluck('warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $matches = [];
        foreach ($warehouseIds as $warehouseId) {
            foreach ($this->targets->targetsForWarehouse($warehouseId) as $target) {
                if (strtolower((string) $target['channel']) === strtolower((string) $line['channel'])
                    && (string) $target['shop_ref'] === (string) $line['shop_ref']
                    && (string) $target['platform_location_id'] === (string) $line['platform_location_id']) {
                    $matches[(int) $target['warehouse_id']] = $target;
                }
            }
        }

        // Ambiguous (same shop + location mapped to two gudang) — do not guess which number to send.
        return count($matches) === 1 ? array_values($matches)[0] : null;
    }
}
