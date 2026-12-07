<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
/**
 * After physical verify when bundle toggle on: post RETURN (if eligible) then all-channel listing push.
 */
class OmnichannelReturnVerifyBundleFollowUp
{
    public function __construct(
        private OmnichannelReturnVerifyBundleSettings $bundleSettings,
        private OmnichannelPostReturnEligibility $eligibility,
        private OmnichannelReturnOrderPoster $poster,
        private OmnichannelReturnManualAllChannelsListingPush $manualAllChannels,
    ) {}

    public function shouldRun(): bool
    {
        return $this->bundleSettings->bundleEnabled() && $this->eligibility->masterEnabled();
    }

    /**
     * @return array{
     *     posted: bool,
     *     post_skipped: bool,
     *     post_error: ?string,
     *     listing: array{pushed: int, skipped: int, errors: list<string>}
     * }
     */
    public function afterVerify(MarketplaceChannelOrder $order): array
    {
        $result = [
            'posted' => false,
            'post_skipped' => false,
            'post_error' => null,
            'listing' => ['pushed' => 0, 'skipped' => 0, 'errors' => []],
        ];

        if (! $this->shouldRun()) {
            return $result;
        }

        $order->refresh();

        if (! $this->eligibility->alreadyPosted($order) && $this->eligibility->isEligibleForPosting($order)) {
            $post = $this->poster->postOrder($order, false);
            $result['posted'] = (bool) ($post['posted'] ?? false);
            $result['post_skipped'] = (bool) ($post['skipped'] ?? false);
            $result['post_error'] = isset($post['error']) && is_string($post['error']) ? $post['error'] : null;
            $order->refresh();
        } elseif ($this->eligibility->alreadyPosted($order)) {
            $result['post_skipped'] = true;
        } else {
            $result['post_skipped'] = true;
            $result['post_error'] = $this->eligibility->rejectReason($order);
        }

        if ($this->manualAllChannels->canPush($order)) {
            $result['listing'] = $this->manualAllChannels->push($order);
        } else {
            $result['listing']['errors'][] = 'Push listing tidak tersedia (gudang / baris SKU).';
        }

        return $result;
    }

    /**
     * @param  array{
     *     posted: bool,
     *     post_skipped: bool,
     *     post_error: ?string,
     *     listing: array{pushed: int, skipped: int, errors: list<string>}
     * }  $bundle
     */
    public function flashMessage(array $bundle, string $orderRef): string
    {
        $parts = ['Return '.$orderRef.' diverifikasi.'];

        if ($bundle['posted']) {
            $parts[] = 'RETURN diposting.';
        } elseif ($bundle['post_skipped'] && filled($bundle['post_error'])) {
            $parts[] = 'RETURN tidak diposting: '.$bundle['post_error'];
        } elseif ($bundle['post_skipped']) {
            $parts[] = 'RETURN sudah ada atau dilewati.';
        }

        $listing = $bundle['listing'];
        $pushed = (int) ($listing['pushed'] ?? 0);
        if ($pushed > 0) {
            $parts[] = 'Listing push: '.$pushed.' lokasi.';
        } elseif (($listing['errors'] ?? []) !== []) {
            $parts[] = 'Listing push gagal atau tidak ada target.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array{
     *     posted: bool,
     *     post_skipped: bool,
     *     post_error: ?string,
     *     listing: array{pushed: int, skipped: int, errors: list<string>}
     * }  $bundle
     */
    public function flashLevel(array $bundle): string
    {
        if ($bundle['posted'] && (int) ($bundle['listing']['pushed'] ?? 0) > 0) {
            return 'success';
        }
        if ($bundle['posted'] || (int) ($bundle['listing']['pushed'] ?? 0) > 0) {
            return 'warning';
        }
        if (filled($bundle['post_error']) || ($bundle['listing']['errors'] ?? []) !== []) {
            return 'warning';
        }

        return 'success';
    }
}