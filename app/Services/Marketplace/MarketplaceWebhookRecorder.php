<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class MarketplaceWebhookRecorder
{
    public function __construct(
        protected MarketplaceWebhookStatusPresenter $statusPresenter,
        protected MarketplaceChannelOrderWarehousePersist $warehousePersist,
        protected MarketplaceChannelOrderOrderedAtResolver $orderedAtResolver,
        protected OmnichannelChannelOrderEnrichDispatch $enrichDispatch,
    ) {}

    public const CHANNEL_SHOPEE = 'shopee';

    public const CHANNEL_TIKTOK = 'tiktok';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordTikTok(array $payload, bool $signatureOk = true): void
    {
        if (! $this->unifiedStorageEnabled()) {
            return;
        }

        $notificationId = isset($payload['tts_notification_id'])
            ? (string) $payload['tts_notification_id']
            : '';

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        if ($notificationId === '') {
            $raw = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            $idempotencyKey = self::tikTokBodyIdempotencyKey($raw);
            Log::warning('TikTok webhook missing tts_notification_id — using body hash idempotency', [
                'idempotency_key' => $idempotencyKey,
            ]);
        } else {
            $idempotencyKey = self::tikTokIdempotencyKey($notificationId);
        }

        $this->recordEvent(
            self::CHANNEL_TIKTOK,
            $idempotencyKey,
            [
                'event_type' => isset($payload['type']) ? (string) $payload['type'] : null,
                'shop_ref' => isset($payload['shop_id']) ? (string) $payload['shop_id'] : null,
                'order_ref' => isset($data['order_id']) ? (string) $data['order_id'] : null,
                'order_status' => isset($data['order_status']) ? (string) $data['order_status'] : null,
                'signature_ok' => $signatureOk,
                'payload' => $payload,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordShopee(
        array $payload,
        bool $signatureOk,
        ?int $shopId,
        ?int $pushCode,
        ?string $orderRef,
        ?string $orderStatus,
    ): void {
        if (! $this->unifiedStorageEnabled()) {
            return;
        }

        $this->recordEvent(
            self::CHANNEL_SHOPEE,
            self::shopeeIdempotencyKey($shopId, $pushCode, $orderRef, $payload, $orderStatus),
            [
                'event_type' => $pushCode !== null ? (string) $pushCode : null,
                'shop_ref' => $shopId !== null ? (string) $shopId : null,
                'order_ref' => filled($orderRef) ? $orderRef : null,
                'order_status' => $orderStatus,
                'signature_ok' => $signatureOk,
                'payload' => $payload,
            ],
        );
    }

    public static function tikTokIdempotencyKey(string $notificationId): string
    {
        return 'tiktok:'.$notificationId;
    }

    public static function tikTokBodyIdempotencyKey(string $rawPayload): string
    {
        return 'tiktok:body:'.substr(hash('sha256', $rawPayload), 0, 32);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function shopeeIdempotencyKey(
        ?int $shopId,
        ?int $pushCode,
        ?string $orderRef,
        array $payload,
        ?string $ingestStatus = null,
    ): string {
        $shop = $shopId ?? 0;
        $code = $pushCode ?? 0;
        $order = filled($orderRef) ? $orderRef : '_';

        $ts = $payload['timestamp'] ?? null;
        if ($ts === null || $ts === '') {
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $ts = $data['update_time'] ?? null;
        }

        $timeSuffix = is_numeric($ts) && (string) $ts !== ''
            ? (string) $ts
            : 't'.substr(hash('sha256', self::payloadFingerprint($payload)), 0, 12);

        if (filled($ingestStatus)) {
            $statusSuffix = self::idempotencyToken((string) $ingestStatus);
        } else {
            $statusSuffix = 'h'.substr(hash('sha256', self::payloadFingerprint($payload)), 0, 16);
        }

        return sprintf('shopee:%s:%s:%s:%s:%s', $shop, $code, $order, $timeSuffix, $statusSuffix);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected static function payloadFingerprint(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }

    protected static function idempotencyToken(string $value): string
    {
        $slug = preg_replace('/[^A-Za-z0-9._-]+/', '_', $value) ?? $value;

        return substr($slug, 0, 48);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function pullSnapshotIdempotencyExists(string $idempotencyKey): bool
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return false;
        }

        return MarketplaceWebhookEvent::query()
            ->where('idempotency_key', $idempotencyKey)
            ->exists();
    }

    /**
     * True when this pull snapshot was already stored as a webhook event and the channel order summary exists.
     */
    public function pullSnapshotFullyIngested(string $channel, string $idempotencyKey, string $orderRef): bool
    {
        if (! $this->pullSnapshotIdempotencyExists($idempotencyKey)) {
            return false;
        }

        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return true;
        }

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return false;
        }

        return MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->exists();
    }

    /**
     * Repair channel order summary from an existing webhook idempotency row (no duplicate event insert).
     */
    public function repairChannelOrderFromPullSnapshot(
        string $channel,
        string $idempotencyKey,
        array $attributes,
    ): bool {
        if (! Schema::hasTable('marketplace_webhook_events') || ! Schema::hasTable('marketplace_channel_orders')) {
            return false;
        }

        if ($this->pullSnapshotFullyIngested($channel, $idempotencyKey, (string) ($attributes['order_ref'] ?? ''))) {
            return false;
        }

        $event = MarketplaceWebhookEvent::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($event === null) {
            $this->recordEvent($channel, $idempotencyKey, $attributes);

            return true;
        }

        if (! filled($event->order_ref)) {
            return false;
        }

        $this->upsertChannelOrder($event, now());

        return true;
    }

    protected function recordEvent(string $channel, string $idempotencyKey, array $attributes): void
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            Log::warning('marketplace_webhook_events table missing — run migration');

            return;
        }

        $receivedAt = now();

        $event = MarketplaceWebhookEvent::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            array_merge($attributes, [
                'channel' => $channel,
                'idempotency_key' => $idempotencyKey,
                'received_at' => $receivedAt,
            ]),
        );

        if (! filled($event->order_ref)) {
            return;
        }

        if (! Schema::hasTable('marketplace_channel_orders')) {
            Log::warning('marketplace_channel_orders table missing — run migration');

            return;
        }

        if (! $event->wasRecentlyCreated) {
            $existingOrder = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $event->order_ref)
                ->first();
            if ($existingOrder !== null
                && (int) $existingOrder->last_webhook_event_id === (int) $event->id
                && ! $this->channelOrderSummaryLagsWebhookEvent($existingOrder, $event)) {
                return;
            }
        }

        $this->upsertChannelOrder($event, $receivedAt);
    }

    /**
     * Import one historical row (backfill). Ignores unified_storage flag.
     *
     * @param  array<string, mixed>  $attributes
     * @return bool true when a new history row was inserted
     */
    public function importHistoricalEvent(
        string $channel,
        string $idempotencyKey,
        array $attributes,
        \DateTimeInterface $receivedAt,
    ): bool {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return false;
        }

        $event = MarketplaceWebhookEvent::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            array_merge($attributes, [
                'channel' => $channel,
                'idempotency_key' => $idempotencyKey,
                'received_at' => $receivedAt,
            ]),
        );

        if (! $event->wasRecentlyCreated) {
            return false;
        }

        if (! filled($event->order_ref)) {
            return true;
        }

        if (! Schema::hasTable('marketplace_channel_orders')) {
            return true;
        }

        $this->upsertChannelOrder($event, $receivedAt);

        return true;
    }

    protected function upsertChannelOrder(MarketplaceWebhookEvent $event, \DateTimeInterface $receivedAt): void
    {
        $order = MarketplaceChannelOrder::query()->firstOrNew([
            'channel' => $event->channel,
            'order_ref' => $event->order_ref,
        ]);

        if (! $order->exists) {
            $order->first_received_at = $receivedAt;
        }

        $order->shop_ref = $event->shop_ref;
        $payload = is_array($event->payload) ? $event->payload : [];
        $ingestStatus = $this->resolveEventIngestStatus($event, $payload);
        $summaryStatus = $this->statusPresenter->resolveSummaryStatusForChannelOrder(
            (string) $event->channel,
            $ingestStatus,
            $payload,
        );
        $statusReplaced = false;
        if ($summaryStatus !== null
            && $this->statusPresenter->shouldReplaceChannelOrderStatus(
                (string) $event->channel,
                $order->order_status,
                $summaryStatus,
            )) {
            $order->order_status = $summaryStatus;
            $statusReplaced = true;
        }
        $order->last_event_at = $receivedAt;
        $order->updated_at = $receivedAt;
        if ($statusReplaced
            || ($summaryStatus !== null
                && strtoupper(trim((string) $order->order_status)) === strtoupper(trim($summaryStatus)))) {
            $order->last_webhook_event_id = $event->id;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'marketplace_ordered_at')) {
            $orderedAt = $this->orderedAtResolver->resolveFromWebhookPayload(
                (string) $event->channel,
                (string) $event->order_ref,
                $payload,
                $event->order_status,
            );
            $this->orderedAtResolver->applyToOrder($order, $orderedAt);

            $payTime = $this->extractPaidAtUnix($event->channel, $payload);
            if ($payTime !== null && $order->paid_at === null) {
                $order->paid_at = $payTime;
            }
        }

        $order->save();

        $this->warehousePersist->persistFromWebhookEvent($order, $event);

        $this->enrichDispatch->dispatchIfIncomplete($order->fresh() ?? $order);
    }

    protected function unifiedStorageEnabled(): bool
    {
        return (bool) config('marketplace.webhook.unified_storage', false);
    }

    /**
     * True when the channel order summary should still be advanced from this stored event (stuck AWAITING + terminal cancel event).
     */
    protected function channelOrderSummaryLagsWebhookEvent(
        MarketplaceChannelOrder $order,
        MarketplaceWebhookEvent $event,
    ): bool {
        $payload = is_array($event->payload) ? $event->payload : [];
        $ingestStatus = $this->resolveEventIngestStatus($event, $payload);
        $summaryStatus = $this->statusPresenter->resolveSummaryStatusForChannelOrder(
            (string) $event->channel,
            $ingestStatus,
            $payload,
        );

        if ($summaryStatus === null
            || $this->statusPresenter->skipsChannelOrderStatusUpsert($summaryStatus)) {
            return false;
        }

        if (! $this->statusPresenter->shouldReplaceChannelOrderStatus(
            (string) $event->channel,
            $order->order_status,
            $summaryStatus,
        )) {
            return false;
        }

        $stored = strtoupper(trim((string) ($order->order_status ?? '')));
        $target = strtoupper(trim($summaryStatus));

        return $stored !== $target;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function resolveEventIngestStatus(MarketplaceWebhookEvent $event, array $payload): ?string
    {
        $fromPayload = $this->statusPresenter->resolveIngestStatus(
            (string) $event->channel,
            $event->event_type,
            $payload,
        );

        if ($fromPayload !== null && trim($fromPayload) !== '') {
            return $fromPayload;
        }

        $stored = $event->order_status;

        return filled($stored) ? (string) $stored : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractPaidAtUnix(string $channel, array $payload): ?\Carbon\CarbonInterface
    {
        [$shopeeData, $shopeeDetail] = ShopeeOrderPickupLocation::payloadSlices($payload);
        $tikTokData = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $tikTokDetail = is_array($tikTokData['order_detail'] ?? null) ? $tikTokData['order_detail'] : [];
        $raw = match (strtolower($channel)) {
            self::CHANNEL_SHOPEE => $shopeeData['pay_time'] ?? $shopeeDetail['pay_time'] ?? null,
            self::CHANNEL_TIKTOK => $tikTokData['paid_time']
                ?? $tikTokData['pay_time']
                ?? $tikTokData['payment_time']
                ?? $tikTokDetail['paid_time']
                ?? $tikTokDetail['pay_time']
                ?? $tikTokDetail['payment_time']
                ?? null,
            default => null,
        };

        if ($raw === null || $raw === '' || ! is_numeric($raw)) {
            return null;
        }

        $seconds = (int) $raw;
        if ($seconds <= 0) {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::createFromTimestamp($seconds, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }
}
