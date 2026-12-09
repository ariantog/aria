<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWarehouseSync;
use Illuminate\Support\Str;

/**
 * Manual Shopee + TikTok listing push from Omnichannel → Returns (no Jubelio APIs).
 */
class OmnichannelReturnManualMarketplaceListingPush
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
        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return false;
        }

        if ($this->lineResolver->persistedLinesForOrder($order) === []) {
            return false;
        }

        return $this->marketplaceTargetsForWarehouse((int) $order->aria_warehouse_id, $preloadedWarehouseTargets) !== [];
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

        return $this->pusher->pushManualMarketplaceListingForReturnLines(
            $lines,
            $warehouseId,
            (string) $order->order_ref,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * @param  list<array<string, mixed>>|null  $preloadedWarehouseTargets
     * @return list<array<string, mixed>>
     */
    private function marketplaceTargetsForWarehouse(int $warehouseId, ?array $preloadedWarehouseTargets = null): array
    {
        $all = $preloadedWarehouseTargets ?? $this->targets->targetsForWarehouse($warehouseId);

        return array_values(array_filter(
            $all,
            static fn (array $target): bool => in_array(
                strtolower((string) ($target['channel'] ?? '')),
                [
                    MarketplaceWarehouseSync::CHANNEL_SHOPEE,
                    MarketplaceWarehouseSync::CHANNEL_TIKTOK,
                ],
                true,
            ),
        ));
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
            $parts[] = $pushed.' Shopee/TikTok listing location(s) pushed.';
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
            $parts[] = 'Nothing pushed — check Shopee/TikTok item links and warehouse mapping.';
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