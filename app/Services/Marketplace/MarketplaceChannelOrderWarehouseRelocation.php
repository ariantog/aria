<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only log when Shopee pickup ingest moves platform_location_id / aria_warehouse_id on a channel order.
 */
class MarketplaceChannelOrderWarehouseRelocation
{
    public function __construct(
        private MarketplaceWebhookShopWarehouseResolver $shopWarehouseResolver,
    ) {}

    public function logColumnAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'warehouse_relocation_log');
    }

    public function recordPickupRelocation(
        MarketplaceChannelOrder $order,
        int $previousAriaWarehouseId,
        ?string $previousPlatformLocationId,
        int $newAriaWarehouseId,
        ?string $newPlatformLocationId,
        ?\DateTimeInterface $at = null,
    ): void {
        if (! $this->logColumnAvailable()) {
            return;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return;
        }

        if (! $this->isMeaningfulRelocation(
            $previousAriaWarehouseId,
            $previousPlatformLocationId,
            $newAriaWarehouseId,
            $newPlatformLocationId,
        )) {
            return;
        }

        $entry = [
            'at' => ($at ?? now())->format(\DateTimeInterface::ATOM),
            'prev_aria_warehouse_id' => $previousAriaWarehouseId > 0 ? $previousAriaWarehouseId : null,
            'prev_platform_location_id' => $this->normalizePlatformLocation($previousPlatformLocationId),
            'aria_warehouse_id' => $newAriaWarehouseId > 0 ? $newAriaWarehouseId : null,
            'platform_location_id' => $this->normalizePlatformLocation($newPlatformLocationId),
        ];

        /** @var list<array<string, mixed>>|null $existing */
        $existing = is_array($order->warehouse_relocation_log) ? $order->warehouse_relocation_log : [];
        $existing[] = $entry;
        $order->warehouse_relocation_log = $existing;
    }

    /**
     * @return array{
     *     latest_at: string|null,
     *     latest_at_formatted: string|null,
     *     from_aria_name: string|null,
     *     to_aria_name: string|null,
     *     from_platform_label: string|null,
     *     to_platform_label: string|null,
     *     entries: list<array<string, mixed>>,
     * }|null
     */
    public function displayForOrder(?MarketplaceChannelOrder $order): ?array
    {
        if ($order === null || ! $this->logColumnAvailable()) {
            return null;
        }

        /** @var list<array<string, mixed>>|null $log */
        $log = is_array($order->warehouse_relocation_log) ? $order->warehouse_relocation_log : [];
        if ($log === []) {
            return null;
        }

        $names = $this->resolveAriaWarehouseNames($log);
        $entries = [];
        foreach ($log as $row) {
            if (! is_array($row)) {
                continue;
            }
            $prevAria = (int) ($row['prev_aria_warehouse_id'] ?? 0);
            $newAria = (int) ($row['aria_warehouse_id'] ?? 0);
            $prevLoc = $this->normalizePlatformLocation($row['prev_platform_location_id'] ?? null);
            $newLoc = $this->normalizePlatformLocation($row['platform_location_id'] ?? null);
            $atRaw = $row['at'] ?? null;
            $at = is_string($atRaw) ? Carbon::parse($atRaw) : null;

            $entries[] = [
                'at' => $at?->toIso8601String(),
                'at_formatted' => $at?->format('Y-m-d H:i:s'),
                'from_aria_name' => $names[$prevAria] ?? ($prevAria > 0 ? 'Gudang #'.$prevAria : null),
                'to_aria_name' => $names[$newAria] ?? ($newAria > 0 ? 'Gudang #'.$newAria : null),
                'from_platform_label' => $this->platformLabel($prevLoc),
                'to_platform_label' => $this->platformLabel($newLoc),
            ];
        }

        if ($entries === []) {
            return null;
        }

        $latest = $entries[count($entries) - 1];

        return [
            'latest_at' => $latest['at'],
            'latest_at_formatted' => $latest['at_formatted'],
            'from_aria_name' => $latest['from_aria_name'],
            'to_aria_name' => $latest['to_aria_name'],
            'from_platform_label' => $latest['from_platform_label'],
            'to_platform_label' => $latest['to_platform_label'],
            'entries' => $entries,
        ];
    }

    /**
     * @return array{show_chip: bool, title: string}|null
     */
    /**
     * @return array{yes: bool, detail: string|null}
     */
    public function reportSummaryForOrder(MarketplaceChannelOrder $order): array
    {
        $display = $this->displayForOrder($order);
        if ($display === null) {
            return ['yes' => false, 'detail' => null];
        }

        $from = $display['from_aria_name'] ?? $display['from_platform_label'] ?? '?';
        $to = $display['to_aria_name'] ?? $display['to_platform_label'] ?? '?';

        return [
            'yes' => true,
            'detail' => sprintf('%s → %s', $from, $to),
        ];
    }

    public function applyHasRelocationLogFilter(Builder $query): void
    {
        if (! $this->logColumnAvailable()) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereNotNull('warehouse_relocation_log')
            ->where('warehouse_relocation_log', '!=', 'null')
            ->where('warehouse_relocation_log', '!=', '[]');
    }

    public function listChipForOrder(MarketplaceChannelOrder $order): ?array
    {
        $display = $this->displayForOrder($order);
        if ($display === null || empty($display['latest_at_formatted'])) {
            return null;
        }

        $from = $display['from_aria_name'] ?? $display['from_platform_label'] ?? '?';
        $to = $display['to_aria_name'] ?? $display['to_platform_label'] ?? '?';

        return [
            'show_chip' => true,
            'title' => sprintf(
                'Gudang berubah %s: %s → %s (ingest Shopee terbaru)',
                $display['latest_at_formatted'],
                $from,
                $to,
            ),
        ];
    }

    private function isMeaningfulRelocation(
        int $previousAriaWarehouseId,
        ?string $previousPlatformLocationId,
        int $newAriaWarehouseId,
        ?string $newPlatformLocationId,
    ): bool {
        $prevLoc = $this->normalizePlatformLocation($previousPlatformLocationId);
        $newLoc = $this->normalizePlatformLocation($newPlatformLocationId);

        $ariaMoved = $previousAriaWarehouseId > 0
            && $newAriaWarehouseId > 0
            && $previousAriaWarehouseId !== $newAriaWarehouseId;

        $locMoved = $prevLoc !== null
            && $newLoc !== null
            && $prevLoc !== $newLoc;

        return $ariaMoved || $locMoved;
    }

    private function normalizePlatformLocation(mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $normalized = strtoupper(trim((string) $value));

        return $normalized !== '' ? $normalized : null;
    }

    private function platformLabel(?string $locationId): ?string
    {
        if ($locationId === null) {
            return null;
        }

        return $locationId;
    }

    /**
     * @param  list<array<string, mixed>>  $log
     * @return array<int, string>
     */
    private function resolveAriaWarehouseNames(array $log): array
    {
        $ids = [];
        foreach ($log as $row) {
            if (! is_array($row)) {
                continue;
            }
            foreach (['prev_aria_warehouse_id', 'aria_warehouse_id'] as $key) {
                $id = (int) ($row[$key] ?? 0);
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $options = $this->shopWarehouseResolver->warehouseOptions();
        $map = [];
        foreach ($options as $option) {
            $wid = (int) ($option['id'] ?? 0);
            if ($wid > 0 && isset($ids[$wid])) {
                $map[$wid] = (string) ($option['name'] ?? $option['label'] ?? '');
            }
        }

        $missing = array_diff(array_keys($ids), array_keys($map));
        if ($missing !== []) {
            $fromDb = Addrbook::query()
                ->whereIn('id', $missing)
                ->pluck('name', 'id');
            foreach ($fromDb as $id => $name) {
                $map[(int) $id] = (string) $name;
            }
        }

        return $map;
    }
}