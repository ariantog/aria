<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;

/**
 * Has the marketplace reported this parcel as shipped at any point? Used where Aria has no AWB scan and
 * no "Sudah diserahkan kurir": such an order still left the warehouse, so its reserved units must not go
 * back to warehouse_item.quantity by themselves — only Returns → Verify brings them back.
 *
 * A shipped status also opens the post-sell gate (ari, 2027-01-02): the cron posts the SELL of an order
 * that left, scanned in Aria or not ({@see MarketplaceChannelOrderWorkflowResolver::orderLeftWarehouseForSellPosting()}).
 *
 * Evidence: the status before the current save, the current status, or any stored webhook event
 * (kept for marketplace.webhook.events_retention_days, 90 by default). A pickup time that the marketplace
 * gives when Aria asks ({@see MarketplaceRemoteOrderReader}) is stored as such an event too.
 */
class MarketplaceOrderShippedEvidence
{
    public const PICKUP_EVENT_TYPE = 'courier_pickup_time';

    /** @var array<string, list<string>> */
    private const SHIPPED_STATUSES = [
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE => ['SHIPPED', 'TO_CONFIRM_RECEIVE', 'TO_RETURN', 'COMPLETED'],
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK => ['PARTIALLY_SHIPPING', 'IN_TRANSIT', 'DELIVERED', 'COMPLETED'],
    ];

    public function reportedShipped(MarketplaceChannelOrder $order, ?string $previousStatus = null): bool
    {
        $channel = strtolower(trim((string) $order->channel));
        $orderRef = trim((string) $order->order_ref);
        if (self::shippedStatuses($channel) === [] || $orderRef === '') {
            return false;
        }

        return self::statusIsShipped($channel, $order->order_status)
            || self::statusIsShipped($channel, $previousStatus)
            || $this->shippedEventStored($channel, $orderRef);
    }

    private function shippedEventStored(string $channel, string $orderRef): bool
    {
        return Schema::hasTable('marketplace_webhook_events')
            && MarketplaceWebhookEvent::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->whereIn('order_status', self::shippedStatuses($channel))
                ->exists();
    }

    /**
     * The marketplace knows when the courier took the parcel, but its "shipped" push never reached Aria.
     * Stored under the pickup time, so it stays before the cancel in the order's history.
     */
    public function rememberPickup(MarketplaceChannelOrder $order, CarbonInterface $pickedUpAt): void
    {
        $channel = strtolower(trim((string) $order->channel));
        $orderRef = trim((string) $order->order_ref);
        if (self::shippedStatuses($channel) === []
            || ! Schema::hasTable('marketplace_webhook_events')
            || $this->shippedEventStored($channel, $orderRef)) {
            return;
        }

        MarketplaceWebhookEvent::query()->firstOrCreate(
            ['idempotency_key' => $channel.':'.self::PICKUP_EVENT_TYPE.':'.$orderRef],
            [
                'channel' => $channel,
                'event_type' => self::PICKUP_EVENT_TYPE,
                'shop_ref' => filled($order->shop_ref) ? (string) $order->shop_ref : null,
                'order_ref' => $orderRef,
                'order_status' => $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE ? 'SHIPPED' : 'IN_TRANSIT',
                'signature_ok' => true,
                'payload' => ['source' => 'aria_'.self::PICKUP_EVENT_TYPE, 'picked_up_at' => $pickedUpAt->getTimestamp()],
                'received_at' => $pickedUpAt,
            ],
        );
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
