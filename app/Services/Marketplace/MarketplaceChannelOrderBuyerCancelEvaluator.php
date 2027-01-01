<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use Illuminate\Support\Facades\Schema;

/**
 * Non-terminal marketplace cancel-in-progress vs post-AWB Request Batal (Dec 25 omnichannel flow).
 */
class MarketplaceChannelOrderBuyerCancelEvaluator
{
    /**
     * `event_type` of the row Aria stores when it read the request flag from TikTok itself (cancellation
     * webhook, Terima / Tolak, scan, reconcile cron). Stored order detail can only ever add the flag, so
     * without this row a rejected or withdrawn request would stay "Request batal" for good.
     */
    public const TIKTOK_CANCEL_SYNC_EVENT_TYPE = 'buyer_cancel_sync';

    /** TikTok / Tokopedia statuses in which the parcel has not been handed to the courier yet. */
    private const TIKTOK_PRE_SHIP_STATUSES = ['AWAITING_SHIPMENT', 'AWAITING_COLLECTION'];

    public function __construct(
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private TikTokPostShipReturnDetector $tikTokPostShipReturnDetector,
    ) {}

    public function shopeeCancelInProgress(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        return MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status) === 'IN_CANCEL';
    }

    public function tiktokBuyerCancelRequestActive(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return false;
        }

        $status = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);
        if ($status !== ''
            && $this->statusPresenter->isTerminalCancelledStatus(
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                $status,
            )) {
            return false;
        }

        return $this->tiktokStoredBuyerCancelFlag($order);
    }

    /**
     * The stored request flag, whatever the order status. Newest first: what Aria read from TikTok itself
     * decides, unless an order detail that arrived after it carries the request again.
     */
    public function tiktokStoredBuyerCancelFlag(MarketplaceChannelOrder $order): bool
    {
        $events = $this->recentTikTokEvents($order);

        foreach ($events as $event) {
            $payload = is_array($event->payload) ? $event->payload : [];

            if ((string) $event->event_type === self::TIKTOK_CANCEL_SYNC_EVENT_TYPE) {
                return $this->isTruthyFlag($payload['data']['buyer_cancel_requested'] ?? null);
            }

            $detail = $this->tikTokPostShipReturnDetector->extractOrderDetailFromPayload($payload);
            if ($detail !== null && $this->tiktokDetailRowHasBuyerCancelRequest($detail)) {
                return true;
            }
        }

        $detail = $this->tikTokPostShipReturnDetector->resolveOrderDetailRow($order);
        if ($detail !== null && $this->tiktokDetailRowHasBuyerCancelRequest($detail)) {
            return true;
        }

        $latest = $events->first();

        return $latest !== null && $this->webhookPayloadHasBuyerCancelRequest($latest->payload);
    }

    /**
     * @param  array<string, mixed>  $orderRow  First order of TikTok Get Order Detail.
     */
    public function tiktokDetailRowHasBuyerCancelRequest(array $orderRow): bool
    {
        return $this->isTruthyFlag($orderRow['is_buyer_request_cancel'] ?? null);
    }

    public function cancelInProgressNonTerminal(MarketplaceChannelOrder $order): bool
    {
        return $this->shopeeCancelInProgress($order)
            || $this->tiktokBuyerCancelRequestActive($order);
    }

    /**
     * A request the seller still has to answer while the parcel is in the gudang. It counts whatever the SELL
     * state: the cron posts the SELL minutes after the scan, long before the courier comes. Shopee only sets
     * IN_CANCEL before shipping; TikTok keeps the flag in old order detail, so its status must be pre-ship too.
     */
    public function requestOpenBeforeShipping(MarketplaceChannelOrder $order): bool
    {
        if ($this->shopeeCancelInProgress($order)) {
            return true;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return false;
        }

        $status = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);

        return in_array($status, self::TIKTOK_PRE_SHIP_STATUSES, true)
            && $this->tiktokBuyerCancelRequestActive($order);
    }

    public function qualifiesForRequestBatal(
        MarketplaceChannelOrder $order,
        MarketplaceChannelOrderOpsBucket $opsBucket,
    ): bool {
        return $this->cancelInProgressNonTerminal($order);
    }

    /**
     * @return \Illuminate\Support\Collection<int, MarketplaceWebhookEvent> Newest first.
     */
    private function recentTikTokEvents(MarketplaceChannelOrder $order): \Illuminate\Support\Collection
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '' || ! Schema::hasTable('marketplace_webhook_events')) {
            return collect();
        }

        return MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get(['id', 'event_type', 'payload']);
    }

    private function webhookPayloadHasBuyerCancelRequest(mixed $payload): bool
    {
        $payload = is_array($payload) ? $payload : [];
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        foreach ([$data, $payload] as $chunk) {
            if ($chunk !== [] && $this->isTruthyFlag($chunk['is_buyer_request_cancel'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function isTruthyFlag(mixed $value): bool
    {
        if ($value === true || $value === 1 || $value === '1') {
            return true;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['true', 'yes'], true);
        }

        return false;
    }
}
