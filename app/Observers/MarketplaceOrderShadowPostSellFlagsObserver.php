<?php

namespace App\Observers;

use App\Models\MarketplaceOrderShadow;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;

class MarketplaceOrderShadowPostSellFlagsObserver
{
    public function __construct(
        private OmnichannelPostSellOrderFlagsRefresher $refresher,
    ) {}

    public function saved(MarketplaceOrderShadow $shadow): void
    {
        if (! $shadow->wasChanged('line_summary')) {
            return;
        }

        $this->refresher->refreshOrderForShadow($shadow);
    }
}