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
        private OmnichannelLegacyCourierHandoffPolicy $legacyHandoff,
        private OmnichannelLegacyHandoffReturnFollowUp $legacyReturnFollowUp,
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

        if ($this->qualifiesForPlatformShippedHandoff($order)) {
            return true;
        }

        return $this->qualifiesForLegacyCourierHandoff($order);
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
        if ($this->columnsReady() && filled($order->ready_to_ship_cleared_at ?? null)) {
            return 'Order sudah diserahkan kurir sebelumnya.';
        }

        return 'Order tidak ada di tab Siap kirim.';
    }

    public function clear(User $user, MarketplaceChannelOrder $order): void
    {
        if ($this->columnsReady() && filled($order->ready_to_ship_cleared_at ?? null)) {
            $this->postSellFlagsRefresher->refreshOrder($order->fresh() ?? $order);

            return;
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
    }
}