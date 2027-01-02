<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

/**
 * Heal Menunggu label when TikTok already has tracking on an arranged order (stale awb_document_*).
 */
class OmnichannelTikTokAwbStaleHeal
{
    /** @var list<string> */
    public const HEAL_ORDER_STATUSES = [
        'AWAITING_SHIPMENT',
        'AWAITING_COLLECTION',
        'PARTIALLY_SHIPPING',
        'IN_TRANSIT',
        'DELIVERED',
    ];

    public function __construct(
        private MarketplaceChannelOrderAwbDocumentState $awbDocumentState,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private TikTokShopOpenApiService $tikTokOpenApi,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
    ) {}

    public function healOrder(MarketplaceChannelOrder $order): bool
    {
        if (! $this->orderQualifies($order)) {
            return false;
        }

        return $this->applyReadyStamp($order, null);
    }

    /**
     * @param  array<string, mixed>|null  $apiResponse  TikTok getOrderDetail body
     */
    public function healFromApiDetail(MarketplaceChannelOrder $order, ?array $apiResponse): bool
    {
        if (! $this->awbColumnsReady()) {
            return false;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return false;
        }

        $order = $order->fresh() ?? $order;

        $statusSynced = $this->syncOrderStatusFromApiDetail($order, $apiResponse);
        $order = $order->fresh() ?? $order;

        if (filled($order->awb_document_ready_at ?? null)) {
            return $statusSynced;
        }

        $status = $this->resolveStatusFromDetail($order, $apiResponse);
        if ($status === null || ! $this->statusEligibleForHeal($status)) {
            return false;
        }

        if (! filled($order->tracking_number ?? null)) {
            $tracking = app(OmnichannelMarketplaceOrderTrackingPersist::class)
                ->trackingFromTikTokOrderDetail($apiResponse, (string) $order->order_ref);
            if ($tracking !== '') {
                app(OmnichannelMarketplaceOrderTrackingPersist::class)
                    ->persistTikTokOrderTracking((string) $order->order_ref, $tracking);
                $order->refresh();
            }
        }

        if (! $this->orderQualifies($order)) {
            return false;
        }

        return $this->applyReadyStamp($order, $apiResponse);
    }

    /**
     * Persist TikTok get_order_detail status on the channel row (ops bucket + Siap kirim tabs).
     *
     * @param  array<string, mixed>|null  $apiResponse
     */
    public function syncOrderStatusFromApiDetail(MarketplaceChannelOrder $order, ?array $apiResponse, bool $explicitRefresh = false): bool
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'order_status')) {
            return false;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return false;
        }

        $orderRow = $this->tikTokOpenApi->extractFirstOrder($apiResponse);
        if (! is_array($orderRow)) {
            return false;
        }

        $ingestStatus = $this->statusFromOrderRow($orderRow);
        if ($ingestStatus === '') {
            return false;
        }

        $payload = is_array($apiResponse) ? $apiResponse : [];
        $summaryStatus = $this->statusPresenter->resolveSummaryStatusForChannelOrder(
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            $ingestStatus,
            $payload,
        );

        if ($summaryStatus === null
            || ! $this->statusPresenter->shouldReplaceChannelOrderStatusFromEnrich($order, $summaryStatus, $explicitRefresh)) {
            return false;
        }

        $order->order_status = $summaryStatus;
        $order->save();
        $this->postSellFlagsRefresher->refreshOrder($order);

        return true;
    }

    public function orderQualifies(MarketplaceChannelOrder $order): bool
    {
        if (! $this->awbColumnsReady()) {
            return false;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return false;
        }

        if (filled($order->awb_document_ready_at ?? null)) {
            return false;
        }

        if (! filled($order->tracking_number ?? null)) {
            return false;
        }

        $status = strtoupper(trim((string) ($order->order_status ?? '')));

        return $this->statusEligibleForHeal($status);
    }

    /**
     * @param  array<string, mixed>|null  $apiResponse
     */
    private function applyReadyStamp(MarketplaceChannelOrder $order, ?array $apiResponse): bool
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return false;
        }

        $this->syncOrderStatusFromApiDetail($order, $apiResponse);
        $order = $order->fresh() ?? $order;

        $channel = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;

        if (! filled($order->awb_document_requested_at ?? null)) {
            $this->awbDocumentState->markDocumentRequested($channel, [$orderRef]);
        }

        $this->awbDocumentState->markDocumentReady($channel, [$orderRef]);
        $order->refresh();

        $this->postSellFlagsRefresher->refreshOrder($order);

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $apiResponse
     */
    private function resolveStatusFromDetail(MarketplaceChannelOrder $order, ?array $apiResponse): ?string
    {
        $orderRow = $this->tikTokOpenApi->extractFirstOrder($apiResponse);
        $live = is_array($orderRow) ? $this->statusFromOrderRow($orderRow) : '';
        if ($live !== '') {
            return strtoupper($live);
        }

        $stored = trim((string) ($order->order_status ?? ''));

        return $stored !== '' ? strtoupper($stored) : null;
    }

    /**
     * TikTok's Get Order Detail names the order status `status`; stored webhook-shaped rows name it
     * `order_status`. Reading only `order_status` made a refresh ignore TikTok's live answer.
     *
     * @param  array<string, mixed>  $orderRow
     */
    private function statusFromOrderRow(array $orderRow): string
    {
        foreach (['order_status', 'status'] as $key) {
            $value = $orderRow[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }

    private function statusEligibleForHeal(string $status): bool
    {
        $upper = strtoupper(trim($status));

        return in_array($upper, self::HEAL_ORDER_STATUSES, true);
    }

    private function awbColumnsReady(): bool
    {
        return $this->awbDocumentState->columnsEnabled();
    }
}
