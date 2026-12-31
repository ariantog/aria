<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;

/**
 * After physical verify: post native RETURN (default ops path — not gated on OMNICHANNEL_POST_RETURNS).
 */
class OmnichannelReturnVerifyPostFollowUp
{
    public function __construct(
        private OmnichannelPostReturnEligibility $eligibility,
        private OmnichannelReturnOrderPoster $poster,
        private OmnichannelReturnVerifySellBackfill $sellBackfill,
        private ShopeeFlexiStagingMoveBack $flexiMoveBack,
    ) {}

    /**
     * @return array{posted: bool, skipped: bool, post_error: ?string, flexi_move_back?: bool}
     */
    public function afterVerify(MarketplaceChannelOrder $order): array
    {
        $result = [
            'posted' => false,
            'skipped' => false,
            'post_error' => null,
        ];

        $order->refresh();

        if ($this->eligibility->alreadyPosted($order)) {
            $result['skipped'] = true;

            return $result;
        }

        // FLEXI has no SELL before COMPLETED: the units come back from the FLEXI gudang by MOVE instead.
        $flexi = $this->flexiMoveBack->onReturnVerified($order);
        if ($flexi !== null) {
            $result['posted'] = $flexi['posted'];
            $result['skipped'] = ! $flexi['posted'];
            $result['post_error'] = $flexi['error'];
            $result['flexi_move_back'] = true;

            return $result;
        }

        $sellError = $this->sellBackfill->ensureSellExists($order);
        if ($sellError !== null) {
            $result['skipped'] = true;
            $result['post_error'] = $sellError;

            return $result;
        }

        $order->refresh();

        if (! $this->eligibility->isEligibleForPosting($order)) {
            $result['skipped'] = true;
            $result['post_error'] = $this->eligibility->rejectReason($order);

            return $result;
        }

        // Explicit live post on verify (shadow/dry-run is CLI harness only, not Verify).
        $post = $this->poster->postOrder($order, false);
        $result['posted'] = (bool) ($post['posted'] ?? false);
        $result['skipped'] = (bool) ($post['skipped'] ?? false);
        $result['post_error'] = isset($post['error']) && is_string($post['error']) ? $post['error'] : null;

        return $result;
    }

    /**
     * @param  array{posted: bool, skipped: bool, post_error: ?string, flexi_move_back?: bool}  $post
     * @param  list<string>  $parts
     * @return list<string>
     */
    public function appendFlashParts(array $post, array $parts): array
    {
        if ($post['posted'] && ($post['flexi_move_back'] ?? false)) {
            $parts[] = 'Unit dikembalikan dari gudang FLEXI ke gudang asal (MOVE).';
        } elseif ($post['posted']) {
            $parts[] = 'RETURN diposting — stok gudang bertambah.';
        } elseif (filled($post['post_error'])) {
            $parts[] = 'RETURN tidak diposting: '.$post['post_error'];
        } elseif ($post['skipped']) {
            $parts[] = 'RETURN sudah ada atau dilewati.';
        }

        return $parts;
    }

    /**
     * @param  array{posted: bool, skipped: bool, post_error: ?string}  $post
     */
    public function flashLevel(array $post, string $default = 'success'): string
    {
        if ($post['posted']) {
            return 'success';
        }
        if (filled($post['post_error'])) {
            return 'warning';
        }

        return $default;
    }
}
