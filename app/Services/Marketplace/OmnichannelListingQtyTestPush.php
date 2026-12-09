<?php

namespace App\Services\Marketplace;

use App\Models\Item;

/**
 * Maintainer pilot: set / add / subtract listing qty (relative to Aria sellable for Δ modes).
 */
class OmnichannelListingQtyTestPush
{
    public function __construct(
        private MarketplaceListingStockPusher $pusher,
        private MarketplaceListingSellableCalculator $sellable,
    ) {}

    /**
     * @return array{
     *     target_qty: int,
     *     sellable_hint: int,
     *     pushed: int,
     *     skipped: int,
     *     errors: list<string>,
     *     audit_ids: list<int>,
     * }
     */
    public function push(
        Item $item,
        int $warehouseId,
        string $mode,
        int $amount,
        ?string $channelOnly = null,
    ): array {
        $sellableHint = $this->sellable->listingQtyForWarehouseItem((int) $item->id, $warehouseId);
        $targetQty = $this->resolveTargetQty($mode, $sellableHint, $amount);

        $stats = $this->pusher->pushPilotQtyAtWarehouse(
            $item,
            $warehouseId,
            $targetQty,
            $channelOnly,
            MarketplaceListingStockPusher::TRIGGER_SETTINGS_PILOT,
        );

        return [
            'target_qty' => $targetQty,
            'sellable_hint' => $sellableHint,
            'pushed' => (int) ($stats['pushed'] ?? 0),
            'skipped' => (int) ($stats['skipped'] ?? 0),
            'errors' => $stats['errors'] ?? [],
            'audit_ids' => $stats['audit_ids'] ?? [],
        ];
    }

    public function resolveTargetQty(string $mode, int $sellableHint, int $amount): int
    {
        $amount = max(0, $amount);
        $mode = strtolower(trim($mode));

        return match ($mode) {
            'add' => max(0, $sellableHint + $amount),
            'subtract' => max(0, $sellableHint - $amount),
            default => $amount,
        };
    }
}