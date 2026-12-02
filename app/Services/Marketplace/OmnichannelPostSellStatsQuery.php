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
    ) {}

    /**
     * @return array{posted: int, eligible_to_post: int, errors: int}
     */
    public function computeCountsFromDatabase(): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            return [
                'posted' => 0,
                'eligible_to_post' => 0,
                'errors' => 0,
            ];
        }

        $scope = $this->statsScopeQuery();

        $postedQuery = clone $scope;
        $this->sellPostOrderFilter->applyNativePosted($postedQuery);
        $posted = $postedQuery->count();

        $eligibleQuery = clone $scope;
        $this->sellPostOrderFilter->constrainEligibleForPosting($eligibleQuery);
        $this->sellPostOrderFilter->constrainNoPendingJubelioSellQueue($eligibleQuery);
        $eligible = $eligibleQuery->count();

        $errors = 0;

        foreach ((clone $scope)->where(function (Builder $q): void {
            $q->whereNull('posted_transaction_id')
                ->orWhere('posted_transaction_id', '<=', 0);
        })->cursor() as $order) {
            $bucket = $this->classifier->classify($order);
            if ($bucket === OmnichannelPostSellStatsClassifier::BUCKET_ERROR) {
                $errors++;
            }
        }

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