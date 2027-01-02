<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Support\PageLookupMemo;
use Illuminate\Support\Facades\Schema;

/**
 * TikTok / Tokopedia (tiktok channel) post-ship refund/return signals often appear on stored
 * webhook order_detail (cancel_reason, line display_status) or prior cancel webhooks while
 * marketplace_channel_orders.order_status is still IN_TRANSIT/DELIVERED/COMPLETED (not yet CANCEL).
 * Scans the latest 30 webhook payloads for any order_detail that carries return signals — a newer
 * clean snapshot must not mask older cancel fields on the same order ref.
 *
 * A return the buyer opens after delivery is none of these: TikTok reports it in webhook type 12 and the
 * order stays COMPLETED. Those are kept by {@see TikTokOrderReturnNotices} and count as a signal here.
 */
class TikTokPostShipReturnDetector
{
    /** @var list<string> */
    private const CANCEL_STATUSES = ['CANCEL', 'CANCELLED', 'CANCELED'];

    /**
     * Header statuses where stored webhook/shadow history may indicate post-ship return
     * without waiting for channel order row to flip to CANCEL/COMPLETED.
     *
     * @var list<string>
     */
    private const HEADER_ALLOWS_STORED_RETURN_SIGNAL = [
        'COMPLETED',
        'PARTIALLY_SHIPPING',
        'IN_TRANSIT',
        'DELIVERED',
    ];

    public function __construct(
        private TikTokOrderLineSummary $lineSummary,
        private TikTokOrderReturnNotices $returnNotices,
    ) {}

    public function headerStatusAllowsStoredReturnSignal(string $status): bool
    {
        return in_array(strtoupper(trim($status)), self::HEADER_ALLOWS_STORED_RETURN_SIGNAL, true);
    }

    public function orderHasPostShipReturnSignal(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return false;
        }

        if (! $this->headerStatusAllowsStoredReturnSignal((string) $order->order_status)) {
            return false;
        }

        // TikTok's own return notice (webhook type 12): the order stays COMPLETED while the parcel comes back.
        if ($this->returnNotices->orderHasGoodsReturn($order)) {
            return true;
        }

        if ($this->webhookHistoryHasCancelSignal($order)) {
            return true;
        }

        return $this->storedDetailHistoryIndicatesPostShipReturn($order);
    }

    /**
     * @param  array<string, mixed>|null  $orderRow  get_order_detail orders[0] or webhook order_detail
     */
    public function detailRowIndicatesPostShipReturn(?array $orderRow): bool
    {
        if (! is_array($orderRow)) {
            return false;
        }

        foreach (['cancel_reason', 'cancellation_initiator', 'cancel_user'] as $key) {
            if (filled($orderRow[$key] ?? null)) {
                return true;
            }
        }

        if ((int) ($orderRow['cancel_time'] ?? 0) > 0) {
            return true;
        }

        if ($this->isTruthyFlag($orderRow['is_buyer_request_cancel'] ?? null)) {
            return true;
        }

        foreach (['return_line_items', 'return_items'] as $returnListKey) {
            $returnLines = $orderRow[$returnListKey] ?? null;
            if (is_array($returnLines) && $returnLines !== []) {
                return true;
            }
        }

        foreach ($this->lineSummary->collectRawLineRowsFromOrder($orderRow) as $line) {
            if (! is_array($line)) {
                continue;
            }

            $display = strtoupper(trim((string) ($line['display_status'] ?? '')));
            if (in_array($display, ['CANCELLED', 'RETURNED', 'RETURN_OR_REFUND', 'REFUND'], true)) {
                return true;
            }

            if (filled($line['cancel_reason'] ?? null)) {
                return true;
            }

            if ((int) ($line['cancel_time'] ?? 0) > 0) {
                return true;
            }

            if ((float) ($line['return_quantity'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveOrderDetailRow(MarketplaceChannelOrder $order): ?array
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        $newestWithDetail = null;
        foreach ($this->recentWebhookEvents($orderRef) as $event) {
            $payload = is_array($event->payload) ? $event->payload : [];
            $row = $this->extractOrderDetailFromPayload($payload);
            if ($row === null) {
                continue;
            }

            if ($this->detailRowIndicatesPostShipReturn($row)) {
                return $row;
            }

            if ($newestWithDetail === null) {
                $newestWithDetail = $row;
            }
        }

        if ($newestWithDetail !== null) {
            return $newestWithDetail;
        }

        return $this->resolveShadowOrderDetailRow($order);
    }

    private function storedDetailHistoryIndicatesPostShipReturn(MarketplaceChannelOrder $order): bool
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return false;
        }

        foreach ($this->recentWebhookEvents($orderRef) as $event) {
            $payload = is_array($event->payload) ? $event->payload : [];
            if ($this->webhookPayloadIndicatesReturn($payload)) {
                return true;
            }

            $row = $this->extractOrderDetailFromPayload($payload);
            if ($row !== null && $this->detailRowIndicatesPostShipReturn($row)) {
                return true;
            }
        }

        $shadowRow = $this->resolveShadowOrderDetailRow($order);

        return $this->detailRowIndicatesPostShipReturn($shadowRow);
    }

    /**
     * @return \Illuminate\Support\Collection<int, MarketplaceWebhookEvent> The 30 newest, newest first.
     */
    public function recentWebhookEvents(string $orderRef): \Illuminate\Support\Collection
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return collect();
        }

        return PageLookupMemo::remember('tiktok_events:'.$orderRef, static fn () => MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(30)
            ->get(['id', 'event_type', 'payload']));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveShadowOrderDetailRow(MarketplaceChannelOrder $order): ?array
    {
        if (! Schema::hasTable('marketplace_order_shadows')) {
            return null;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        $shadow = MarketplaceOrderShadow::forOrder('tiktok', $orderRef);

        if ($shadow === null || ! is_array($shadow->channel_payload)) {
            return null;
        }

        $payload = $shadow->channel_payload;
        if (isset($payload['data']['orders'][0]) && is_array($payload['data']['orders'][0])) {
            return $payload['data']['orders'][0];
        }

        if (isset($payload['data']['order_detail']) && is_array($payload['data']['order_detail'])) {
            return $payload['data']['order_detail'];
        }

        return null;
    }

    private function webhookHistoryHasCancelSignal(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return false;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return false;
        }

        $events = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(40)
            ->get(['order_status', 'payload']);

        foreach ($events as $event) {
            $stored = strtoupper(trim((string) ($event->order_status ?? '')));
            if ($stored !== '' && in_array($stored, self::CANCEL_STATUSES, true)) {
                return true;
            }

            $payload = is_array($event->payload) ? $event->payload : [];
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $fromPayload = strtoupper(trim((string) ($data['order_status'] ?? '')));
            if ($fromPayload !== '' && in_array($fromPayload, self::CANCEL_STATUSES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhookPayloadIndicatesReturn(array $payload): bool
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $returnLines = $data['return_line_items'] ?? null;
        if (is_array($returnLines) && $returnLines !== []) {
            return true;
        }

        $detailRow = $this->extractOrderDetailFromPayload($payload);
        if ($this->detailRowIndicatesPostShipReturn($detailRow)) {
            return true;
        }

        foreach (['line_items', 'sku_list', 'order_line_list'] as $key) {
            $rows = $data[$key] ?? null;
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $line) {
                if (! is_array($line)) {
                    continue;
                }
                $display = strtoupper(trim((string) ($line['display_status'] ?? '')));
                if (in_array($display, ['CANCELLED', 'RETURNED', 'RETURN_OR_REFUND', 'REFUND'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public function extractOrderDetailFromPayload(array $payload): ?array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $detail = $data['order_detail'] ?? null;
        if (is_array($detail)) {
            return $detail;
        }

        $orders = $data['orders'] ?? null;
        if (is_array($orders) && isset($orders[0]) && is_array($orders[0])) {
            return $orders[0];
        }

        return null;
    }

    private function isTruthyFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, ['1', 'true', 'yes'], true);
    }
}
