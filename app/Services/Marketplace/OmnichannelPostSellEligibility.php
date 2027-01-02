<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Eligibility for omnichannel native SELL posting from marketplace_channel_orders.
 */
class OmnichannelPostSellEligibility
{
    /** The order has not left the warehouse yet: no AWB scan, no "Sudah diserahkan kurir", not shipped at the marketplace. */
    public const REJECT_SHIPPED_GATE = 'Order belum memenuhi gate shipped.';

    public const REJECT_FLEXI_MOVED_BACK = 'Unit FLEXI sudah dikembalikan ke gudang asal — tidak ada yang dijual.';

    /** FLEXI sale states that only need time, not a fix by ops ({@see flexiSaleIsWaiting()}). */
    public const FLEXI_WAIT_COMPLETED = 'SELL FLEXI menunggu order selesai (COMPLETED) di Shopee.';

    public const FLEXI_WAIT_ESCROW = 'SELL FLEXI menunggu nominal rupiah (escrow) dari Shopee. Dicek otomatis, SELL diposting begitu nominalnya ada.';

    /** Past the normal posting window the units must provably still be in the FLEXI gudang. */
    public const REJECT_FLEXI_OLD_WITHOUT_MOVE = 'SELL FLEXI tidak diposting otomatis: order lama tanpa MOVE ke gudang FLEXI. Pakai tombol Buat Transaksi Manual (FLEXI).';

    public const REJECT_JUBELIO_QUEUE = 'Jubelio queue SELL pending untuk invoice ini.';

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private JubelioSellInvoiceGuard $sellInvoiceGuard,
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        private MarketplaceSellPostGuard $sellPostGuard,
        private MarketplaceShippingAgentResolver $shippingAgentResolver,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
    ) {}

    public function masterEnabled(): bool
    {
        return (bool) config('marketplace.post_sell.enabled', false);
    }

    public function configDryRun(): bool
    {
        if ($this->masterEnabled()) {
            return false;
        }

        return (bool) config('marketplace.post_sell.dry_run', false);
    }

    public function gateMode(): string
    {
        return OmnichannelSettingStore::POST_SELL_GATE_SHIPPED;
    }

    /**
     * @return list<string>
     */
    public function allowedChannels(): array
    {
        $channels = config('marketplace.post_sell.channels', ['shopee']);
        if (! is_array($channels) || $channels === []) {
            return ['shopee'];
        }

        return array_values(array_unique(array_map('strtolower', $channels)));
    }

    public function passesChannelAllowlist(MarketplaceChannelOrder $order): bool
    {
        return in_array(strtolower((string) $order->channel), $this->allowedChannels(), true);
    }

    /**
     * Whether the order is younger than `marketplace.post_sell.max_age_days`.
     *
     * NOT a limit on posting (ari, 2027-01-02: "if the order is not marked as completed, either returned,
     * cancelled, or sold, then aria cron should still try to create the sell transaction"): the cron, the
     * button and the Verify backfill post an order of any age. It is only the border of "recent" for the
     * dashboard numbers and for a FLEXI order without its own MOVE ({@see flexiSaleReason()}).
     */
    public function passesRollingWindow(MarketplaceChannelOrder $order): bool
    {
        $maxDays = (int) config('marketplace.post_sell.max_age_days', 30);
        $anchor = $order->marketplace_ordered_at ?? $order->last_event_at ?? $order->first_received_at;
        if ($anchor === null) {
            return false;
        }

        $earliest = Carbon::now()->subDays($maxDays)->startOfDay();

        return Carbon::parse($anchor)->greaterThanOrEqualTo($earliest);
    }

    public function alreadyPosted(MarketplaceChannelOrder $order): bool
    {
        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return true;
        }

        $invoice = $this->resolveInvoice($order);

        return $this->sellPostGuard->jubelioQueueBlocksNative($invoice, $order->order_ref);
    }

    /**
     * Did the order leave the warehouse, so that its SELL is owed? The only thing that stops a SELL is a
     * cancel before the parcel left (ari, 2027-01-02). A cancelled order that did leave still gets it:
     * {@see cancelledAfterLeavingStillNeedsSell()}.
     */
    public function passesGate(MarketplaceChannelOrder $order): bool
    {
        if ($this->isCancelled($order)) {
            return $this->cancelledAfterLeavingStillNeedsSell($order);
        }

        return $this->passesShippedGate($order);
    }

    public function rejectReason(MarketplaceChannelOrder $order): ?string
    {
        if (! $this->passesChannelAllowlist($order)) {
            return 'Channel tidak diizinkan untuk native post.';
        }
        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return 'Transaction sudah ada.';
        }
        $invoice = $this->resolveInvoice($order);
        if ($this->sellPostGuard->jubelioQueueBlocksNative($invoice, $order->order_ref)) {
            return self::REJECT_JUBELIO_QUEUE;
        }
        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return $this->flexiSaleReason($order);
        }
        if ($this->isCancelled($order)) {
            if (! $this->cancelledAfterLeavingStillNeedsSell($order)) {
                return 'Order dibatalkan.';
            }
        } elseif (! $this->passesShippedGate($order)) {
            return self::REJECT_SHIPPED_GATE;
        }
        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return 'Gudang Aria belum dipetakan.';
        }

        return null;
    }

    /**
     * Never null: a FLEXI SELL is only posted by {@see ShopeeFlexiEscrowSellPoster}, with Shopee's rupiah
     * escrow amount (ari, 2026-12-31). FLEXI_WAIT_ESCROW = that poster may try now. Database only, this
     * also runs while a list page is painted.
     */
    public function flexiSaleReason(MarketplaceChannelOrder $order): string
    {
        if (ShopeeFlexiStagingMoveBack::movedBack((string) $order->order_ref)) {
            return self::REJECT_FLEXI_MOVED_BACK;
        }
        if ($this->isCancelled($order)) {
            return 'Order dibatalkan.';
        }
        if (! $this->orderStatusIsCompleted($order)) {
            return self::FLEXI_WAIT_COMPLETED;
        }
        // Escrow can take weeks, so there is no age limit. But an old order without its own MOVE was never
        // booked into the FLEXI gudang by Aria: its SELL would take another order's units.
        if (! $this->passesRollingWindow($order)
            && ! ShopeeFlexiStagingMovePoster::moveExistsForOrder((string) $order->order_ref)) {
            return self::REJECT_FLEXI_OLD_WITHOUT_MOVE;
        }

        return self::FLEXI_WAIT_ESCROW;
    }

    public static function flexiSaleIsWaiting(?string $reason): bool
    {
        return in_array(trim((string) $reason), [self::FLEXI_WAIT_COMPLETED, self::FLEXI_WAIT_ESCROW], true);
    }

    private function orderStatusIsCompleted(MarketplaceChannelOrder $order): bool
    {
        return MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status) === 'COMPLETED';
    }

    public function isEligibleForPosting(MarketplaceChannelOrder $order): bool
    {
        return $this->rejectReason($order) === null;
    }

    /**
     * Detail-page manual post (not dry-run): shipped gate + mapped warehouse, excluding already-linked native/Jubelio block.
     * An order of any age ({@see passesRollingWindow()}).
     */
    public function canOfferManualPost(MarketplaceChannelOrder $order): bool
    {
        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return false;
        }

        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return false;
        }
        if (! $this->passesChannelAllowlist($order)) {
            return false;
        }
        $cancelled = $this->isCancelled($order);
        if ($cancelled && ! $this->cancelledAfterLeavingStillNeedsSell($order)) {
            return false;
        }
        // Cancelled past this point = it left the warehouse.
        if (! $cancelled
            && ! $this->passesShippedGate($order)
            && ! $this->passesReadyToShipInstantManualOverride($order)
            && ! $this->manualCourierHandoffSetsSellPostEligible($order)) {
            return false;
        }
        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return false;
        }

        return true;
    }

    /**
     * Shopee READY_TO_SHIP / RETRY_SHIP / PROCESSED (post-AWB webhook) + AWB printed + instant courier: manual-post before SHIPPED.
     */
    public function passesReadyToShipInstantManualOverride(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        $status = strtoupper(trim((string) ($order->order_status ?? '')));
        if (! in_array($status, ['READY_TO_SHIP', 'RETRY_SHIP', 'PROCESSED'], true)) {
            return false;
        }

        if ($order->awb_printed_at === null) {
            return false;
        }

        return $this->shippingAgentResolver->isInstantOrSameDay(
            filled($order->shipping_agent ?? null) ? (string) $order->shipping_agent : null,
        );
    }

    /**
     * Order cancelled AFTER it left the warehouse ({@see MarketplaceOnOrderCancelRelease::parcelLeft()})
     * while its reservation is still open and no SELL exists yet.
     *
     * The parcel is physically gone, so the SELL must still be posted (it consumes the reservation);
     * the stock then comes back only through Returns → Verify. Without this the reservation would
     * stay in on_order forever: cancel release skips post-handoff orders and the poster rejected
     * every cancelled order.
     *
     * The cron posts it like any other order that left, with or without a scan in Aria. An AWB scan alone
     * is not "left" here: ops scan while packing ({@see MarketplaceOnOrderCancelRelease::parcelLeft()}).
     *
     * "Reserve moves quantity" is permanent ({@see MarketplaceOnOrderQtyMover}).
     */
    public function cancelledAfterLeavingStillNeedsSell(MarketplaceChannelOrder $order): bool
    {
        if (! app(MarketplaceOnOrderQtyMover::class)->enabled()) {
            return false;
        }
        if (! $this->isCancelled($order)) {
            return false;
        }
        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return false;
        }
        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return false;
        }

        if (! app(MarketplaceOnOrderCancelRelease::class)->hasActiveReservations(
            (string) $order->channel,
            (string) $order->order_ref,
        )) {
            return false;
        }

        return app(MarketplaceOnOrderCancelRelease::class)->parcelLeft($order);
    }

    public function orderIsCancelled(MarketplaceChannelOrder $order): bool
    {
        return $this->isCancelled($order);
    }

    public function resolveInvoice(MarketplaceChannelOrder $order): string
    {
        return $this->sellPostGuard->resolveCanonicalSellInvoice($order);
    }

    private function passesShippedGate(MarketplaceChannelOrder $order): bool
    {
        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return $this->orderStatusIsCompleted($order);
        }

        if ($this->workflowResolver->columnsReady()) {
            return $this->workflowResolver->orderLeftWarehouseForSellPosting($order);
        }

        if ($this->manualCourierHandoffSetsSellPostEligible($order)) {
            return true;
        }

        return $this->marketplaceCourierHasPickedUp($order);
    }

    /**
     * Path 1: Sudah diserahkan kurir — always satisfies native post-sell shipped gate.
     */
    public function manualCourierHandoffSetsSellPostEligible(MarketplaceChannelOrder $order): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_at')
            && filled($order->ready_to_ship_cleared_at ?? null);
    }

    /**
     * Marketplace order_status is post-pickup (in transit / completed). AWB minta/unduh alone must not qualify.
     * Only the gate of a database without workflow columns; otherwise
     * {@see MarketplaceChannelOrderWorkflowResolver::orderLeftWarehouseForSellPosting()} decides.
     */
    public function marketplaceCourierHasPickedUp(MarketplaceChannelOrder $order): bool
    {
        $bucket = $this->opsBucket->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform,
            $order->order_status,
            false,
            (int) ($order->posted_transaction_id ?? 0) > 0
                ? (int) $order->posted_transaction_id
                : null,
            $order->awb_scanned_at !== null,
            null,
            false,
        );

        return in_array($bucket, [
            MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
            MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
        ], true);
    }

    private function isCancelled(MarketplaceChannelOrder $order): bool
    {
        $bucket = $this->opsBucket->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform,
            $order->order_status,
            false,
            null,
            null,
            null,
            $this->manualCourierHandoffSetsSellPostEligible($order),
        );

        return $bucket === MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED;
    }
}
