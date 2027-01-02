<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the marketplace what became of an order Aria still holds as unfinished, and says what changed (ari,
 * 2027-01-02: "if user can somehow know the status of the order, it will make decision making easier").
 *
 * One marketplace call per order. Used by "Ambil status terbaru" for a selected group on the orders page and
 * by `omnichannel:refresh-open-orders` for all of them. A new status is saved with the same steps as a push:
 * cancelled gives the units back, any other new status moves the order to its tab.
 */
class MarketplaceOrderStatusCheck
{
    public const RESULT_CANCELLED = 'cancelled';

    public const RESULT_MOVED = 'moved';

    public const RESULT_UNCHANGED = 'unchanged';

    public const RESULT_NO_ANSWER = 'no_answer';

    /** Nothing more is going to happen at the marketplace. */
    public const FINISHED_STATUSES = ['COMPLETED', 'CANCEL', 'CANCELED', 'CANCELLED'];

    public function __construct(
        private OmnichannelBuyerCancelMarketplaceReconcile $marketplaceSync,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private MarketplaceChannelOrderDetailEnricher $detailEnricher,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelDashboardCacheBuster $cacheBuster,
    ) {}

    /** Not completed, not cancelled and not closed by hand, as far as Aria knows. */
    public static function isOpen(MarketplaceChannelOrder $order): bool
    {
        return blank($order->ops_manually_finished_at ?? null)
            && ! in_array(
                MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status),
                self::FINISHED_STATUSES,
                true,
            );
    }

    /**
     * {@see isOpen()} for all orders, of any age. Least recently read first, so a run that was stopped goes
     * on where it stopped.
     *
     * @return Builder<MarketplaceChannelOrder>
     */
    public function openOrdersQuery(): Builder
    {
        return MarketplaceChannelOrder::query()
            ->whereIn('channel', [MarketplaceWebhookRecorder::CHANNEL_SHOPEE, MarketplaceWebhookRecorder::CHANNEL_TIKTOK])
            // A row can have no status at all, when the first push did not carry one.
            ->where(fn (Builder $q) => $q->whereNull('order_status')->orWhereNotIn('order_status', self::FINISHED_STATUSES))
            ->whereNull('ops_manually_finished_at')
            ->orderBy('detail_enriched_at')
            ->orderBy('id');
    }

    /**
     * What {@see check()} would do. Saves nothing.
     *
     * @return array{result: self::RESULT_*, before: string, after: string, units: float}
     */
    public function preview(MarketplaceChannelOrder $order): array
    {
        $before = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);
        $status = $this->marketplaceSync->readStatus($order);

        $result = match (true) {
            $status === null => self::RESULT_NO_ANSWER,
            $this->statusPresenter->isTerminalCancelledStatus((string) $order->channel, $status) => self::RESULT_CANCELLED,
            $status === $before, in_array($status, $this->noNewsFor($order), true) => self::RESULT_UNCHANGED,
            default => self::RESULT_MOVED,
        };
        $changed = in_array($result, [self::RESULT_CANCELLED, self::RESULT_MOVED], true);

        return [
            'result' => $result,
            'before' => $before,
            'after' => $changed ? (string) $status : $before,
            'units' => $result === self::RESULT_CANCELLED ? $this->unitsTakenFromStock($order) : 0.0,
        ];
    }

    /**
     * @return array{result: self::RESULT_*, before: string, after: string, units: float} units: given back to stock
     */
    public function check(MarketplaceChannelOrder $order): array
    {
        $before = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);
        $unitsBefore = $this->unitsTakenFromStock($order);

        $answer = $this->marketplaceSync->readAndSyncOrder($order, 'cek status', $this->noNewsFor($order));
        if ($answer['status'] === null) {
            // An order saved before its tab existed is in no tab, where nobody can find it.
            $this->workflowResolver->refreshOrder($order);

            return ['result' => self::RESULT_NO_ANSWER, 'before' => $before, 'after' => $before, 'units' => 0.0];
        }

        $order->refresh();
        $after = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);

        if (! $answer['cancelled']
            && ($order->detail_enriched_at === null
                || ($after !== $before && ! MarketplaceOrderShippedEvidence::statusIsShipped((string) $order->channel, $before)))) {
            $this->loadDetail($order);
            $after = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);
        }

        if ($after !== $before) {
            // The status was written without model events, so the tab counts are told here.
            $this->cacheBuster->bumpOpsBucketVersion();
        }

        return [
            'result' => match (true) {
                $answer['cancelled'] => self::RESULT_CANCELLED,
                $after !== $before => self::RESULT_MOVED,
                default => self::RESULT_UNCHANGED,
            },
            'before' => $before,
            'after' => $after,
            'units' => $answer['cancelled'] ? max(0.0, $unitsBefore - $this->unitsTakenFromStock($order)) : 0.0,
        ];
    }

    /** The tab an order is in now, and its error, for the message after a check. */
    public function whereItIs(MarketplaceChannelOrder $order): string
    {
        $bucket = $this->opsBucket->resolveOpsBucketCodeForOrder($order);
        $tab = $bucket === null ? '' : 'Ada di '.$this->opsBucket->cardTitle($bucket).'.';
        if (($order->return_queue_status ?? null) === OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION) {
            $tab = trim($tab.' Menunggu di halaman Retur.');
        }
        if (blank($order->error_status ?? null)) {
            return $tab;
        }

        $error = MarketplaceChannelOrderWorkflowStatus::errorLabel((string) $order->error_status) ?? (string) $order->error_status;

        return trim($tab.' Error: '.$error.'.');
    }

    /**
     * Marketplace statuses that must not replace Aria's own. After an AWB or a courier handoff Aria is ahead:
     * the marketplace may go on saying "waiting to ship" for a while.
     *
     * @return list<string>
     */
    private function noNewsFor(MarketplaceChannelOrder $order): array
    {
        $channel = strtolower((string) $order->channel);
        $waiting = MarketplacePaidOrderRecheck::WAITING_STATUSES[$channel] ?? [];
        $status = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);

        return in_array($status, $waiting, true) || MarketplaceOrderShippedEvidence::statusIsShipped($channel, $status)
            ? $waiting
            : [];
    }

    /** What goes back to the gudang when the order is cancelled. Less than it reserved when stock was short. */
    public function unitsTakenFromStock(MarketplaceChannelOrder $order): float
    {
        return (float) MarketplaceOnOrderReservation::query()
            ->where('channel', $order->channel)
            ->where('order_ref', $order->order_ref)
            ->sum('qty_moved');
    }

    /** The push that carried the new status never arrived: load what came with it (items, tracking number). */
    private function loadDetail(MarketplaceChannelOrder $order): void
    {
        try {
            $this->detailEnricher->enrichOrder($order, forceRefresh: true);
        } catch (Throwable $e) {
            Log::warning('Order status check: detail refresh after status change failed', [
                'channel' => $order->channel,
                'order_ref' => $order->order_ref,
                'message' => $e->getMessage(),
            ]);
        }
        $order->refresh();
    }
}
