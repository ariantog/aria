<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Str;

/**
 * Manual Shopee listing push from Omnichannel → Returns (no RETURN post, no warehouse_item write).
 */
class OmnichannelReturnManualShopeeListingPush
{
    public function __construct(
        private OmnichannelPostSellLineResolver $lineResolver,
        private MarketplaceListingPushTargetResolver $targets,
        private MarketplaceListingStockPusher $pusher,
    ) {}

    /**
     * @param  list<array<string, mixed>>|null  $preloadedWarehouseTargets
     */
    public function canPush(MarketplaceChannelOrder $order, ?array $preloadedWarehouseTargets = null): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return false;
        }

        if ($this->lineResolver->persistedLinesForOrder($order) === []) {
            return false;
        }

        $targets = $preloadedWarehouseTargets ?? $this->targets->targetsForWarehouse((int) $order->aria_warehouse_id);
        $shopeeTargets = array_filter(
            $targets,
            static fn (array $target): bool => strtolower((string) ($target['channel'] ?? '')) === 'shopee',
        );

        return $shopeeTargets !== [];
    }

    /**
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function push(MarketplaceChannelOrder $order): array
    {
        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($warehouseId <= 0) {
            return ['pushed' => 0, 'skipped' => 0, 'errors' => ['Mapped warehouse is required.']];
        }

        $lines = $this->lineResolver->linesForOrder($order);
        if ($lines === []) {
            return ['pushed' => 0, 'skipped' => 0, 'errors' => ['No return line SKUs found in shadow/reservation.']];
        }

        return $this->pusher->pushManualShopeeForReturnLines(
            $lines,
            $warehouseId,
            (string) $order->order_ref,
        );
    }

    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>}  $stats
     */
    public function flashMessage(array $stats, string $orderRef): string
    {
        $pushed = (int) ($stats['pushed'] ?? 0);
        $skipped = (int) ($stats['skipped'] ?? 0);
        $errors = is_array($stats['errors'] ?? null) ? $stats['errors'] : [];

        $parts = ['Order '.Str::limit($orderRef, 80).':'];
        if ($pushed > 0) {
            $parts[] = $pushed.' Shopee location(s) pushed.';
        }
        if ($skipped > 0) {
            $parts[] = $skipped.' skipped.';
        }
        if ($errors !== []) {
            $shown = array_slice($errors, 0, 5);
            $parts[] = 'Errors: '.implode('; ', $shown);
            if (count($errors) > 5) {
                $parts[] = '(+'.(count($errors) - 5).' more)';
            }
        }
        if ($pushed === 0 && $skipped === 0 && $errors === []) {
            $parts[] = 'Nothing pushed — check Shopee item links and warehouse mapping.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>}  $stats
     */
    public function flashLevel(array $stats): string
    {
        $pushed = (int) ($stats['pushed'] ?? 0);
        $errors = is_array($stats['errors'] ?? null) ? $stats['errors'] : [];

        if ($pushed > 0 && $errors === []) {
            return 'success';
        }
        if ($pushed > 0) {
            return 'warning';
        }
        if ($errors !== []) {
            return 'error';
        }

        return 'warning';
    }
}