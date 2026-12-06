<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * Maps in-scope channel orders to dashboard counter buckets (posted / eligible / errors).
 */
class OmnichannelPostSellStatsClassifier
{
    public const BUCKET_POSTED = 'posted';

    public const BUCKET_ELIGIBLE = 'eligible';

    public const BUCKET_ERROR = 'error';

    public function __construct(
        private OmnichannelPostSellStatsScope $scope,
        private OmnichannelPostSellEligibility $eligibility,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        private OmnichannelPostSellBlockEvaluator $blockEvaluator,
    ) {}

    /**
     * @return self::BUCKET_*|null null = out of scope or ignored (e.g. duplicate invoice pending link)
     */
    public function classify(MarketplaceChannelOrder $order): ?string
    {
        if (! $this->scope->orderInScope($order)) {
            return null;
        }

        if ($this->sellPostOrderFilter->orderMatchesNativePosted($order)) {
            return self::BUCKET_POSTED;
        }

        if ($this->sellPostGuard->verifiedPostedSellTransactionId($order) !== null) {
            return null;
        }

        if ($this->postSellFlagColumnsReady()) {
            if ((bool) ($order->has_sell_invoice ?? false)) {
                return null;
            }
        } elseif ($this->sellPostGuard->resolveExistingSellInvoice($order) !== null) {
            return null;
        }

        $expectedInvoice = trim((string) ($order->expected_sell_invoice ?? ''));
        if ($expectedInvoice === '') {
            return null;
        }

        if ($this->sellPostGuard->jubelioQueueBlocksNative($expectedInvoice, $order->order_ref)) {
            return null;
        }

        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return self::BUCKET_ERROR;
        }

        if ($this->blockEvaluator->primaryBlockReason($order) !== null) {
            return self::BUCKET_ERROR;
        }

        return self::BUCKET_ELIGIBLE;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function classifyAttributes(array $attributes): ?string
    {
        $order = new MarketplaceChannelOrder;
        $order->forceFill($attributes);
        if (isset($attributes['id'])) {
            $order->exists = true;
        }

        return $this->classify($order);
    }

    private function postSellFlagColumnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')
            && Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice');
    }
}