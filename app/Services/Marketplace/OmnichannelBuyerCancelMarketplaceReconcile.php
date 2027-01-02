<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Poll marketplace order detail when Aria still shows Request Batal but MP may already be terminal cancelled.
 */
class OmnichannelBuyerCancelMarketplaceReconcile
{
    /** TikTok webhook type: cancellation status change (a buyer asked to cancel, or the request was closed). */
    public const TIKTOK_CANCELLATION_WEBHOOK_TYPE = 11;

    public function __construct(
        private MarketplaceChannelOrderBuyerCancelEvaluator $buyerCancelEvaluator,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private ShopeeAdminOpenApiService $shopeeAdmin,
        private TikTokShopOpenApiService $tikTokShop,
        private MarketplaceOnOrderCancelRelease $onOrderCancelRelease,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private ShopeeFlexiStagingMoveBack $flexiMoveBack,
        private MarketplaceCancelBeforePickup $cancelBeforePickup,
    ) {}

    public function qualifiesForReconcile(MarketplaceChannelOrder $order): bool
    {
        $channel = strtolower((string) $order->channel);
        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return false;
        }

        $statusKey = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);
        if ($statusKey !== ''
            && $this->statusPresenter->isTerminalCancelledStatus($channel, $statusKey)) {
            return false;
        }

        if ($this->buyerCancelEvaluator->cancelInProgressNonTerminal($order)) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'workflow_status')
            && (string) ($order->workflow_status ?? '') === MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')
            && (string) ($order->ops_bucket_code ?? '') === MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL) {
            return true;
        }

        return false;
    }

    /**
     * @return Builder<MarketplaceChannelOrder>
     */
    public function candidateOrdersQuery(): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', [
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            ])
            ->where(function (Builder $q): void {
                $q->where(function (Builder $inner): void {
                    $inner->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                        ->whereRaw('UPPER(TRIM(COALESCE(order_status, \'\'))) = ?', ['IN_CANCEL']);
                });

                if (Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
                    $q->orWhere('workflow_status', MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);
                }

                if (Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
                    $q->orWhere('ops_bucket_code', MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL);
                }
            })
            ->whereRaw(
                'UPPER(TRIM(COALESCE(order_status, \'\'))) NOT IN (\'CANCELLED\', \'CANCELED\', \'CANCEL\')',
            );

        return $query->orderByDesc('last_event_at');
    }

    /**
     * Fetch live marketplace status and align Aria when MP is terminal cancelled.
     *
     * @return bool True when order_status was advanced to terminal cancel (or already was after sync).
     */
    public function reconcileOrder(MarketplaceChannelOrder $order): bool
    {
        if (! $this->qualifiesForReconcile($order)) {
            return false;
        }

        return $this->syncOrderFromMarketplace($order, logContext: 'reconcile');
    }

    /**
     * Refresh marketplace order_status on the channel order and release on_order when terminal cancelled.
     *
     * @param  list<string>  $keepAriaStatusFor  Marketplace statuses that are no news for the caller: when the
     *                                           marketplace answers one of them, Aria's own status stays. Aria
     *                                           moves an order on by itself after an AWB
     *                                           ({@see MarketplaceChannelOrderAwbPromoter}), so its status can
     *                                           be one step ahead of the marketplace's.
     * @return bool True when marketplace status is terminal cancelled after sync.
     */
    public function syncOrderFromMarketplace(
        MarketplaceChannelOrder $order,
        string $logContext = 'sync',
        array $keepAriaStatusFor = [],
    ): bool {
        return $this->readAndSyncOrder($order, $logContext, $keepAriaStatusFor)['cancelled'];
    }

    /**
     * {@see syncOrderFromMarketplace()} for a caller that must know whether the marketplace answered at all.
     *
     * @param  list<string>  $keepAriaStatusFor
     * @return array{cancelled: bool, status: string|null} status: the marketplace's own, null when not readable
     */
    public function readAndSyncOrder(
        MarketplaceChannelOrder $order,
        string $logContext = 'sync',
        array $keepAriaStatusFor = [],
    ): array {
        $unread = ['cancelled' => false, 'status' => null];
        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return $unread;
        }

        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return $unread;
        }

        $statusBefore = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);

        $remote = $this->tryFetchRemoteOrder($order);
        $remoteStatus = $remote['status'];
        if ($remoteStatus === null || $remoteStatus === '') {
            return $unread;
        }

        $remoteKey = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($remoteStatus);
        $terminal = $this->statusPresenter->isTerminalCancelledStatus($channel, $remoteKey);

        // TikTok keeps the status and only flags the request, so the answer (or a withdrawal) shows in the flag.
        if (! $terminal && $remote['tiktok_order'] !== null) {
            $this->storeTikTokBuyerCancelFlag($order, $remote['tiktok_order']);
        }

        if ($remoteKey !== $statusBefore && ! in_array($remoteKey, $keepAriaStatusFor, true)) {
            $order->order_status = trim($remoteStatus);
            $order->saveQuietly();
        }
        $this->rememberReadTime($order);

        $fresh = $order->fresh();
        if ($fresh === null) {
            return $unread;
        }

        $this->postSellFlagsRefresher->refreshOrder($fresh);
        $this->workflowResolver->refreshOrder($fresh->fresh());

        if ($terminal) {
            $this->onOrderCancelRelease->releaseForOrder($channel, $orderRef, $statusBefore);
            $this->flexiMoveBack->afterCancel($fresh->fresh() ?? $fresh, $statusBefore);
            $this->cancelBeforePickup->afterCancel($fresh->fresh() ?? $fresh, $statusBefore);

            Log::info('Omnichannel buyer cancel marketplace '.$logContext.' applied', [
                'channel' => $channel,
                'order_ref' => $orderRef,
                'order_status_before' => $statusBefore,
                'order_status' => $fresh->fresh()?->order_status,
                'workflow_status' => $fresh->fresh()?->workflow_status,
            ]);
        }

        return ['cancelled' => $terminal, 'status' => $remoteKey];
    }

    /**
     * TikTok webhook type 11: the status push that follows says nothing about a request that is still open, so
     * the order detail is read here. Only the request flag is stored; the order status keeps coming from pushes.
     */
    public function syncTikTokRequestFromCancellationWebhook(string $orderRef): void
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->first();
        if ($order === null) {
            return;
        }

        $statusKey = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);
        if ($this->statusPresenter->isTerminalCancelledStatus(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $statusKey)) {
            return;
        }

        try {
            $orderRow = $this->fetchRemoteOrder($order)['tiktok_order'];
        } catch (Throwable $e) {
            Log::warning('TikTok cancellation webhook: order detail not readable', [
                'order_ref' => $orderRef,
                'message' => $e->getMessage(),
            ]);

            return;
        }

        if ($orderRow === null || ! $this->storeTikTokBuyerCancelFlag($order, $orderRow)) {
            return;
        }

        $fresh = $order->fresh();
        if ($fresh === null) {
            return;
        }

        $this->postSellFlagsRefresher->refreshOrder($fresh);
        $this->workflowResolver->refreshOrder($fresh->fresh() ?? $fresh);

        Log::info('TikTok cancellation webhook: buyer cancel request synced', [
            'order_ref' => $orderRef,
            'workflow_status' => $fresh->fresh()?->workflow_status,
        ]);
    }

    /**
     * The cancel id TikTok needs for approve / reject, from its own cancellation webhooks, for when the order
     * detail does not carry one.
     */
    public function tiktokCancelIdFromWebhooks(string $orderRef): ?string
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return null;
        }

        $events = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', trim($orderRef))
            ->where('event_type', (string) self::TIKTOK_CANCELLATION_WEBHOOK_TYPE)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        foreach ($events as $event) {
            $data = is_array($event->payload['data'] ?? null) ? $event->payload['data'] : [];
            foreach (['cancel_id', 'cancellation_id'] as $key) {
                $value = $data[$key] ?? null;
                if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }

        return null;
    }

    /**
     * Stores what TikTok says about the request when it differs from what Aria holds. The row carries the
     * flag only, not the order detail: the return detector reads every stored detail as lasting evidence, and
     * a request that was rejected must not turn into a return signal once the parcel is delivered.
     *
     * @param  array<string, mixed>  $orderRow
     * @return bool True when the stored flag changed.
     */
    private function storeTikTokBuyerCancelFlag(MarketplaceChannelOrder $order, array $orderRow): bool
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return false;
        }

        $requested = $this->buyerCancelEvaluator->tiktokDetailRowHasBuyerCancelRequest($orderRow);
        if ($requested === $this->buyerCancelEvaluator->tiktokStoredBuyerCancelFlag($order)) {
            return false;
        }

        $eventType = MarketplaceChannelOrderBuyerCancelEvaluator::TIKTOK_CANCEL_SYNC_EVENT_TYPE;
        $orderRef = trim((string) $order->order_ref);
        MarketplaceWebhookEvent::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'idempotency_key' => 'tiktok:'.$eventType.':'.$orderRef.':'.Str::uuid()->toString(),
            'event_type' => $eventType,
            'shop_ref' => filled($order->shop_ref) ? (string) $order->shop_ref : null,
            'order_ref' => $orderRef,
            // No order_status: this row is not a status push and must not count as status history.
            'order_status' => null,
            'signature_ok' => true,
            'payload' => [
                'source' => 'aria_'.$eventType,
                'data' => [
                    'order_id' => $orderRef,
                    'buyer_cancel_requested' => $requested,
                ],
            ],
            'received_at' => now(),
        ]);

        return true;
    }

    /** The marketplace's own status of this order, null when it gives no answer. Saves nothing. */
    public function readStatus(MarketplaceChannelOrder $order): ?string
    {
        $status = trim((string) $this->tryFetchRemoteOrder($order)['status']);

        return $status === '' ? null : MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($status);
    }

    /**
     * The orders page shows when the marketplace was last heard ({@see MarketplaceChannelOrder::lastHeardAt()}).
     * An order whose detail was never loaded stays that way: an empty time is what makes the enrich job load it.
     */
    private function rememberReadTime(MarketplaceChannelOrder $order): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')) {
            return;
        }

        MarketplaceChannelOrder::query()
            ->whereKey($order->id)
            ->whereNotNull('detail_enriched_at')
            ->toBase()
            ->update(['detail_enriched_at' => now()]);
    }

    /**
     * Marketplace unreachable: no status, so the order stays as it is and the next click or cron run tries again.
     *
     * @return array{status: ?string, tiktok_order: ?array<string, mixed>}
     */
    private function tryFetchRemoteOrder(MarketplaceChannelOrder $order): array
    {
        try {
            return $this->fetchRemoteOrder($order);
        } catch (Throwable $e) {
            Log::warning('Omnichannel buyer cancel marketplace status not readable', [
                'channel' => $order->channel,
                'order_ref' => $order->order_ref,
                'message' => $e->getMessage(),
            ]);

            return ['status' => null, 'tiktok_order' => null];
        }
    }

    /**
     * @return array{status: ?string, tiktok_order: ?array<string, mixed>}
     */
    private function fetchRemoteOrder(MarketplaceChannelOrder $order): array
    {
        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);
        $none = ['status' => null, 'tiktok_order' => null];

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            if (! $this->shopeeAdmin->isConfigured()) {
                return $none;
            }

            $shopId = (int) ($order->shop_ref ?? 0) ?: null;
            $payload = $this->shopeeAdmin->getOrderDetail($orderRef, $shopId, 'order_status');
            $list = is_array($payload)
                ? ($payload['response']['order_list'] ?? $payload['order_list'] ?? null)
                : null;
            $status = is_array($list) && isset($list[0]) && is_array($list[0])
                ? ($list[0]['order_status'] ?? null)
                : null;

            return ['status' => is_string($status) && trim($status) !== '' ? trim($status) : null, 'tiktok_order' => null];
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $detail = $this->tikTokShop->getOrderDetail(
                $orderRef,
                shopRef: $order->shop_ref,
                ariaWarehouseId: (int) ($order->aria_warehouse_id ?? 0) ?: null,
            );
            $row = $detail !== null ? $this->tikTokShop->extractFirstOrder($detail) : null;
            if (is_array($row)) {
                $status = $row['status'] ?? null;

                return [
                    'status' => filled($status) ? trim((string) $status) : null,
                    'tiktok_order' => $row,
                ];
            }
        }

        return $none;
    }
}
