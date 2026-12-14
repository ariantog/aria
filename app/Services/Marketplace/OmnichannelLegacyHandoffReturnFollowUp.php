<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;

/**
 * Reserved hook after super-old courier handoff on return-queue statuses.
 *
 * Legacy handoff only clears Siap kirim / bypasses native SELL shipped gate (#1551).
 * RETURN stock posts only via Omnichannel → Returns → Verify (explicit physical attestation).
 */
class OmnichannelLegacyHandoffReturnFollowUp
{
    public function afterLegacyHandoff(User $user, MarketplaceChannelOrder $order): void
    {
        // Intentionally no-op: do not stamp return_verified_at or post RETURN from handoff.
    }
}