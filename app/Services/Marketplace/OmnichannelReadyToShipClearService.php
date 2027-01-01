<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Shopee / TikTok Shop / Tokopedia ops: mark order left Siap kirim tab without waiting for shipped webhook.
 */
class OmnichannelReadyToShipClearService
{
    /** Kept after the first row: the orders page asks once per row, and building it is slow. */
    private ?MarketplaceChannelOrderWorkflowResolver $workflowResolver = null;

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private OmnichannelLegacyCourierHandoffPolicy $legacyHandoff,
        private OmnichannelLegacyHandoffReturnFollowUp $legacyReturnFollowUp,
        private ShopeeFlexiAwbStagingMoveCoordinator $flexiStagingMove,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_at')
            && Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_by');
    }

    public function qualifiesForClear(MarketplaceChannelOrder $order): bool
    {
        if (! $this->columnsReady()) {
            return false;
        }

        if (! $this->legacyHandoff->supportsChannel($order)) {
            return false;
        }

        if ($this->manualHandoffBlockedByTerminalStatus($order)) {
            return false;
        }

        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return false;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')
            && (bool) ($order->native_marketplace_posted ?? false)) {
            return false;
        }

        $workflowResolver = $this->workflowResolver ??= app(MarketplaceChannelOrderWorkflowResolver::class);
        if ($workflowResolver->columnsReady()) {
            $workflow = $workflowResolver->resolveWorkflowStatus($order);

            return ! in_array($workflow, [
                MarketplaceChannelOrderWorkflowStatus::CANCELLED,
                MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL,
                MarketplaceChannelOrderWorkflowStatus::UNPAID,
            ], true);
        }

        return true;
    }

    public function manualHandoffBlockedByTerminalStatus(MarketplaceChannelOrder $order): bool
    {
        $status = strtoupper(trim((string) ($order->order_status ?? '')));
        if ($status === '') {
            return false;
        }

        return in_array($status, [
            'CANCEL',
            'CANCELLED',
            'CANCELED',
            'UNPAID',
        ], true);
    }

    /**
     * Platform already shipped / in delivery / completed while Siap kirim handoff not recorded yet.
     * Covers webhook or poll advancing status after the ops UI selection (AWB trail blocks legacy path).
     */
    public function qualifiesForPlatformShippedHandoff(MarketplaceChannelOrder $order): bool
    {
        if (! $this->legacyHandoff->supportsChannel($order)) {
            return false;
        }

        if ($this->qualifiesForReadyToShipTabClear($order)) {
            return false;
        }

        $liveBucket = $this->opsBucket->resolveOpsBucketCodeForOrder($order);

        return in_array($liveBucket, [
            MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
            MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
        ], true);
    }

    /**
     * Current orders in Siap kirim (live bucket or stale stored ops_bucket_code).
     */
    public function qualifiesForReadyToShipTabClear(MarketplaceChannelOrder $order): bool
    {
        if (! $this->legacyHandoff->supportsChannel($order)) {
            return false;
        }

        if ($this->opsBucket->resolveOpsBucketCodeForOrder($order)
            === MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP) {
            return true;
        }

        return $this->storedOpsBucketCode($order) === MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP;
    }

    /**
     * Super-old rows that never got AWB — ops handoff without Siap kirim tab membership.
     */
    public function qualifiesForLegacyCourierHandoff(MarketplaceChannelOrder $order): bool
    {
        return $this->legacyHandoff->qualifiesForHandoff(
            $order,
            $this->qualifiesForReadyToShipTabClear($order),
        );
    }

    public function legacyHandoffBypassesShippedGate(MarketplaceChannelOrder $order): bool
    {
        return $this->legacyHandoff->bypassesShippedGate($order);
    }

    private function storedOpsBucketCode(MarketplaceChannelOrder $order): ?string
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
            return null;
        }

        $code = trim((string) ($order->ops_bucket_code ?? ''));

        return $code !== '' ? $code : null;
    }

    public function clearRejectionMessage(MarketplaceChannelOrder $order): string
    {
        if ($this->manualHandoffBlockedByTerminalStatus($order)) {
            return 'Order dibatalkan atau belum dibayar — tidak dapat ditandai diserahkan kurir.';
        }

        if (! $this->legacyHandoff->supportsChannel($order)) {
            return 'Channel tidak didukung untuk penyerahan kurir manual.';
        }

        return 'Order tidak dapat ditandai diserahkan kurir.';
    }

    /**
     * @return string|null User-visible FLEXI MOVE warning when handoff succeeded but MOVE failed; null otherwise
     */
    public function clear(User $user, MarketplaceChannelOrder $order): ?string
    {
        if ($this->columnsReady() && filled($order->ready_to_ship_cleared_at ?? null)) {
            $this->postSellFlagsRefresher->refreshOrder($order->fresh() ?? $order);

            return null;
        }

        if (! $this->qualifiesForClear($order)) {
            throw new \InvalidArgumentException($this->clearRejectionMessage($order));
        }

        $wasLegacyHandoff = $this->qualifiesForLegacyCourierHandoff($order);

        $order->ready_to_ship_cleared_at = now();
        $order->ready_to_ship_cleared_by = (int) $user->id;
        $order->save();

        $fresh = $order->fresh() ?? $order;
        $this->postSellFlagsRefresher->refreshOrder($fresh);

        if ($wasLegacyHandoff) {
            $this->legacyReturnFollowUp->afterLegacyHandoff($user, $fresh->fresh() ?? $fresh);
        }

        return $this->flexiStagingMoveAfterHandoff($fresh->fresh() ?? $fresh);
    }

    private function flexiStagingMoveAfterHandoff(MarketplaceChannelOrder $order): ?string
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return null;
        }

        $shopId = (int) ($order->shop_ref ?? 0);
        if ($shopId <= 0) {
            return null;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        return $this->flexiStagingMove->afterFlexiOpsTrigger($shopId, $orderRef);
    }
}
