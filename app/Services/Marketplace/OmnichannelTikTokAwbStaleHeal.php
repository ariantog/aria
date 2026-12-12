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
     * @param  list<string>  $orderRefs
     * @return list<string> order_ref values marked awb_document_ready_at
     */
    public function attemptHealOrderRefs(array $orderRefs): array
    {
        if (! $this->awbColumnsReady()) {
            return [];
        }

        $orderRefs = array_values(array_unique(array_filter(array_map(
            static fn ($ref) => trim((string) $ref),
            $orderRefs,
        ))));

        if ($orderRefs === []) {
            return [];
        }

        $healed = [];
        $orders = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->whereIn('order_ref', $orderRefs)
            ->whereNull('awb_document_ready_at')
            ->get();

        foreach ($orders as $order) {
            if ($this->healOrder($order->fresh() ?? $order)) {
                $healed[] = trim((string) $order->order_ref);
            }
        }

        return array_values(array_unique($healed));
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
    public function syncOrderStatusFromApiDetail(MarketplaceChannelOrder $order, ?array $apiResponse): bool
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

        $ingestStatus = isset($orderRow['order_status']) ? trim((string) $orderRow['order_status']) : '';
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
            || ! $this->statusPresenter->shouldReplaceChannelOrderStatusFromEnrich($order, $summaryStatus)) {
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

        return $this->statusEligibleForHeal((string) ($order->order_status ?? ''));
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
        if (is_array($orderRow) && isset($orderRow['order_status']) && $orderRow['order_status'] !== '') {
            return strtoupper(trim((string) $orderRow['order_status']));
        }

        $stored = trim((string) ($order->order_status ?? ''));

        return $stored !== '' ? strtoupper($stored) : null;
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