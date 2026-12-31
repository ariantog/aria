<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;

/**
 * Arianto returns UI: Verify/Partial visible when SELL exists and no RETURN submitted yet.
 */
class OmnichannelReturnVerifyPartialVisibility
{
    public function __construct(
        private OmnichannelReturnQueueReconciler $reconciler,
        private OmnichannelMarketplaceReturnWorkflow $workflow,
        private ShopeeFlexiStagingMoveBack $flexiMoveBack,
    ) {}

    public function sellExists(MarketplaceChannelOrder $order, int $resolvedSellTxnId = 0): bool
    {
        if ($resolvedSellTxnId > 0) {
            return true;
        }

        return $this->reconciler->linkedSellExists($order);
    }

    public function returnAlreadySubmitted(
        MarketplaceChannelOrder $order,
        ?int $detectedReturnTxnId = null,
    ): bool {
        if ((int) ($order->posted_return_transaction_id ?? 0) > 0) {
            return true;
        }

        if ($detectedReturnTxnId !== null && $detectedReturnTxnId > 0) {
            return true;
        }

        return $this->workflow->workflowStatus($order) === OmnichannelMarketplaceReturnWorkflow::STATUS_POSTED;
    }

    public function mayShowVerifyOrPartial(
        MarketplaceChannelOrder $order,
        int $resolvedSellTxnId,
        ?int $detectedReturnTxnId,
        bool $verifyColumnsReady,
    ): bool {
        if (! $verifyColumnsReady || $this->reconciler->isDismissed($order)) {
            return false;
        }

        if ($this->returnAlreadySubmitted($order, $detectedReturnTxnId)) {
            return false;
        }

        return $this->sellExists($order, $resolvedSellTxnId)
            || $this->flexiMoveBack->canBringBackOnVerify($order);
    }
}
