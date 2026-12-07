<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
/**
 * After physical verify when Settings → Fulfillment auto-listing toggle is on: all-channel listing push.
 */
class OmnichannelReturnVerifyBundleFollowUp
{
    public function __construct(
        private OmnichannelReturnVerifyBundleSettings $bundleSettings,
        private OmnichannelReturnManualAllChannelsListingPush $manualAllChannels,
    ) {}

    public function shouldRunListing(): bool
    {
        return $this->bundleSettings->bundleEnabled();
    }

    /**
     * @return array{listing: array{pushed: int, skipped: int, errors: list<string>}}
     */
    public function afterVerifyListing(MarketplaceChannelOrder $order): array
    {
        $result = [
            'listing' => ['pushed' => 0, 'skipped' => 0, 'errors' => []],
        ];

        if (! $this->shouldRunListing()) {
            return $result;
        }

        $order->refresh();

        if ($this->manualAllChannels->canPush($order)) {
            $result['listing'] = $this->manualAllChannels->push($order);
        } else {
            $result['listing']['errors'][] = 'Push listing tidak tersedia (gudang / baris SKU).';
        }

        return $result;
    }

    /**
     * @param  array{listing: array{pushed: int, skipped: int, errors: list<string>}}  $bundle
     * @param  list<string>  $parts
     * @return list<string>
     */
    public function appendListingFlashParts(array $bundle, array $parts): array
    {
        $listing = $bundle['listing'];
        $pushed = (int) ($listing['pushed'] ?? 0);
        if ($pushed > 0) {
            $parts[] = 'Listing push: '.$pushed.' lokasi.';
        } elseif (($listing['errors'] ?? []) !== []) {
            $parts[] = 'Listing push gagal atau tidak ada target.';
        }

        return $parts;
    }
}