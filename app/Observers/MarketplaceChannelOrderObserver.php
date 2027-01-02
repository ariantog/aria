<?php

namespace App\Observers;

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceCancelBeforePickup;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\MarketplaceOnOrderCancelRelease;
use App\Services\Marketplace\MarketplaceOnOrderCompletedRelease;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\MarketplaceWebhookStatusPresenter;
use App\Services\Marketplace\OmnichannelDashboardCacheBuster;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use App\Services\Marketplace\OmnichannelReturnQueueStatus;
use App\Services\Marketplace\ShopeeFlexiStagingMoveBack;
use Illuminate\Support\Facades\Schema;

class MarketplaceChannelOrderObserver
{
    public function __construct(
        private OmnichannelPostSellStatsStore $postSellStats,
        private OmnichannelDashboardCacheBuster $cacheBuster,
        private MarketplaceSellPostGuard $sellPostGuard,
        private MarketplaceChannelOrderPostSellFlags $postSellFlags,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private MarketplaceOnOrderCancelRelease $onOrderCancelRelease,
        private MarketplaceOnOrderCompletedRelease $onOrderCompletedRelease,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    public function saving(MarketplaceChannelOrder $order): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            return;
        }

        $invoice = $this->sellPostGuard->resolveNativeInvoice($order);
        $order->expected_sell_invoice = $invoice !== '' ? $invoice : null;

        $this->postSellFlags->applyToModel($order);
    }

    public function saved(MarketplaceChannelOrder $order): void
    {
        $original = $order->getOriginal();
        $this->postSellStats->recordOrderChange($order, $order->wasRecentlyCreated ? null : $original);

        if ($order->wasRecentlyCreated || $this->opsBucketStatsDirty($order, $original)) {
            $this->cacheBuster->bumpOpsBucketVersion();
        }

        $this->releaseOnOrderWhenTerminalCancelled($order);
        $this->releaseOnOrderWhenTerminalCompleted($order);

        // Last: the Returns tab of a cancelled order depends on what the releases above left reserved.
        app(OmnichannelReturnQueueStatus::class)->refreshOrder($order);
    }

    private function releaseOnOrderWhenTerminalCancelled(MarketplaceChannelOrder $order): void
    {
        $channel = strtolower((string) $order->channel);
        $newStatus = strtoupper(trim((string) ($order->order_status ?? '')));
        if ($newStatus === ''
            || ! $this->statusPresenter->isTerminalCancelledStatus($channel, $newStatus)) {
            return;
        }

        $orderRef = (string) $order->order_ref;
        $previousStatus = strtoupper(trim((string) ($order->getOriginal('order_status') ?? '')));
        $previousWasTerminal = $previousStatus !== ''
            && $this->statusPresenter->isTerminalCancelledStatus($channel, $previousStatus);

        if ($order->wasChanged('order_status') && ! $previousWasTerminal) {
            $this->onOrderCancelRelease->releaseForOrder($channel, $orderRef, $previousStatus);
            app(ShopeeFlexiStagingMoveBack::class)->afterCancel($order, $previousStatus);
            app(MarketplaceCancelBeforePickup::class)->afterCancel($order, $previousStatus);

            return;
        }

        if ($order->wasRecentlyCreated
            || $this->onOrderCancelRelease->hasActiveReservations($channel, $orderRef)) {
            $this->onOrderCancelRelease->releaseForOrder($channel, $orderRef);
        }
    }

    private function releaseOnOrderWhenTerminalCompleted(MarketplaceChannelOrder $order): void
    {
        if (! $order->wasChanged('order_status')) {
            return;
        }

        $newStatus = (string) ($order->order_status ?? '');
        if (! $this->orderStatusInCompletedBucket($order, $newStatus)) {
            return;
        }

        $previousStatus = (string) ($order->getOriginal('order_status') ?? '');
        if ($previousStatus !== ''
            && $this->orderStatusInCompletedBucket($order, $previousStatus)) {
            return;
        }

        $this->onOrderCompletedRelease->releaseForOrder($order);
    }

    private function orderStatusInCompletedBucket(MarketplaceChannelOrder $order, string $status): bool
    {
        if (trim($status) === '') {
            return false;
        }

        $postedId = (int) ($order->posted_transaction_id ?? 0);

        $bucket = $this->opsBucket->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform,
            $status,
            $order->awb_printed_at !== null,
            $postedId > 0 ? $postedId : null,
            $this->opsBucket->awbScannedFlagForOrder($order),
            $this->opsBucket->awbMintaDoneForOrder($order),
            $this->opsBucket->orderReadyToShipCleared($order),
            $this->opsBucket->orderHasPostAwbCancelProgress($order),
        );

        return $bucket === MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED;
    }

    public function deleted(MarketplaceChannelOrder $order): void
    {
        $this->postSellStats->recordOrderRemoved($order->getAttributes());
        $this->cacheBuster->bumpOpsBucketVersion();
    }

    /**
     * Fields that change ops tab bucket membership or native-posted hints (not receipt churn).
     *
     * @param  array<string, mixed>  $original
     */
    private function opsBucketStatsDirty(MarketplaceChannelOrder $order, array $original): bool
    {
        $keys = ['order_status', 'channel', 'commerce_platform', 'shop_ref', 'aria_warehouse_id'];

        foreach ([
            'awb_printed_at',
            'awb_scanned_at',
            'awb_document_ready_at',
            'posted_transaction_id',
            'shipping_agent',
            'workflow_status',
            'error_status',
            'post_sell_block_reason',
            'detail_enriched_at',
            'detail_enrich_error',
        ] as $column) {
            if (Schema::hasColumn('marketplace_channel_orders', $column)) {
                $keys[] = $column;
            }
        }

        foreach ($keys as $key) {
            if (! array_key_exists($key, $original)) {
                continue;
            }
            $before = $original[$key] ?? null;
            $after = $order->getAttribute($key);
            if ((string) $before !== (string) $after) {
                return true;
            }
        }

        return false;
    }
}
