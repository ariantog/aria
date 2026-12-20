<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a single marketplace_channel_orders row counts toward native post-sell dashboard KPIs.
 */
class OmnichannelPostSellStatsScope
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelLegacyCourierHandoffPolicy $legacyHandoff,
    ) {}

    public function orderInScope(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return false;
        }

        if (! in_array(strtolower((string) $order->channel), $this->eligibility->allowedChannels(), true)) {
            return false;
        }

        if (! $this->eligibility->passesRollingWindow($order)) {
            return false;
        }

        if ($this->legacyHandoff->bypassesShippedGate($order)) {
            return true;
        }

        $bucket = $this->opsBucket->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform ?? null,
            $order->order_status,
            $order->awb_printed_at !== null,
            (int) ($order->posted_transaction_id ?? 0) > 0
                ? (int) $order->posted_transaction_id
                : null,
            $order->awb_scanned_at !== null,
            null,
            $this->opsBucket->orderReadyToShipCleared($order),
        );

        return in_array($bucket, [
            MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
            MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
        ], true);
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
     * SQL mirror of {@see OmnichannelPostSellEligibility::passesRollingWindow()} anchor checks.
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