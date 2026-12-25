<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Models\User;
/**
 * Partial RETURN prefill entry from Current orders / channel order detail (no marketplace return row required).
 */
class OmnichannelChannelOrderPartialReturnEntryService
{
    public function __construct(
        private OmnichannelReturnPartialPrefillService $partialPrefill,
        private OmnichannelReturnVerifyPartialVisibility $visibility,
        private OmnichannelReturnQueueReconciler $reconciler,
        private OmnichannelPostReturnEligibility $eligibility,
    ) {}

    /**
     * @return array{can_offer: bool, block_reason: ?string, url: ?string}
     */
    public function offerState(MarketplaceChannelOrder $order, ?User $viewer, string $urlChannel, string $orderRef): array
    {
        $empty = ['can_offer' => false, 'block_reason' => null, 'url' => null];

        if (! Omnichannel::userCanOrders($viewer) || ! Transaction::userCanAccessType($viewer, 'return')) {
            return $empty;
        }

        if (! $this->eligibility->passesChannelAllowlist($order)) {
            return ['can_offer' => false, 'block_reason' => 'Channel tidak diizinkan untuk RETURN.', 'url' => null];
        }

        $detectedReturnId = $this->reconciler->detectExistingReturnTransactionId($order);
        if ($this->visibility->returnAlreadySubmitted($order, $detectedReturnId)) {
            return $empty;
        }

        if (! $this->visibility->sellExists($order, (int) ($order->posted_transaction_id ?? 0))) {
            return ['can_offer' => false, 'block_reason' => 'Invoice jual belum ada — buat SELL dulu.', 'url' => null];
        }

        if ($this->reconciler->isDismissed($order)) {
            return $empty;
        }

        $reject = $this->partialPrefill->rejectReasonForOrderDetailEntry($order);
        if ($reject !== null) {
            return ['can_offer' => true, 'block_reason' => $reject, 'url' => null];
        }

        return [
            'can_offer' => true,
            'block_reason' => null,
            'url' => route('omnichannel.orders.create-partial-return', [
                'channel' => strtolower($urlChannel),
                'orderRef' => $orderRef,
            ]),
        ];
    }
}