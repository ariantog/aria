<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * Persists trimmed Shopee get_shipping_parameter + ship_order body per order (and per package when split).
 */
class ShopeeShippingParameterSnapshot
{
    public const PACKAGE_KEY_UNSPLIT = '_unsplit';

    public function columnAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'shopee_shipping_parameter_snapshot');
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, mixed>  $decodedParameterBody  Full decodeShopResponse body for get_shipping_parameter
     * @param  array<string, mixed>|null  $ariaShipOrderBody
     */
    public function persistForShopeeOrder(
        string $orderSn,
        ?string $packageNumber,
        array $query,
        array $decodedParameterBody,
        ?array $ariaShipOrderBody,
        string $capturedVia = 'arrange',
    ): void {
        if (! $this->columnAvailable()) {
            return;
        }

        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return;
        }

        $packageNumber = filled($packageNumber) ? trim((string) $packageNumber) : null;
        if ($packageNumber === '') {
            $packageNumber = null;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderSn)
            ->orderByDesc('last_event_at')
            ->first();

        if ($order === null) {
            return;
        }

        $packageKey = $packageNumber ?? self::PACKAGE_KEY_UNSPLIT;
        $existing = is_array($order->shopee_shipping_parameter_snapshot)
            ? $order->shopee_shipping_parameter_snapshot
            : [];

        $packages = is_array($existing['packages'] ?? null) ? $existing['packages'] : [];

        $packages[$packageKey] = [
            'captured_at' => now()->toIso8601String(),
            'captured_via' => $capturedVia,
            'package_number' => $packageNumber,
            'query' => $query,
            'response' => $decodedParameterBody,
            'aria_ship_order_body' => $ariaShipOrderBody,
        ];

        $order->shopee_shipping_parameter_snapshot = [
            'packages' => $packages,
        ];
        $order->save();
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>|null
     */
    public function entryForPackage(?array $snapshot, ?string $packageNumber): ?array
    {
        if (! is_array($snapshot)) {
            return null;
        }

        $packages = $snapshot['packages'] ?? null;
        if (! is_array($packages)) {
            return null;
        }

        $packageNumber = filled($packageNumber) ? trim((string) $packageNumber) : null;
        if ($packageNumber === '') {
            $packageNumber = null;
        }

        $key = $packageNumber ?? self::PACKAGE_KEY_UNSPLIT;
        $entry = $packages[$key] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /**
     * Prefer unsplit entry; otherwise first saved package entry.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>|null
     */
    public function defaultDisplayEntry(?array $snapshot): ?array
    {
        $unsplit = $this->entryForPackage($snapshot, null);
        if ($unsplit !== null) {
            return $unsplit;
        }

        if (! is_array($snapshot)) {
            return null;
        }

        $packages = $snapshot['packages'] ?? null;
        if (! is_array($packages) || $packages === []) {
            return null;
        }

        $first = reset($packages);

        return is_array($first) ? $first : null;
    }

    public function loadSnapshotForOrderRef(string $orderRef): ?array
    {
        if (! $this->columnAvailable()) {
            return null;
        }

        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return null;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->orderByDesc('last_event_at')
            ->first();

        if ($order === null) {
            return null;
        }

        $snapshot = $order->shopee_shipping_parameter_snapshot;

        return is_array($snapshot) ? $snapshot : null;
    }
}