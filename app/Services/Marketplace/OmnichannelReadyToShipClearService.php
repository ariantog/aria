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

        $channel = strtolower((string) $order->channel);
        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return false;
        }

        if (filled($order->ready_to_ship_cleared_at ?? null)) {
            return false;
        }

        if ($this->opsBucket->resolveOpsBucketCodeForOrder($order)
            === MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP) {
            return true;
        }

        return $this->storedOpsBucketCode($order) === MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP;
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