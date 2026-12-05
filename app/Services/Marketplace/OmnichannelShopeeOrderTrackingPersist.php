<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * Writes Shopee logistics tracking onto marketplace_channel_orders after Minta AWB resolves resi.
 */
class OmnichannelShopeeOrderTrackingPersist
{
    /**
     * @param  array<string, string>  $trackingByOrderSn  order_sn => tracking_number
     */
    public function persistForShopChannel(string $channel, array $trackingByOrderSn): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            return;
        }

        $channel = strtolower(trim($channel));
        if ($channel === '' || $trackingByOrderSn === []) {
            return;
        }

        foreach ($trackingByOrderSn as $orderSn => $tracking) {
            $orderSn = trim((string) $orderSn);
            $tracking = trim((string) $tracking);
            if ($orderSn === '' || $tracking === '') {
                continue;
            }

            $tracking = mb_substr($tracking, 0, 128);

            $orders = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderSn)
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
        if ($current !== '' && strcasecmp($current, $tracking) !== 0) {
            return false;
        }

        if ($current === $tracking) {
            return false;
        }

        $order->tracking_number = $tracking;
        $order->save();

        return true;
    }
}