<?php

namespace App\Services\Marketplace;

use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Per-channel post-sell KPI recount using expected_sell_invoice anti-joins (no per-row CONCAT exists).
 */
class OmnichannelPostSellStatsChannelRecount
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelPostSellStatsScope $scope,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        private OmnichannelPostSellStatsInvoiceIndex $invoiceIndex,
    ) {}

    /**
     * @param  (callable('posted'|'eligible_to_post'|'errors'|'indexing'): void)|null  $onBeforeCount
     * @return array{posted: int, eligible_to_post: int, errors: int}
     */
    public function computeCounts(?callable $onBeforeCount = null): array
    {
        if ($this->useKpiFlagRecount()) {
            return $this->computeCountsFromKpiFlags($onBeforeCount);
        }

        $channels = $this->eligibility->allowedChannels();
        $useFlags = $this->useDenormalizedFlags();

        $anySellTaken = [];
        $nativePostedTxnIds = [];

        if ($useFlags) {
            $nativePostedTxnIds = $this->scopedNativeMarketplacePostedTransactionIds();
        } else {
            if ($onBeforeCount !== null) {
                $onBeforeCount('indexing');
            }

            $expectedInvoices = $this->scopedExpectedSellInvoices();
            $anySellTaken = $this->invoiceIndex->anySellInvoicesTaken($expectedInvoices);
            $scopedWarehouseIds = $this->scopedWarehouseIds();
            $nativePostedTxnIds = $this->scopedNativeMarketplacePostedTransactionIds();
            if ($nativePostedTxnIds === []) {
                $nativePostedTxnIds = $this->invoiceIndex->nativeMarketplacePostedTransactionIds($scopedWarehouseIds);
            }
        }

        $posted = 0;
        $eligible = 0;
        $errors = 0;

        if ($onBeforeCount !== null) {
            $onBeforeCount('posted');
        }
        foreach ($channels as $channel) {
            if ($onBeforeCount !== null) {
                $onBeforeCount("posted:{$channel}");
            }
            $query = $this->channelScopeQuery($channel);
            if ($nativePostedTxnIds === []) {
                if ($useFlags) {
                    $query->whereRaw('0 = 1');
                } else {
                    $this->sellPostOrderFilter->applyNativePosted($query);
                }
            } else {
                $this->sellPostOrderFilter->constrainNativePostedForRecount($query, $nativePostedTxnIds);
            }
            $posted += $query->count();
        }

        if ($onBeforeCount !== null) {
            $onBeforeCount('eligible_to_post');
        }
        foreach ($channels as $channel) {
            if ($onBeforeCount !== null) {
                $onBeforeCount("eligible_to_post:{$channel}");
            }
            $query = $this->channelScopeQuery($channel);
            if ($useFlags) {
                $this->constrainEligibleWithFlags($query);
            } else {
                $this->sellPostOrderFilter->constrainEligibleForPostingWithInvoiceLists($query, $anySellTaken);
            }
            $eligible += $query->count();
        }

        if ($onBeforeCount !== null) {
            $onBeforeCount('errors');
        }
        foreach ($channels as $channel) {
            if ($onBeforeCount !== null) {
                $onBeforeCount("errors:{$channel}");
            }
            $query = $this->channelScopeQuery($channel);
            if ($useFlags) {
                $this->constrainBlockedWithFlags($query);
            } else {
                $this->sellPostOrderFilter->constrainBlockedForRecount($query, $anySellTaken);
            }
            $errors += $query->count();
        }

        return [
            'posted' => $posted,
            'eligible_to_post' => $eligible,
            'errors' => $errors,
        ];
    }

    /**
     * @return array<string, array{posted: int, eligible_to_post: int, errors: int}>
     */
    public function computeCountsByChannel(): array
    {
        $channels = $this->eligibility->allowedChannels();
        $useFlags = $this->useDenormalizedFlags();

        if ($useFlags) {
            $anySellTaken = [];
            $nativePostedTxnIds = $this->scopedNativeMarketplacePostedTransactionIds();
        } else {
            $scopedWarehouseIds = $this->scopedWarehouseIds();
            $expectedInvoices = $this->scopedExpectedSellInvoices();
            $anySellTaken = $this->invoiceIndex->anySellInvoicesTaken($expectedInvoices);
            $nativePostedTxnIds = $this->scopedNativeMarketplacePostedTransactionIds();
            if ($nativePostedTxnIds === []) {
                $nativePostedTxnIds = $this->invoiceIndex->nativeMarketplacePostedTransactionIds($scopedWarehouseIds);
            }
        }

        $byChannel = [];

        foreach ($channels as $channel) {
            $postedQuery = $this->channelScopeQuery($channel);
            if ($nativePostedTxnIds === []) {
                if ($useFlags) {
                    $postedQuery->whereRaw('0 = 1');
                } else {
                    $this->sellPostOrderFilter->applyNativePosted($postedQuery);
                }
            } else {
                $this->sellPostOrderFilter->constrainNativePostedForRecount($postedQuery, $nativePostedTxnIds);
            }

            $eligibleQuery = $this->channelScopeQuery($channel);
            if ($useFlags) {
                $this->constrainEligibleWithFlags($eligibleQuery);
            } else {
                $this->sellPostOrderFilter->constrainEligibleForPostingWithInvoiceLists($eligibleQuery, $anySellTaken);
            }

            $errorsQuery = $this->channelScopeQuery($channel);
            if ($useFlags) {
                $this->constrainBlockedWithFlags($errorsQuery);
            } else {
                $this->sellPostOrderFilter->constrainBlockedForRecount($errorsQuery, $anySellTaken);
            }

            $byChannel[$channel] = [
                'posted' => $postedQuery->count(),
                'eligible_to_post' => $eligibleQuery->count(),
                'errors' => $errorsQuery->count(),
            ];
        }

        return $byChannel;
    }

    /**
     * @return list<int>
     */
    private function scopedWarehouseIds(): array
    {
        return $this->baseStatsScopeQuery()
            ->where('aria_warehouse_id', '>', 0)
            ->distinct()
            ->pluck('aria_warehouse_id')
            ->map(static fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Native marketplace SELL transaction ids linked from in-scope channel orders only (bounded scan).
     *
     * @return list<int>
     */
    private function scopedNativeMarketplacePostedTransactionIds(): array
    {
        $candidateIds = $this->baseStatsScopeQuery()
            ->where('marketplace_channel_orders.posted_transaction_id', '>', 0)
            ->distinct()
            ->pluck('marketplace_channel_orders.posted_transaction_id')
            ->map(static fn ($v) => (int) $v)
            ->filter(static fn (int $id) => $id > 0)
            ->values()
            ->all();

        if ($candidateIds === []) {
            return [];
        }

        return Transaction::query()
            ->whereIn('id', $candidateIds)
            ->where('type', Transaction::TYPE_SELL)
            ->where('submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE)
            ->pluck('id')
            ->map(static fn ($v) => (int) $v)
            ->all();
    }

    /**
     * @return list<string>
     */
    private function scopedExpectedSellInvoices(): array
    {
        $query = $this->baseStatsScopeQuery()
            ->whereNotNull('expected_sell_invoice')
            ->where('expected_sell_invoice', '!=', '');

        return $query->distinct()->pluck('expected_sell_invoice')
            ->map(static fn ($v) => (string) $v)
            ->all();
    }

    /**
     * @return Builder<\App\Models\MarketplaceChannelOrder>
     */
    public function channelScopeQuery(string $channel): Builder
    {
        return $this->baseStatsScopeQuery()->where('channel', strtolower($channel));
    }

    /**
     * @return Builder<\App\Models\MarketplaceChannelOrder>
     */
    private function baseStatsScopeQuery(): Builder
    {
        $query = \App\Models\MarketplaceChannelOrder::query()
            ->whereIn('channel', $this->eligibility->allowedChannels());

        $this->scope->constrainRollingWindow($query);

        if ($this->useDenormalizedFlags()) {
            $query->where('post_sell_shipped', true);
        } else {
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
        }

        return $query;
    }

    public function canUseChannelRecount(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')
            && Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice');
    }

    public function useDenormalizedFlags(): bool
    {
        return $this->canUseChannelRecount()
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')
            && Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice');
    }

    public function useKpiFlagRecount(): bool
    {
        return $this->useDenormalizedFlags()
            && Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_error');
    }

    /**
     * @param  (callable('posted'|'eligible_to_post'|'errors'|'indexing'): void)|null  $onBeforeCount
     * @return array{posted: int, eligible_to_post: int, errors: int}
     */
    private function computeCountsFromKpiFlags(?callable $onBeforeCount = null): array
    {
        $channels = $this->eligibility->allowedChannels();
        $posted = 0;
        $eligible = 0;
        $errors = 0;

        if ($onBeforeCount !== null) {
            $onBeforeCount('posted');
        }
        foreach ($channels as $channel) {
            $posted += $this->channelScopeQuery($channel)
                ->where('native_marketplace_posted', true)
                ->count();
        }

        if ($onBeforeCount !== null) {
            $onBeforeCount('eligible_to_post');
        }
        foreach ($channels as $channel) {
            $eligible += $this->channelScopeQuery($channel)
                ->where('post_sell_kpi_eligible', true)
                ->count();
        }

        if ($onBeforeCount !== null) {
            $onBeforeCount('errors');
        }
        foreach ($channels as $channel) {
            $errorQuery = $this->channelScopeQuery($channel)
                ->where('post_sell_kpi_error', true);
            $this->sellPostOrderFilter->constrainExcludeManuallyFinished($errorQuery);
            $errors += $errorQuery->count();
        }

        return [
            'posted' => $posted,
            'eligible_to_post' => $eligible,
            'errors' => $errors,
        ];
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function constrainEligibleWithFlags(Builder $query): void
    {
        if ($this->useKpiFlagRecount()) {
            $query->where('post_sell_kpi_eligible', true);

            return;
        }

        $this->sellPostOrderFilter->constrainEligibleWithShippedInvoiceFlags($query);
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function constrainBlockedWithFlags(Builder $query): void
    {
        $this->sellPostOrderFilter->constrainExcludeManuallyFinished($query);

        if ($this->useKpiFlagRecount()) {
            $query->where('post_sell_kpi_error', true);

            return;
        }

        $this->sellPostOrderFilter->applyBlockedDenormalized($query);
    }
}