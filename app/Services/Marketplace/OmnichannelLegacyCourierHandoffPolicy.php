<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Super-old omnichannel rows without a real AWB/resi: ops courier handoff outside Siap kirim tab.
 */
class OmnichannelLegacyCourierHandoffPolicy
{
    public function supportsChannel(MarketplaceChannelOrder $order): bool
    {
        $channel = strtolower((string) $order->channel);

        return in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true);
    }

    /**
     * Minta-AWB attempt alone does not count — only printed/scanned/ready label or resi on file.
     */
    public function orderHasMaterialAwbTrail(MarketplaceChannelOrder $order): bool
    {
        if (filled($order->awb_printed_at ?? null)
            || filled($order->awb_scanned_at ?? null)
            || filled($order->awb_document_ready_at ?? null)) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            $tracking = trim((string) ($order->tracking_number ?? ''));

            return $tracking !== '';
        }

        return false;
    }

    public function orderIsOldEnough(MarketplaceChannelOrder $order): bool
    {
        $minDays = max(1, (int) config('marketplace.ready_to_ship_clear.legacy_handoff_min_age_days', 14));
        $anchor = $order->marketplace_ordered_at
            ?? $order->first_received_at
            ?? $order->last_event_at
            ?? $order->created_at;
        if ($anchor === null) {
            return false;
        }

        $cutoff = Carbon::now()->subDays($minDays)->startOfDay();

        return Carbon::parse($anchor)->lessThanOrEqualTo($cutoff);
    }

    /**
     * Eligible for Sudah diserahkan kurir outside the Siap kirim tab (ops position gates skipped).
     */
    public function qualifiesForHandoff(
        MarketplaceChannelOrder $order,
        bool $alreadyReadyToShipTabClear,
    ): bool {
        if (! $this->supportsChannel($order)) {
            return false;
        }

        if ($alreadyReadyToShipTabClear) {
            return false;
        }

        if ($this->orderHasMaterialAwbTrail($order)) {
            return false;
        }

        return $this->orderIsOldEnough($order);
    }

    /**
     * After legacy handoff, native post-sell cron may treat the row as shipped-window eligible.
     */
    public function bypassesShippedGate(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'ready_to_ship_cleared_at')) {
            return false;
        }

        if (blank($order->ready_to_ship_cleared_at ?? null)) {
            return false;
        }

        if (! $this->supportsChannel($order)) {
            return false;
        }

        if ($this->orderHasMaterialAwbTrail($order)) {
            return false;
        }

        return $this->orderIsOldEnough($order);
    }
}