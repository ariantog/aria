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

        $detail = $this->tikTokPostShipReturnDetector->resolveOrderDetailRow($order);
        if ($detail !== null && $this->isTruthyFlag($detail['is_buyer_request_cancel'] ?? null)) {
            return true;
        }

        return $this->latestWebhookBuyerCancelRequest($order);
    }

    public function cancelInProgressNonTerminal(MarketplaceChannelOrder $order): bool
    {
        return $this->shopeeCancelInProgress($order)
            || $this->tiktokBuyerCancelRequestActive($order);
    }

    public function qualifiesForRequestBatal(
        MarketplaceChannelOrder $order,
        MarketplaceChannelOrderOpsBucket $opsBucket,
    ): bool {
        if (! $this->cancelInProgressNonTerminal($order)) {
            return false;
        }

        return $opsBucket->orderHasPostAwbCancelProgress($order);
    }

    private function latestWebhookBuyerCancelRequest(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return false;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return false;
        }

        $event = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->first();

        if ($event === null) {
            return false;
        }

        $payload = is_array($event->payload) ? $event->payload : [];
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
