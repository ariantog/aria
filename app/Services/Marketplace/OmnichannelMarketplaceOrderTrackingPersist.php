<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

/**
 * Writes marketplace logistics tracking onto marketplace_channel_orders (Minta AWB / scan backfill).
 */
class OmnichannelMarketplaceOrderTrackingPersist
{
    public function __construct(
        private TikTokShopOpenApiService $tikTokOpenApi,
    ) {}

    /**
     * @param  array<string, string>  $trackingByOrderRef  order_ref / order_sn => tracking_number
     */
    public function persistForShopChannel(string $channel, array $trackingByOrderRef): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            return;
        }

        $channel = strtolower(trim($channel));
        if ($channel === '' || $trackingByOrderRef === []) {
            return;
        }

        foreach ($trackingByOrderRef as $orderRef => $tracking) {
            $orderRef = trim((string) $orderRef);
            $tracking = trim((string) $tracking);
            if ($orderRef === '' || $tracking === '') {
                continue;
            }

            $tracking = mb_substr($tracking, 0, 128);

            $orders = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->orderByDesc('last_event_at')
                ->get();

            foreach ($orders as $order) {
                $this->applyTrackingIfAllowed($order, $tracking);
            }
        }
    }

    /**
     * @param  list<array{order_sn: string, package_number?: string, tracking_number?: string}>  $orderList
     * @return array<string, string>
     */
    public function trackingByOrderSnFromOrderList(array $orderList): array
    {
        $map = [];
        foreach ($orderList as $row) {
            $sn = trim((string) ($row['order_sn'] ?? ''));
            $tracking = trim((string) ($row['tracking_number'] ?? ''));
            if ($sn === '' || $tracking === '') {
                continue;
            }
            if (! isset($map[$sn])) {
                $map[$sn] = $tracking;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>|null  $orderDetailApi
     */
    public function trackingFromTikTokOrderDetail(?array $orderDetailApi, string $orderId): string
    {
        $order = $this->tikTokOpenApi->extractFirstOrder($orderDetailApi) ?? [];
        $orderId = trim($orderId !== '' ? $orderId : (string) ($order['id'] ?? ''));

        $candidates = [
            $order['tracking_number'] ?? null,
        ];

        $packages = $order['packages'] ?? $order['package_list'] ?? [];
        if (is_array($packages)) {
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                $candidates[] = $package['tracking_number'] ?? null;
            }
        }

        foreach ($candidates as $value) {
            $tracking = trim((string) $value);
            if ($tracking !== '') {
                return mb_substr($tracking, 0, 128);
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>|null  $shippingDocJson
     */
    public function trackingFromTikTokPackageShippingDocument(?array $shippingDocJson): string
    {
        if ($shippingDocJson === null) {
            return '';
        }

        $data = $shippingDocJson['data'] ?? [];
        if (! is_array($data)) {
            return '';
        }

        foreach (['tracking_number', 'tracking_no'] as $key) {
            $tracking = trim((string) ($data[$key] ?? ''));
            if ($tracking !== '') {
                return mb_substr($tracking, 0, 128);
            }
        }

        return '';
    }

    public function persistTikTokOrderTracking(string $orderRef, string $tracking): void
    {
        $this->persistForShopChannel(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, [
            $orderRef => $tracking,
        ]);
    }

    public function applyTrackingIfAllowed(MarketplaceChannelOrder $order, string $tracking): bool
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            return false;
        }

        $tracking = mb_substr(trim($tracking), 0, 128);
        if ($tracking === '') {
            return false;
        }

        $current = trim((string) ($order->tracking_number ?? ''));
        if ($current !== '' && ! OmnichannelTrackingCompare::matches($current, $tracking)) {
            return false;
        }

        if ($current !== '' && OmnichannelTrackingCompare::matches($current, $tracking)) {
            return false;
        }

        $order->tracking_number = $tracking;
        $order->save();

        return true;
    }
}