<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Ops: "Tandai selesai" clears an order nobody has to look at any more from the Error tab and the active tabs,
 * one order or a group (ari, 2027-01-02: "user will need a button to clear the old error, either individually
 * or group"). It works on every order in the Error tab and on every unfinished order of more than 30 days;
 * {@see finishMode()} decides how:
 *
 * - Aria still thinks the order waits to be paid or packed: the marketplace is asked first. Cancelled there =
 *   the units go back and the error is gone; still open there = it is not closed, somebody has to ship it.
 *   No answer about an order of more than 30 days: it is closed and the units go back.
 * - It left the warehouse and has no SELL: only when the user says so, because after that nothing reminds
 *   anybody of the missing SELL. The units stay reserved; only a SELL uses them up.
 */
class OmnichannelMarkOrderFinishedService
{
    /** Start of the note on an order that was closed without a SELL, so those can be found again. */
    public const NOTE_WITHOUT_SELL = 'Ditutup tanpa SELL.';

    public const NOTE_NO_ANSWER = 'Ditutup, marketplace tidak menjawab.';

    /** Closes right away. */
    public const MODE_CLOSE = 'close';

    /** Left the warehouse without a SELL: the user has to confirm. */
    public const MODE_WITHOUT_SELL = 'without_sell';

    /** Not shipped as far as Aria knows: the marketplace is asked first. */
    public const MODE_CHECK = 'check';

    public const RESULT_CLOSED = 'closed';

    /** The marketplace had cancelled it: the order moved to Dibatalkan, there was nothing left to close. */
    public const RESULT_CANCELLED = 'cancelled';

    /** An order this old may be closed although the marketplace gives no answer. */
    public const OLD_AFTER_DAYS = 30;

    public function __construct(
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
        private OmnichannelPostSellStatsScope $postSellStatsScope,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_at')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_by');
    }

    /**
     * @return list<string>
     */
    public function qualifyingStatuses(string $channel, ?string $commercePlatform = null): array
    {
        $channel = strtolower(trim($channel));
        $isTokopedia = strtoupper((string) $commercePlatform) === 'TOKOPEDIA';

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return $this->normalizeStatusList(
                (array) config('marketplace.ops_manual_finish.shopee_statuses', ['TO_RETURN']),
            );
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $key = $isTokopedia ? 'tokopedia_statuses' : 'tiktok_statuses';

            return $this->normalizeStatusList((array) config("marketplace.ops_manual_finish.{$key}", []));
        }

        return [];
    }

    public function qualifiesForMarkFinished(MarketplaceChannelOrder $order): bool
    {
        if (! $this->columnsReady()) {
            return false;
        }

        if (filled($order->ops_manually_finished_at ?? null)) {
            return false;
        }

        $channel = strtolower((string) $order->channel);
        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return false;
        }

        if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
            return false;
        }

        $status = $this->normalizeOrderStatus((string) ($order->order_status ?? ''));
        if ($status === '') {
            return false;
        }

        $allowed = $this->qualifyingStatuses($channel, $order->commerce_platform);

        return in_array($status, $allowed, true);
    }

    public function qualifiesForPostSellErrorFinish(MarketplaceChannelOrder $order): bool
    {
        if (! $this->columnsReady()) {
            return false;
        }

        if (filled($order->ops_manually_finished_at ?? null)) {
            return false;
        }

        $channel = strtolower((string) $order->channel);
        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return false;
        }

        if (! $this->orderInPostSellShippedScope($order)) {
            return false;
        }

        $hasKpiError = Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_error')
            && (bool) ($order->post_sell_kpi_error ?? false);
        $blockReason = Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')
            ? trim((string) ($order->post_sell_block_reason ?? ''))
            : '';
        if (OmnichannelPostSellEligibility::flexiSaleIsWaiting($blockReason)) {
            $blockReason = '';
        }

        return $hasKpiError || $blockReason !== '';
    }

    /** Every order the Error tab lists. */
    public function qualifiesForErrorTabFinish(MarketplaceChannelOrder $order): bool
    {
        return $this->columnsReady()
            && blank($order->ops_manually_finished_at ?? null)
            && filled($order->error_status ?? null);
    }

    /**
     * An order this old that is still unfinished in Aria, with or without an error: an old order in Belum
     * Dibayar or Siap Proses has none, and staff must be able to clear it as well (ari, 2027-01-02).
     */
    public function qualifiesForOldOrderFinish(MarketplaceChannelOrder $order): bool
    {
        return $this->columnsReady()
            && MarketplaceOrderStatusCheck::isOpen($order)
            && $this->isOld($order);
    }

    public function canMarkFinished(MarketplaceChannelOrder $order): bool
    {
        return $this->qualifiesForMarkFinished($order)
            || $this->qualifiesForPostSellErrorFinish($order)
            || $this->qualifiesForErrorTabFinish($order)
            || $this->qualifiesForOldOrderFinish($order);
    }

    public function hasSell(MarketplaceChannelOrder $order): bool
    {
        return $this->sellPostGuard->nativeAlreadyPosted($order);
    }

    /**
     * What "Tandai selesai" will do with this order, from what Aria has stored. The orders page asks it for
     * every row.
     *
     * @return self::MODE_*
     */
    public function finishMode(MarketplaceChannelOrder $order): string
    {
        if ($this->waitsAtMarketplace($order)) {
            // Scanned or handed to the courier in Aria: it left, whatever the marketplace has heard so far.
            return $this->workflowResolver->orderEnteredSiapKirim($order) ? self::MODE_WITHOUT_SELL : self::MODE_CHECK;
        }

        // A cancelled order is in the post-sell scope only when it left before the cancel: its SELL is owed.
        if ($this->isCancelled($order) && ! $this->orderInPostSellShippedScope($order)) {
            return self::MODE_CLOSE;
        }

        return $this->hasSell($order) ? self::MODE_CLOSE : self::MODE_WITHOUT_SELL;
    }

    /**
     * @param  bool  $withoutSell  The user confirmed that an order that left without a SELL may be closed
     * @return self::RESULT_*
     *
     * @throws OmnichannelFinishWithoutSellException Left without a SELL and not confirmed
     * @throws OmnichannelFinishStillOpenException The marketplace still waits for this order, or gave no answer
     */
    public function markFinished(
        User $user,
        MarketplaceChannelOrder $order,
        ?string $note = null,
        bool $withoutSell = false,
    ): string {
        if (! $this->canMarkFinished($order)) {
            throw new \InvalidArgumentException('Order tidak memenuhi syarat tandai selesai atau sudah ditutup.');
        }

        $notePrefix = '';
        $neverLeft = false;
        $hasSell = $this->hasSell($order);
        if ($this->asksMarketplace($order)) {
            if ($this->finishMode($order) === self::MODE_CHECK) {
                // The user was not told that it may have left: if it did, the next click asks about the SELL.
                $withoutSell = false;
            }
            // After an AWB Aria's status can be one step ahead of the marketplace's: "still waiting" is no news then.
            $waiting = MarketplacePaidOrderRecheck::WAITING_STATUSES[strtolower((string) $order->channel)] ?? [];
            $answer = app(OmnichannelBuyerCancelMarketplaceReconcile::class)->readAndSyncOrder(
                $order,
                'tandai selesai',
                in_array($this->normalizeOrderStatus((string) $order->order_status), $waiting, true) ? $waiting : [],
            );
            $order = $order->fresh() ?? $order;
            if ($answer['cancelled'] && ! $this->canMarkFinished($order)) {
                return self::RESULT_CANCELLED;
            }

            $neverLeft = $this->finishMode($order) === self::MODE_CHECK;
            if ($neverLeft && ($answer['status'] !== null || ! $this->isOld($order))) {
                throw new OmnichannelFinishStillOpenException($answer['status']);
            }
        }

        if ($neverLeft) {
            $notePrefix = self::NOTE_NO_ANSWER;
        } elseif (! $hasSell && $this->finishMode($order) !== self::MODE_CLOSE) {
            if (! $withoutSell) {
                throw new OmnichannelFinishWithoutSellException;
            }
            $notePrefix = self::NOTE_WITHOUT_SELL;
        }

        $order->ops_manually_finished_at = now();
        $order->ops_manually_finished_by = (int) $user->id;

        if (Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_note')) {
            $fullNote = trim($notePrefix.' '.trim((string) $note));
            $order->ops_manually_finished_note = $fullNote !== '' ? mb_substr($fullNote, 0, 255) : null;
        }

        $order->save();

        if ($neverLeft) {
            // Gives the units back, unless the marketplace ever reported the parcel as shipped.
            app(MarketplaceOnOrderCancelRelease::class)
                ->releaseForOrder((string) $order->channel, (string) $order->order_ref);
        }

        $this->postSellFlagsRefresher->refreshOrder($order->fresh() ?? $order);

        return self::RESULT_CLOSED;
    }

    /** Closing this order starts with a call to the marketplace (a cancel whose push never arrived). */
    public function asksMarketplace(MarketplaceChannelOrder $order): bool
    {
        return $this->waitsAtMarketplace($order) && ! $this->hasSell($order);
    }

    /** Not shipped and not cancelled, as far as Aria knows. */
    private function waitsAtMarketplace(MarketplaceChannelOrder $order): bool
    {
        return ! $this->isCancelled($order)
            && ! MarketplaceOrderShippedEvidence::statusIsShipped((string) $order->channel, $order->order_status);
    }

    /** Cancelled at the marketplace, as far as Aria knows. Also read by the warning on the orders list. */
    public function isCancelled(MarketplaceChannelOrder $order): bool
    {
        return in_array($this->normalizeOrderStatus((string) $order->order_status), ['CANCEL', 'CANCELED', 'CANCELLED'], true);
    }

    private function isOld(MarketplaceChannelOrder $order): bool
    {
        $orderedAt = $order->marketplace_ordered_at ?? $order->first_received_at;

        return $orderedAt !== null && $orderedAt->lt(now()->subDays(self::OLD_AFTER_DAYS));
    }

    /**
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private function normalizeStatusList(array $statuses): array
    {
        $out = [];
        foreach ($statuses as $status) {
            $normalized = $this->normalizeOrderStatus((string) $status);
            if ($normalized !== '') {
                $out[$normalized] = $normalized;
            }
        }

        return array_values($out);
    }

    private function normalizeOrderStatus(string $status): string
    {
        $upper = strtoupper(trim($status));
        if ($upper === '') {
            return '';
        }

        return str_replace(' ', '_', $upper);
    }

    private function orderInPostSellShippedScope(MarketplaceChannelOrder $order): bool
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
            return (bool) ($order->post_sell_shipped ?? false);
        }

        return $this->postSellStatsScope->orderInScope($order);
    }
}
