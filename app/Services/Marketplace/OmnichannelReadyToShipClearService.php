<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Shopee / TikTok Shop / Tokopedia ops: mark order left Siap kirim tab without waiting for shipped webhook.
 */
class OmnichannelReadyToShipClearService
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelPostSellOrderFlagsRefresher $postSellFlagsRefresher,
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

        if (filled($order->ready_to_ship_cleared_at ?? null)) {
            return false;
        }

        if ($this->qualifiesForReadyToShipTabClear($order)) {
            return true;
        }

        return $this->qualifiesForLegacyCourierHandoff($order);
    }

    /**
     * Current orders in Siap kirim (live bucket or stale stored ops_bucket_code).
     */
    public function qualifiesForReadyToShipTabClear(MarketplaceChannelOrder $order): bool
    {
        if (! $this->supportsReadyToShipClearChannel($order)) {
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
        if (! $this->supportsReadyToShipClearChannel($order)) {
            return false;
        }

        if ($this->qualifiesForReadyToShipTabClear($order)) {
            return false;
        }

        if ($this->orderHasAwbOpsTrail($order)) {
            return false;
        }

        if (! $this->orderIsOldEnoughForLegacyHandoff($order)) {
            return false;
        }

        if ($this->opsBucket->resolveOpsBucketCodeForOrder($order)
            === MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED) {
            return false;
        }

        return true;
    }

    private function supportsReadyToShipClearChannel(MarketplaceChannelOrder $order): bool
    {
        $channel = strtolower((string) $order->channel);

        return in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true);
    }

    private function orderHasAwbOpsTrail(MarketplaceChannelOrder $order): bool
    {
        if (filled($order->awb_printed_at ?? null)
            || filled($order->awb_scanned_at ?? null)
            || filled($order->awb_document_requested_at ?? null)
            || filled($order->awb_document_ready_at ?? null)) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
            $tracking = trim((string) ($order->tracking_number ?? ''));

            return $tracking !== '';
        }

        return false;
    }

    private function orderIsOldEnoughForLegacyHandoff(MarketplaceChannelOrder $order): bool
    {
        $minDays = max(1, (int) config('marketplace.ready_to_ship_clear.legacy_handoff_min_age_days', 14));
        $anchor = $order->marketplace_ordered_at ?? $order->first_received_at ?? $order->last_event_at;
        if ($anchor === null) {
            return false;
        }

        $cutoff = Carbon::now()->subDays($minDays)->startOfDay();

        return Carbon::parse($anchor)->lessThanOrEqualTo($cutoff);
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

    public function clear(User $user, MarketplaceChannelOrder $order): void
    {
        if (! $this->qualifiesForClear($order)) {
            throw new \InvalidArgumentException('Order tidak ada di tab Siap kirim atau sudah dikeluarkan.');
        }

        $order->ready_to_ship_cleared_at = now();
        $order->ready_to_ship_cleared_by = (int) $user->id;
        $order->save();

        $this->postSellFlagsRefresher->refreshOrder($order->fresh() ?? $order);
    }
}