<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use Illuminate\Support\Facades\Schema;

/**
 * Has the marketplace reported this parcel as shipped at any point? Used where Aria has no AWB scan and
 * no "Sudah diserahkan kurir": such an order still left the warehouse, so its reserved units must not go
 * back to warehouse_item.quantity by themselves — only Returns → Verify brings them back.
 *
 * This is about stock only. It does NOT open the post-sell gate: the cron posts from Siap Kirim only.
 *
 * Evidence: the status before the current save, the current status, or any stored webhook event
 * (kept for marketplace.webhook.events_retention_days, 90 by default).
 */
class MarketplaceOrderShippedEvidence
{
    /** @var array<string, list<string>> */
    private const SHIPPED_STATUSES = [
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE => ['SHIPPED', 'TO_CONFIRM_RECEIVE', 'TO_RETURN', 'COMPLETED'],
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK => ['PARTIALLY_SHIPPING', 'IN_TRANSIT', 'DELIVERED', 'COMPLETED'],
    ];

    public function reportedShipped(MarketplaceChannelOrder $order, ?string $previousStatus = null): bool
    {
        $channel = strtolower(trim((string) $order->channel));
        $orderRef = trim((string) $order->order_ref);
        $statuses = self::shippedStatuses($channel);
        if ($statuses === [] || $orderRef === '') {
            return false;
        }

        if (self::statusIsShipped($channel, $order->order_status) || self::statusIsShipped($channel, $previousStatus)) {
            return true;
        }

        return Schema::hasTable('marketplace_webhook_events')
            && MarketplaceWebhookEvent::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->whereIn('order_status', $statuses)
                ->exists();
    }

    /** @return list<string> */
    public static function shippedStatuses(string $channel): array
    {
        return self::SHIPPED_STATUSES[strtolower(trim($channel))] ?? [];
    }

    public static function statusIsShipped(string $channel, ?string $status): bool
    {
        return in_array(
            MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($status),
            self::shippedStatuses($channel),
            true,
        );
    }
}
