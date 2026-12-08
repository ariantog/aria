<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Auto physical-verify + optional RETURN post after super-old courier handoff on return-queue statuses.
 */
class OmnichannelLegacyHandoffReturnFollowUp
{
    public function __construct(
        private OmnichannelMarketplaceReturnWorkflow $returnWorkflow,
        private OmnichannelReturnVerifyPostFollowUp $verifyPostFollowUp,
    ) {}

    public function afterLegacyHandoff(User $user, MarketplaceChannelOrder $order): void
    {
        if (! $this->returnWorkflow->hasReturnSignal($order)) {
            return;
        }

        $this->ensurePhysicallyVerified($user, $order);
        $order->refresh();

        $post = $this->verifyPostFollowUp->afterVerify($order);
        if ($post['posted']) {
            Log::info('Omnichannel legacy handoff posted RETURN', [
                'channel' => $order->channel,
                'order_ref' => $order->order_ref,
            ]);

            return;
        }

        if (filled($post['post_error'] ?? null)) {
            Log::info('Omnichannel legacy handoff RETURN deferred', [
                'channel' => $order->channel,
                'order_ref' => $order->order_ref,
                'reason' => $post['post_error'],
            ]);
        }
    }

    private function ensurePhysicallyVerified(User $user, MarketplaceChannelOrder $order): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'return_verified_at')) {
            return;
        }

        if ($order->return_verified_at !== null) {
            return;
        }

        $order->forceFill([
            'return_verified_at' => Carbon::now(),
            'return_verified_by' => (int) $user->id,
            'return_verify_note' => 'legacy courier handoff',
        ])->save();
    }
}