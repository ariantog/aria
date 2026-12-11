<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only log when Shopee pickup ingest moves platform_location_id / aria_warehouse_id on a channel order.
 *
 * Optional `before_json` / `after_json` on each entry are **temporary maintainer audit** slices only
 * (aggressively trimmed, size-capped). Planned removal or export elsewhere once ops no longer need
 * inline JSON on `marketplace_channel_orders` — use {@see stripProofJsonFromLog} / artisan purge.
 */
class MarketplaceChannelOrderWarehouseRelocation
{
    /** Max encoded bytes per log entry (relocation facts + proof JSON). */
    private const MAX_LOG_ENTRY_JSON_BYTES = 12_288;

    private const MAX_SHOPEE_LOCATION_IDS = 24;

    private const MAX_SHOPEE_PACKAGES = 12;

    private const MAX_LOCS_PER_PACKAGE = 8;

    public function __construct(
        private MarketplaceWebhookShopWarehouseResolver $shopWarehouseResolver,
    ) {}

    public function logColumnAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'warehouse_relocation_log');
    }

    /**
     * @param  array{
     *     ingest_payload?: array<string, mixed>|null,
     *     prev_platform_warehouse_id?: string|null,
     *     new_platform_warehouse_id?: string|null,
     * }  $proofContext
     */
    public function recordPickupRelocation(
        MarketplaceChannelOrder $order,
        int $previousAriaWarehouseId,
        ?string $previousPlatformLocationId,
        int $newAriaWarehouseId,
        ?string $newPlatformLocationId,
        ?\DateTimeInterface $at = null,
        array $proofContext = [],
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

        $prevPlatformWh = $this->normalizePlatformWarehouseId($proofContext['prev_platform_warehouse_id'] ?? null);
        $newPlatformWh = $this->normalizePlatformWarehouseId($proofContext['new_platform_warehouse_id'] ?? null);
        /** @var array<string, mixed>|null $ingestPayload */
        $ingestPayload = $proofContext['ingest_payload'] ?? null;
        if (! is_array($ingestPayload)) {
            $ingestPayload = null;
        }

        $entry = [
            'at' => ($at ?? now())->format(\DateTimeInterface::ATOM),
            'prev_aria_warehouse_id' => $previousAriaWarehouseId > 0 ? $previousAriaWarehouseId : null,
            'prev_platform_location_id' => $this->normalizePlatformLocation($previousPlatformLocationId),
            'aria_warehouse_id' => $newAriaWarehouseId > 0 ? $newAriaWarehouseId : null,
            'platform_location_id' => $this->normalizePlatformLocation($newPlatformLocationId),
            'before_json' => $this->buildProofSnapshot(
                $previousAriaWarehouseId,
                $previousPlatformLocationId,
                $prevPlatformWh,
                null,
            ),
            'after_json' => $this->buildProofSnapshot(
                $newAriaWarehouseId,
                $newPlatformLocationId,
                $newPlatformWh,
                $ingestPayload,
            ),
        ];
        $entry = $this->applyEntryProofSizeCap($entry);

        /** @var list<array<string, mixed>>|null $existing */
        $existing = is_array($order->warehouse_relocation_log) ? $order->warehouse_relocation_log : [];
        $existing[] = $entry;
        $order->warehouse_relocation_log = $existing;
    }

    /**
     * @param  list<array<string, mixed>>  $log
     * @return list<array<string, mixed>>
     */
    public function stripProofJsonFromLog(array $log): array
    {
        $out = [];
        foreach ($log as $row) {
            if (! is_array($row)) {
                continue;
            }
            unset($row['before_json'], $row['after_json'], $row['proof_json_omitted']);
            $out[] = $row;
        }

        return $out;
    }

    public function logContainsProofJson(array $log): bool
    {
        foreach ($log as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (array_key_exists('before_json', $row) || array_key_exists('after_json', $row)) {
                return true;
            }
        }

        return false;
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

            $beforeJson = is_array($row['before_json'] ?? null) ? $row['before_json'] : null;
            $afterJson = is_array($row['after_json'] ?? null) ? $row['after_json'] : null;

            $pickupBefore = $this->pickupProofSummaryLabel($beforeJson);
            $pickupAfter = $this->pickupProofSummaryLabel($afterJson);

            $entries[] = [
                'at' => $at?->toIso8601String(),
                'at_formatted' => $at?->format('Y-m-d H:i:s'),
                'from_aria_name' => $names[$prevAria] ?? ($prevAria > 0 ? 'Gudang #'.$prevAria : null),
                'to_aria_name' => $names[$newAria] ?? ($newAria > 0 ? 'Gudang #'.$newAria : null),
                'from_platform_label' => $this->platformLabel($prevLoc),
                'to_platform_label' => $this->platformLabel($newLoc),
                'pickup_proof_before' => $pickupBefore,
                'pickup_proof_after' => $pickupAfter,
                'pickup_proof_changed' => $pickupBefore !== null
                    && $pickupAfter !== null
                    && $pickupBefore !== $pickupAfter,
                'before_json' => $beforeJson,
                'after_json' => $afterJson,
                'has_proof_json' => $beforeJson !== null || $afterJson !== null,
                'proof_json_omitted' => (bool) ($row['proof_json_omitted'] ?? false),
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

    private function normalizePlatformWarehouseId(mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * Trimmed fulfilment/pickup proof: Aria warehouse keys only on {@see buildProofSnapshot} “before”;
     * optional minimal Shopee location ids on “after” (no catalog fields).
     *
     * @param  array<string, mixed>|null  $ingestPayload
     * @return array<string, mixed>
     */
    public function buildProofSnapshot(
        ?int $ariaWarehouseId,
        ?string $platformLocationId,
        ?string $platformWarehouseId,
        ?array $ingestPayload = null,
    ): array {
        $snapshot = [
            'aria_warehouse_id' => $ariaWarehouseId !== null && $ariaWarehouseId > 0 ? $ariaWarehouseId : null,
            'platform_location_id' => $this->normalizePlatformLocation($platformLocationId),
            'platform_warehouse_id' => $this->normalizePlatformWarehouseId($platformWarehouseId),
        ];

        $shopee = $this->trimShopeeWarehouseSliceFromPayload($ingestPayload);
        if ($shopee !== []) {
            $snapshot['shopee'] = $shopee;
        }

        return array_filter($snapshot, fn ($v) => $v !== null && $v !== []);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function applyEntryProofSizeCap(array $entry): array
    {
        $encoded = json_encode($entry, JSON_UNESCAPED_UNICODE);
        if ($encoded !== false && strlen($encoded) <= self::MAX_LOG_ENTRY_JSON_BYTES) {
            return $entry;
        }

        if (isset($entry['after_json']['shopee'])) {
            unset($entry['after_json']['shopee']);
            $entry['after_json'] = array_filter($entry['after_json'], fn ($v) => $v !== null && $v !== []);
        }

        $encoded = json_encode($entry, JSON_UNESCAPED_UNICODE);
        if ($encoded !== false && strlen($encoded) <= self::MAX_LOG_ENTRY_JSON_BYTES) {
            return $entry;
        }

        unset($entry['before_json'], $entry['after_json']);
        $entry['proof_json_omitted'] = true;

        return $entry;
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     */
    private function pickupProofSummaryLabel(?array $snapshot): ?string
    {
        if ($snapshot === null || $snapshot === []) {
            return null;
        }

        $parts = [];
        if (filled($snapshot['platform_location_id'] ?? null)) {
            $parts[] = (string) $snapshot['platform_location_id'];
        }
        if (filled($snapshot['platform_warehouse_id'] ?? null)) {
            $parts[] = 'WH:'.(string) $snapshot['platform_warehouse_id'];
        }

        $shopee = is_array($snapshot['shopee'] ?? null) ? $snapshot['shopee'] : [];
        foreach ($shopee['product_location_ids'] ?? [] as $loc) {
            if (is_string($loc) && $loc !== '') {
                $parts[] = $loc;
            }
        }
        foreach ($shopee['packages'] ?? [] as $package) {
            if (! is_array($package)) {
                continue;
            }
            $n = trim((string) ($package['n'] ?? ''));
            $locs = is_array($package['locs'] ?? null) ? $package['locs'] : [];
            $locStr = implode(',', array_filter($locs, fn ($l) => is_string($l) && $l !== ''));
            if ($n !== '' && $locStr !== '') {
                $parts[] = $n.':'.$locStr;
            } elseif ($locStr !== '') {
                $parts[] = $locStr;
            }
        }

        $parts = array_values(array_unique($parts));

        return $parts !== [] ? implode(' · ', $parts) : null;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function trimShopeeWarehouseSliceFromPayload(?array $payload): array
    {
        if ($payload === null || $payload === []) {
            return [];
        }

        [$pushData, $orderRow] = ShopeeOrderPickupLocation::payloadSlices($payload);
        $row = is_array($orderRow) && $orderRow !== [] ? $orderRow : $pushData;
        if ($row === []) {
            return [];
        }

        $locationIds = $this->collectProductLocationIdStrings($row);
        $slice = [];
        if ($locationIds !== []) {
            $slice['product_location_ids'] = array_slice($locationIds, 0, self::MAX_SHOPEE_LOCATION_IDS);
        }

        $packages = [];
        if (isset($row['package_list']) && is_array($row['package_list'])) {
            $packages = $this->trimPackageListForProof($row['package_list']);
        }

        if ($packages !== []) {
            $slice['packages'] = array_slice($packages, 0, self::MAX_SHOPEE_PACKAGES);
        }

        return $slice;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function collectProductLocationIdStrings(array $row): array
    {
        $ids = [];
        $this->appendLocationIds($ids, $row['product_location_id'] ?? null);

        if (isset($row['item_list']) && is_array($row['item_list'])) {
            foreach ($row['item_list'] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $this->appendLocationIds($ids, $item['product_location_id'] ?? null);
            }
        }

        if (isset($row['package_list']) && is_array($row['package_list'])) {
            foreach ($row['package_list'] as $package) {
                if (! is_array($package) || ! is_array($package['item_list'] ?? null)) {
                    continue;
                }
                foreach ($package['item_list'] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $this->appendLocationIds($ids, $item['product_location_id'] ?? null);
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<string>  $ids
     */
    private function appendLocationIds(array &$ids, mixed $value): void
    {
        $normalized = $this->trimProductLocationValue($value);
        if ($normalized === null) {
            return;
        }

        if (is_array($normalized)) {
            foreach ($normalized as $piece) {
                if (is_string($piece) && $piece !== '') {
                    $ids[] = $piece;
                }
            }

            return;
        }

        if (is_string($normalized) && $normalized !== '') {
            $ids[] = $normalized;
        }
    }

    /**
     * @param  list<mixed>  $packages
     * @return list<array{n: string, locs: list<string>}>
     */
    private function trimPackageListForProof(array $packages): array
    {
        $out = [];
        foreach ($packages as $package) {
            if (! is_array($package)) {
                continue;
            }
            $locs = [];
            if (isset($package['item_list']) && is_array($package['item_list'])) {
                foreach ($package['item_list'] as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $this->appendLocationIds($locs, $item['product_location_id'] ?? null);
                    if (count($locs) >= self::MAX_LOCS_PER_PACKAGE) {
                        break;
                    }
                }
            }
            $locs = array_values(array_unique($locs));
            if ($locs === []) {
                continue;
            }

            $packageNumber = mb_substr(trim((string) ($package['package_number'] ?? '')), 0, 64);
            $entry = [
                'locs' => array_slice($locs, 0, self::MAX_LOCS_PER_PACKAGE),
            ];
            if ($packageNumber !== '') {
                $entry['n'] = $packageNumber;
            }
            $out[] = $entry;
        }

        return $out;
    }

    private function trimProductLocationValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $piece) {
                if (is_string($piece) && trim($piece) !== '') {
                    $normalized[] = strtoupper(trim($piece));
                } elseif (is_int($piece)) {
                    $normalized[] = (string) $piece;
                } elseif (is_string($piece) && ctype_digit(trim($piece))) {
                    $normalized[] = trim($piece);
                }
            }

            return $normalized !== [] ? $normalized : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            if (str_starts_with($trimmed, '[')) {
                try {
                    $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        return $this->trimProductLocationValue($decoded);
                    }
                } catch (\JsonException) {
                    // keep string below
                }
            }

            return strtoupper($trimmed);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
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
