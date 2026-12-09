<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;

/**
 * Legacy hook after physical verify — automatic multi-channel listing push is disabled.
 */
class OmnichannelReturnVerifyListingPush
{
    public function verifyPushEnabled(): bool
    {
        return false;
    }

    /**
     * @return array{listing: array{pushed: int, skipped: int, errors: list<string>}}
     */
    public function afterVerify(MarketplaceChannelOrder $order, User $user): array
    {
        return [
            'listing' => ['pushed' => 0, 'skipped' => 0, 'errors' => []],
        ];
    }
}