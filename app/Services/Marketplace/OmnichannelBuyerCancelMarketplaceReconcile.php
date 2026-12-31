<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Poll marketplace order detail when Aria still shows Request Batal but MP may already be terminal cancelled.
 */
class OmnichannelBuyerCancelMarketplaceReconcile
{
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
        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return false;
        }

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
                $q->whereNull('posted_transaction_id')
                    ->orWhere('posted_transaction_id', 0);
            })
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
     * @return bool True when marketplace status is terminal cancelled after sync.
     */
    public function syncOrderFromMarketplace(MarketplaceChannelOrder $order, string $logContext = 'sync'): bool
    {
        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return false;
        }

        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return false;
        }

        $statusBefore = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);

        try {
            $remoteStatus = $this->fetchRemoteOrderStatus($order);
        } catch (Throwable $e) {
            // Marketplace unreachable: keep the order as it is, the next click or cron run tries again.
            Log::warning('Omnichannel buyer cancel marketplace status not readable', [
                'channel' => $channel,
                'order_ref' => $orderRef,
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        if ($remoteStatus === null || $remoteStatus === '') {
            return false;
        }

        $remoteKey = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($remoteStatus);
        $terminal = $this->statusPresenter->isTerminalCancelledStatus($channel, $remoteKey);

        if ($remoteKey !== $statusBefore) {
            $order->order_status = trim($remoteStatus);
            $order->saveQuietly();
        }

        $fresh = $order->fresh();
        if ($fresh === null) {
            return false;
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

        return $terminal;
    }

    private function fetchRemoteOrderStatus(MarketplaceChannelOrder $order): ?string
    {
        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            if (! $this->shopeeAdmin->isConfigured()) {
                return null;
            }

            $shopId = (int) ($order->shop_ref ?? 0) ?: null;
            $payload = $this->shopeeAdmin->getOrderDetail($orderRef, $shopId, 'order_status');
            $list = is_array($payload)
                ? ($payload['response']['order_list'] ?? $payload['order_list'] ?? null)
                : null;
            $status = is_array($list) && isset($list[0]) && is_array($list[0])
                ? ($list[0]['order_status'] ?? null)
                : null;

            return is_string($status) && trim($status) !== '' ? trim($status) : null;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $detail = $this->tikTokShop->getOrderDetail(
                $orderRef,
                shopRef: $order->shop_ref,
                ariaWarehouseId: (int) ($order->aria_warehouse_id ?? 0) ?: null,
            );
            $row = $detail !== null ? $this->tikTokShop->extractFirstOrder($detail) : null;
            if (is_array($row) && filled($row['status'] ?? null)) {
                return (string) $row['status'];
            }
        }

        return null;
    }
}
