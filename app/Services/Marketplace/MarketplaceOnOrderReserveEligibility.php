<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * on_order reserve from the moment the marketplace holds the units for a buyer: an order that waits for
 * payment (ari, 2027-01-01: "we need to reserve those unpaid orders") and an order ops must pack / print
 * the AWB for. The units come back when the payment expires or the order is cancelled
 * ({@see MarketplaceOnOrderCancelRelease}).
 */
class MarketplaceOnOrderReserveEligibility
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private MarketplaceSellPostGuard $sellPostGuard,
    ) {}

    /**
     * @param  array<string, mixed>|null  $webhookOrDetailPayload  Push envelope or order detail row (wrapped if needed)
     */
    public function shouldReserve(MarketplaceChannelOrder $order, ?array $webhookOrDetailPayload = null): bool
    {
        if ($this->orderAlreadyPosted($order) || $this->opsBucket->orderOpsManuallyFinished($order)) {
            return false;
        }

        if ($order->awb_printed_at !== null) {
            return false;
        }

        $opsFromStored = $this->opsBucket->resolveOpsBucketCodeForOrder($order);
        if ($opsFromStored === MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT) {
            return true;
        }

        $status = $this->effectiveOrderStatus($order, $webhookOrDetailPayload);
        if ($status === null || trim($status) === '') {
            return false;
        }

        if ($this->waitsForPayment((string) $order->channel, $status)) {
            return true;
        }

        $opsBucket = $this->opsBucket->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform,
            $status,
            false,
            null,
        );

        return $opsBucket === MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED;
    }

    /**
     * Placed but not released to the seller yet: `UNPAID` (Shopee, TikTok Shop, Tokopedia) and TikTok's
     * `ON_HOLD` (paid, inside the window in which the buyer may still cancel freely).
     */
    public function waitsForPayment(string $channel, ?string $orderStatus): bool
    {
        $status = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($orderStatus);

        return match (strtolower(trim($channel))) {
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE => $status === 'UNPAID',
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK => in_array($status, ['UNPAID', 'ON_HOLD'], true),
            default => false,
        };
    }

    private function orderAlreadyPosted(MarketplaceChannelOrder $order): bool
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')
            && $order->posted_at !== null) {
            return true;
        }

        return $this->sellPostGuard->verifiedPostedSellTransactionId($order) !== null;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function effectiveOrderStatus(MarketplaceChannelOrder $order, ?array $payload): ?string
    {
        $ingest = $order->order_status;
        if ($ingest === null || trim((string) $ingest) === '') {
            return null;
        }

        if ($payload === null) {
            return $ingest;
        }

        return $this->statusPresenter->resolveSummaryStatusForChannelOrder(
            (string) $order->channel,
            $ingest,
            $this->normalizePayloadEnvelope($payload),
        ) ?? $ingest;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizePayloadEnvelope(array $payload): array
    {
        if (isset($payload['data']) && is_array($payload['data'])) {
            return $payload;
        }

        return ['data' => $payload];
    }
}
