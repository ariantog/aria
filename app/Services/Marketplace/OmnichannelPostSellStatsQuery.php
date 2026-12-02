<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Full-scan queries for native post-sell dashboard KPIs (reconcile / cold snapshot).
 */
class OmnichannelPostSellStatsQuery
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelPostSellStatsScope $scope,
        private OmnichannelPostSellStatsClassifier $classifier,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        private OmnichannelPostSellStatsChannelRecount $channelRecount,
    ) {}

    /**
     * @param  (callable('posted'|'eligible_to_post'|'errors'|'indexing'): void)|null  $onBeforeCount
     * @return array{posted: int, eligible_to_post: int, errors: int}
     */
    public function computeCountsFromDatabase(?callable $onBeforeCount = null): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            return [
                'posted' => 0,
                'eligible_to_post' => 0,
                'errors' => 0,
            ];
        }

        if ($this->channelRecount->canUseChannelRecount()) {
            return $this->channelRecount->computeCounts($onBeforeCount);
        }

        $expectedInvoiceOnly = Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice');
        $scope = $this->statsScopeQuery();

        if ($onBeforeCount !== null) {
            $onBeforeCount('posted');
        }
        $postedQuery = clone $scope;
        $this->sellPostOrderFilter->applyNativePosted($postedQuery);
        $posted = $postedQuery->count();

        if ($onBeforeCount !== null) {
            $onBeforeCount('eligible_to_post');
        }
        $eligibleQuery = clone $scope;
        $this->sellPostOrderFilter->constrainEligibleForPosting($eligibleQuery, $expectedInvoiceOnly);
        $this->sellPostOrderFilter->constrainNoPendingJubelioSellQueue($eligibleQuery, $expectedInvoiceOnly);
        $eligible = $eligibleQuery->count();

        if ($onBeforeCount !== null) {
            $onBeforeCount('errors');
        }
        $errorsQuery = clone $scope;
        $this->sellPostOrderFilter->apply(
            $errorsQuery,
            OmnichannelSellPostOrderFilter::FILTER_BLOCKED,
            $expectedInvoiceOnly,
        );
        $errors = $errorsQuery->count();

        return [
            'posted' => $posted,
            'eligible_to_post' => $eligible,
            'errors' => $errors,
        ];
    }

    /**
     * @return Builder<MarketplaceChannelOrder>
     */
    public function statsScopeQuery(): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', $this->eligibility->allowedChannels());

        $this->scope->constrainRollingWindow($query);

        $query->where(function (Builder $outer): void {
            $first = true;
            foreach ([
                MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
                MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
            ] as $bucket) {
                $boolean = $first ? 'where' : 'orWhere';
                $first = false;
                $outer->{$boolean}(function (Builder $scoped) use ($bucket): void {
                    $this->opsBucket->applyOpsBucketFilter($scoped, $bucket, 'all');
                });
            }
        });

        return $query;
    }
}