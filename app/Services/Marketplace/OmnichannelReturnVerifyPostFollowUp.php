<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;

/**
 * After physical verify: post native RETURN when OMNICHANNEL_POST_RETURNS master gate is on.
 */
class OmnichannelReturnVerifyPostFollowUp
{
    public function __construct(
        private OmnichannelPostReturnEligibility $eligibility,
        private OmnichannelReturnOrderPoster $poster,
    ) {}

    /**
     * @return array{
     *     posted: bool,
     *     skipped: bool,
     *     post_error: ?string,
     *     master_off: bool
     * }
     */
    public function afterVerify(MarketplaceChannelOrder $order): array
    {
        $result = [
            'posted' => false,
            'skipped' => false,
            'post_error' => null,
            'master_off' => false,
        ];

        if (! $this->eligibility->masterEnabled()) {
            $result['skipped'] = true;
            $result['master_off'] = true;

            return $result;
        }

        $order->refresh();

        if ($this->eligibility->alreadyPosted($order)) {
            $result['skipped'] = true;

            return $result;
        }

        if (! $this->eligibility->isEligibleForPosting($order)) {
            $result['skipped'] = true;
            $result['post_error'] = $this->eligibility->rejectReason($order);

            return $result;
        }

        $post = $this->poster->postOrder($order, false);
        $result['posted'] = (bool) ($post['posted'] ?? false);
        $result['skipped'] = (bool) ($post['skipped'] ?? false);
        $result['post_error'] = isset($post['error']) && is_string($post['error']) ? $post['error'] : null;

        return $result;
    }

    /**
     * @param  array{
     *     posted: bool,
     *     skipped: bool,
     *     post_error: ?string,
     *     master_off: bool
     * }  $post
     */
    public function appendFlashParts(array $post, array $parts): array
    {
        if ($post['master_off']) {
            $parts[] = 'RETURN tidak diposting (OMNICHANNEL_POST_RETURNS off).';

            return $parts;
        }

        if ($post['posted']) {
            $parts[] = 'RETURN diposting — stok gudang bertambah.';
        } elseif (filled($post['post_error'])) {
            $parts[] = 'RETURN tidak diposting: '.$post['post_error'];
        } elseif ($post['skipped']) {
            $parts[] = 'RETURN sudah ada atau dilewati.';
        }

        return $parts;
    }

    /**
     * @param  array{
     *     posted: bool,
     *     skipped: bool,
     *     post_error: ?string,
     *     master_off: bool
     * }  $post
     */
    public function flashLevel(array $post, string $default = 'success'): string
    {
        if ($post['posted']) {
            return 'success';
        }
        if ($post['master_off']) {
            return $default;
        }
        if (filled($post['post_error'])) {
            return 'warning';
        }

        return $default;
    }
}