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
        $statuses = self::SHIPPED_STATUSES[$channel] ?? [];
        if ($statuses === [] || $orderRef === '') {
            return false;
        }

        foreach ([$order->order_status, $previousStatus] as $status) {
            if (in_array(MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($status), $statuses, true)) {
                return true;
            }
        }

        return Schema::hasTable('marketplace_webhook_events')
            && MarketplaceWebhookEvent::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->whereIn('order_status', $statuses)
                ->exists();
    }
}
