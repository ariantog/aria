<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a single marketplace_channel_orders row is in the post-sell lifecycle (`post_sell_shipped`), and the
 * 30-day window of the dashboard numbers.
 *
 * The two are separate on purpose. {@see orderInScope()} has NO age limit: it feeds the flags the cron posts
 * from, and an order without a SELL stays a candidate however old it is (ari, 2027-01-02).
 * {@see constrainRollingWindow()} only bounds dashboard counts and maintenance scans; never put it on the
 * cron's candidate list again.
 */
class OmnichannelPostSellStatsScope
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    public function orderInScope(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return false;
        }

        if (! in_array(strtolower((string) $order->channel), $this->eligibility->allowedChannels(), true)) {
            return false;
        }

        // Cancelled after it left the warehouse with an open reservation: the SELL is still owed
        // (it consumes the reservation), so the cron keeps the order in scope until it posts.
        if ($this->eligibility->cancelledAfterLeavingStillNeedsSell($order)) {
            return true;
        }

        if ($this->eligibility->orderIsCancelled($order)) {
            return false;
        }

        if ($this->sellPostOrderFilter->orderMatchesNativePosted($order)) {
            return true;
        }

        // Left the warehouse (scan, "Sudah diserahkan kurir" or shipped at the marketplace): its SELL is owed,
        // whatever the stored workflow stage still says. The stage is written after these flags.
        if ($this->eligibility->passesGate($order)) {
            return true;
        }

        if ($this->workflowResolver->columnsReady()) {
            $workflow = trim((string) ($order->workflow_status ?? ''));
            if ($workflow === '') {
                $workflow = $this->workflowResolver->resolveWorkflowStatus($order);
            }

            return in_array($workflow, [
                MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP,
                MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT,
                MarketplaceChannelOrderWorkflowStatus::COMPLETED,
            ], true);
        }

        return $this->eligibility->passesGate($order);
    }

    /**
     * SQL mirror of {@see orderInScope()} post-cancel checks (Siap Kirim + post-sell lifecycle).
     *
     * @param  Builder<MarketplaceChannelOrder>  $query
     */
    public function constrainMonitoringWorkflow(Builder $query): void
    {
        if ($this->workflowResolver->columnsReady()) {
            $query->whereIn('marketplace_channel_orders.workflow_status', [
                MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP,
                MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT,
                MarketplaceChannelOrderWorkflowStatus::COMPLETED,
            ]);

            return;
        }

        $query->where(function (Builder $outer): void {
            $first = true;
            foreach ([
                MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
                MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
            ] as $bucket) {
                $boolean = $first ? 'where' : 'orWhere';
                $first = false;
                $outer->{$boolean}(function (Builder $scoped) use ($bucket): void {
                    $this->opsBucket->applyOpsBucketFilter($scoped, $bucket, 'all', false);
                });
            }
        });
    }

    public function scopeKey(): string
    {
        $channels = $this->eligibility->allowedChannels();
        sort($channels);

        return hash('sha256', json_encode([
            'gate' => $this->eligibility->gateMode(),
            'max_age_days' => (int) config('marketplace.post_sell.max_age_days', 30),
            'channels' => $channels,
        ], JSON_THROW_ON_ERROR));
    }

    public function earliestRollingAnchor(): Carbon
    {
        $maxDays = (int) config('marketplace.post_sell.max_age_days', 30);

        return Carbon::now()->subDays($maxDays)->startOfDay();
    }

    /**
     * SQL mirror of {@see OmnichannelPostSellEligibility::passesRollingWindow()} anchor checks: the dashboard
     * numbers and maintenance scans look at recent orders only. Not for the posting candidates.
     *
     * @param  Builder<MarketplaceChannelOrder>  $query
     */
    public function constrainRollingWindow(Builder $query): void
    {
        $earliest = $this->earliestRollingAnchor();

        $query->where(function (Builder $outer) use ($earliest): void {
            $outer->where('marketplace_ordered_at', '>=', $earliest)
                ->orWhere(function (Builder $inner) use ($earliest): void {
                    $inner->where(function (Builder $nullAnchor): void {
                        $nullAnchor->whereNull('marketplace_ordered_at')
                            ->orWhere('marketplace_ordered_at', '');
                    })->where('last_event_at', '>=', $earliest);
                })
                ->orWhere(function (Builder $inner) use ($earliest): void {
                    $inner->where(function (Builder $nullBoth): void {
                        $nullBoth->whereNull('marketplace_ordered_at')
                            ->orWhere('marketplace_ordered_at', '');
                    })->where(function (Builder $nullLast): void {
                        $nullLast->whereNull('last_event_at')
                            ->orWhere('last_event_at', '');
                    })->where('first_received_at', '>=', $earliest);
                });
        });
    }
}
