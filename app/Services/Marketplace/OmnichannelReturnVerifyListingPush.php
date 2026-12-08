<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;

/**
 * Step 4: after physical verify — multi-channel listing push (no RETURN auto-post).
 */
class OmnichannelReturnVerifyListingPush
{
    public function __construct(
        private OmnichannelPostSellLineResolver $lineResolver,
        private MarketplaceListingStockPusher $pusher,
    ) {}

    public function verifyPushEnabled(): bool
    {
        $settings = app(OmnichannelReturnVerifyBundleSettings::class);

        return $settings->postVerifyListingEnabled() && ! $settings->bundleEnabled();
    }

    /**
     * @return array{listing: array{pushed: int, skipped: int, errors: list<string>}}
     */
    public function afterVerify(MarketplaceChannelOrder $order, User $user): array
    {
        $result = [
            'listing' => ['pushed' => 0, 'skipped' => 0, 'errors' => []],
        ];

        if (! $this->verifyPushEnabled()) {
            return $result;
        }

        $order->refresh();

        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($warehouseId <= 0) {
            $result['listing']['errors'][] = 'aria_warehouse_id kosong — tidak bisa push listing.';

            return $result;
        }

        $lines = $this->lineResolver->linesForOrder($order);
        if ($lines === []) {
            $result['listing']['errors'][] = 'Line return tidak ditemukan di shadow/reservasi.';

            return $result;
        }

        $result['listing'] = $this->pusher->pushAllChannelsForReturnLines(
            $lines,
            $warehouseId,
            (string) $order->order_ref,
        );

        return $result;
    }
}