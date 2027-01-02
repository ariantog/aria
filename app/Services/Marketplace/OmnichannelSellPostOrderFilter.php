<?php

namespace App\Services\Marketplace;

use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * List filter for native post-sell state on marketplace_channel_orders (Current orders).
 */
class OmnichannelSellPostOrderFilter
{
    public const FILTER_NATIVE_POSTED = 'native_posted';

    public const FILTER_ELIGIBLE = 'eligible';

    public const FILTER_BLOCKED = 'blocked';

    public const FILTER_LINKED = 'linked';

    /** @var list<string> */
    public const ALLOWED = [
        self::FILTER_NATIVE_POSTED,
        self::FILTER_ELIGIBLE,
        self::FILTER_BLOCKED,
        self::FILTER_LINKED,
    ];

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        private OmnichannelJubelioCutoverGate $jubelioCutoverGate,
    ) {}

    public static function normalize(?string $value): ?string
    {
        $filter = strtolower(trim((string) $value));
        if ($filter === '') {
            return null;
        }

        return in_array($filter, self::ALLOWED, true) ? $filter : null;
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function apply(Builder $query, ?string $sellPost, bool $expectedInvoiceOnly = false): void
    {
        $sellPost = self::normalize($sellPost);
        if ($sellPost === null) {
            return;
        }

        match ($sellPost) {
            self::FILTER_NATIVE_POSTED => $this->applyNativePosted($query),
            self::FILTER_LINKED => $this->applyLinked($query, $expectedInvoiceOnly),
            self::FILTER_ELIGIBLE => $this->applyEligible($query, $expectedInvoiceOnly),
            self::FILTER_BLOCKED => $this->applyBlocked($query, $expectedInvoiceOnly),
            default => null,
        };
    }

    /**
     * SQL mirror for native omnichannel posted KPI and `sell_post=native_posted` list filter.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function applyNativePosted(Builder $query): void
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
            $query->where('marketplace_channel_orders.native_marketplace_posted', true);

            return;
        }

        $query->where('marketplace_channel_orders.posted_transaction_id', '>', 0)
            ->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('transactions')
                    ->whereColumn('transactions.id', 'marketplace_channel_orders.posted_transaction_id')
                    ->where('transactions.type', Transaction::TYPE_SELL)
                    ->where('transactions.submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE);
            });
    }

    public function orderMatchesNativePosted(\App\Models\MarketplaceChannelOrder $order): bool
    {
        $transactionId = (int) ($order->posted_transaction_id ?? 0);
        if ($transactionId <= 0) {
            return false;
        }

        return Transaction::query()
            ->whereKey($transactionId)
            ->where('type', Transaction::TYPE_SELL)
            ->where('submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE)
            ->exists();
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyLinked(Builder $query, bool $expectedInvoiceOnly = false): void
    {
        $query->where(function (Builder $posted): void {
            $posted->whereNull('marketplace_channel_orders.posted_transaction_id')
                ->orWhere('marketplace_channel_orders.posted_transaction_id', '<=', 0);
        });
        $this->whereSellInvoiceInTransactionsExists($query, exists: true, expectedInvoiceOnly: $expectedInvoiceOnly);
    }

    /**
     * Native post-sell cron / batch candidate scope — same as Current orders `sell_post=eligible`.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainEligibleForPosting(Builder $query, bool $expectedInvoiceOnly = false): void
    {
        $this->applyEligible($query, $expectedInvoiceOnly);
    }

    /**
     * SQL mirror of pending Jubelio SELL queue blocking native post (status = 0).
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    /**
     * Stats recount: native posted via bounded transaction id list (per channel scope).
     *
     * @param  list<int>  $nativeMarketplaceTransactionIds
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainNativePostedForRecount(Builder $query, array $nativeMarketplaceTransactionIds): void
    {
        $query->where('marketplace_channel_orders.posted_transaction_id', '>', 0);

        if ($nativeMarketplaceTransactionIds === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->whereIn('marketplace_channel_orders.posted_transaction_id', $nativeMarketplaceTransactionIds);
    }

    /**
     * Stats recount: eligible bucket via expected_sell_invoice anti-join lists (no correlated exists).
     *
     * @param  list<string>  $takenSellInvoices
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainEligibleForPostingWithInvoiceLists(
        Builder $query,
        array $takenSellInvoices,
    ): void {
        $this->applyNotPosted($query);
        $this->constrainShippedGate($query);
        $query->whereNotNull('marketplace_channel_orders.expected_sell_invoice')
            ->where('marketplace_channel_orders.expected_sell_invoice', '!=', '');
        $this->constrainExpectedSellInvoiceNotIn($query, $takenSellInvoices);
        $this->constrainEligibleExcludesUnmappedWarehouse($query);
    }

    /**
     * Stats recount: blocked / post-errors bucket.
     *
     * @param  list<string>  $takenSellInvoices
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainBlockedForRecount(Builder $query, array $takenSellInvoices): void
    {
        $this->applyNotPosted($query);
        $this->constrainExpectedSellInvoiceNotIn($query, $takenSellInvoices);
        $query->where(function (Builder $outer): void {
            $outer->where(function (Builder $unmapped): void {
                $unmapped->whereNull('marketplace_channel_orders.aria_warehouse_id')
                    ->orWhere('marketplace_channel_orders.aria_warehouse_id', '<=', 0);
            })->orWhere(function (Builder $notShipped): void {
                $notShipped->whereNot(function (Builder $shipped): void {
                    $this->constrainShippedGate($shipped);
                });
            });
        });
    }

    /**
     * @param  list<string>  $takenSellInvoices
     * @param  list<string>  $pendingJubelioSellInvoices
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainExpectedSellInvoiceNotInLists(
        Builder $query,
        array $takenSellInvoices,
        array $pendingJubelioSellInvoices,
    ): void {
        $blocked = array_values(array_unique(array_merge($takenSellInvoices, $pendingJubelioSellInvoices)));
        if ($blocked === []) {
            return;
        }

        $query->where(function (Builder $outer) use ($blocked): void {
            $outer->whereNull('marketplace_channel_orders.expected_sell_invoice')
                ->orWhere('marketplace_channel_orders.expected_sell_invoice', '=', '')
                ->orWhereNotIn('marketplace_channel_orders.expected_sell_invoice', $blocked);
        });
    }

    /**
     * @param  list<string>  $takenSellInvoices
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainExpectedSellInvoiceNotIn(Builder $query, array $takenSellInvoices): void
    {
        if ($takenSellInvoices === []) {
            return;
        }

        $query->where(function (Builder $outer) use ($takenSellInvoices): void {
            $outer->whereNull('marketplace_channel_orders.expected_sell_invoice')
                ->orWhere('marketplace_channel_orders.expected_sell_invoice', '=', '')
                ->orWhereNotIn('marketplace_channel_orders.expected_sell_invoice', $takenSellInvoices);
        });
    }

    public function constrainNoPendingJubelioSellQueue(Builder $query, bool $expectedInvoiceOnly = false): void
    {
        if (! Schema::hasTable('jubelioorders')) {
            return;
        }

        $useFast = $expectedInvoiceOnly && $this->hasExpectedSellInvoiceColumn();

        $query->whereNotExists(function ($sub) use ($useFast): void {
            $this->appendPendingJubelioSellQueueExists($sub, $useFast, excludeNativeAfterCutover: true);
        });
    }

    /**
     * List filter mirror for SELL column {@see OmnichannelOrderSellPostListState::STATE_JUBELIO_QUEUE}.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function applyJubelioQueue(Builder $query, bool $expectedInvoiceOnly = false): void
    {
        if (! Schema::hasTable('jubelioorders')) {
            $query->whereRaw('1 = 0');

            return;
        }

        $this->applyNotPosted($query);
        $this->whereSellInvoiceInTransactionsExists($query, exists: false, expectedInvoiceOnly: $expectedInvoiceOnly);

        $useFast = $expectedInvoiceOnly && $this->hasExpectedSellInvoiceColumn();

        $query->whereExists(function ($sub) use ($useFast): void {
            $this->appendPendingJubelioSellQueueExists($sub, $useFast);
        });
    }

    /**
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder<\App\Models\Jubelioorder>  $sub
     */
    protected function appendPendingJubelioSellQueueExists(
        mixed $sub,
        bool $useFast,
        bool $excludeNativeAfterCutover = false,
    ): void {
        $sub->selectRaw('1')
            ->from('jubelioorders')
            ->where('jubelioorders.type', 'SELL')
            ->where('jubelioorders.status', 0)
            ->where(function ($inv) use ($useFast): void {
                if ($useFast) {
                    $inv->whereNotNull('marketplace_channel_orders.expected_sell_invoice')
                        ->where('marketplace_channel_orders.expected_sell_invoice', '!=', '')
                        ->whereColumn('jubelioorders.invoice', 'marketplace_channel_orders.expected_sell_invoice');
                } else {
                    $this->applySellInvoiceMatch($inv, 'jubelioorders.invoice');
                }
            });

        if ($excludeNativeAfterCutover && $this->jubelioCutoverGate->stopFeedingJubelioQueue()) {
            $sub->where(function ($blocker): void {
                $this->whereInvoiceIsNotNativeMarketplace($blocker, 'jubelioorders.invoice');
            });
        }
    }

    /**
     * Pending Jubelio rows for native marketplace invoices do not block native post after cutover.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function whereInvoiceIsNotNativeMarketplace(mixed $query, string $invoiceColumn): void
    {
        $query->where(function ($outer) use ($invoiceColumn): void {
            $upper = "UPPER({$invoiceColumn})";
            $outer->whereRaw("{$upper} NOT LIKE 'TT-%'")
                ->whereRaw("{$upper} NOT LIKE 'TP-%'");
            foreach ($this->shopeeInvoicePrefix->allKnownPrefixes() as $prefix) {
                $prefix = strtoupper((string) $prefix);
                if ($prefix === '') {
                    continue;
                }
                $outer->whereRaw("{$upper} NOT LIKE ?", [$prefix.'-%']);
            }
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyEligible(Builder $query, bool $expectedInvoiceOnly = false): void
    {
        if ($this->applyEligibleDenormalized($query, includeShippedScope: true)) {
            return;
        }

        $this->applyNotPosted($query);
        $this->constrainShippedGate($query);
        $this->whereSellInvoiceInTransactionsExists($query, exists: false, expectedInvoiceOnly: $expectedInvoiceOnly);
        $this->constrainEligibleExcludesUnmappedWarehouse($query);
    }

    /**
     * Indexed list / KPI mirror — matches {@see OmnichannelPostSellStatsChannelRecount::constrainEligibleWithFlags}.
     */
    public function applyEligibleDenormalized(Builder $query, bool $includeShippedScope = false): bool
    {
        if ($this->kpiFlagsAvailable()) {
            if ($includeShippedScope && Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
                $query->where('marketplace_channel_orders.post_sell_shipped', true);
            }
            $query->where('marketplace_channel_orders.post_sell_kpi_eligible', true)
                ->where('marketplace_channel_orders.post_sell_kpi_error', false);

            if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
                $query->where(function (Builder $reason): void {
                    $reason->whereNull('marketplace_channel_orders.post_sell_block_reason')
                        ->orWhere('marketplace_channel_orders.post_sell_block_reason', '=', '');
                });
            }

            return true;
        }

        if (! $this->shippedInvoiceFlagsAvailable()) {
            return false;
        }

        if ($includeShippedScope) {
            $query->where('marketplace_channel_orders.post_sell_shipped', true);
        }

        $this->constrainEligibleWithShippedInvoiceFlags($query);

        return true;
    }

    /**
     * Predicates shared with channel recount (caller may already scope post_sell_shipped).
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainEligibleWithShippedInvoiceFlags(Builder $query): void
    {
        $this->applyNotPosted($query);
        $query->where('marketplace_channel_orders.has_sell_invoice', false)
            ->whereNotNull('marketplace_channel_orders.expected_sell_invoice')
            ->where('marketplace_channel_orders.expected_sell_invoice', '!=', '');

        if (Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
            $query->where('marketplace_channel_orders.native_marketplace_posted', false);
        }

        $this->constrainEligibleExcludesUnmappedWarehouse($query);
    }

    public function canUseFastEligibleListFilter(): bool
    {
        return $this->kpiFlagsAvailable() || $this->shippedInvoiceFlagsAvailable();
    }

    /**
     * Unmapped rows are tracked under errors/blocked, not the eligible KPI or list.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainEligibleExcludesUnmappedWarehouse(Builder $query): void
    {
        $query->whereNot(function (Builder $unmapped): void {
            $unmapped->whereNull('marketplace_channel_orders.aria_warehouse_id')
                ->orWhere('marketplace_channel_orders.aria_warehouse_id', '<=', 0);
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyBlocked(Builder $query, bool $expectedInvoiceOnly = false): void
    {
        if ($this->applyBlockedDenormalized($query, includeShippedScope: true)) {
            return;
        }

        $this->constrainExcludeManuallyFinished($query);

        $this->applyNotPosted($query);
        $this->whereSellInvoiceInTransactionsExists($query, exists: false, expectedInvoiceOnly: $expectedInvoiceOnly);
        $query->where(function (Builder $outer): void {
            $outer->where(function (Builder $unmapped): void {
                $unmapped->whereNull('marketplace_channel_orders.aria_warehouse_id')
                    ->orWhere('marketplace_channel_orders.aria_warehouse_id', '<=', 0);
            })->orWhere(function (Builder $notShipped): void {
                $notShipped->whereNot(function (Builder $shipped): void {
                    $this->constrainShippedGate($shipped);
                });
            });
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyNotPosted(Builder $query): void
    {
        $query->where(function (Builder $posted): void {
            $posted->whereNull('marketplace_channel_orders.posted_transaction_id')
                ->orWhere('marketplace_channel_orders.posted_transaction_id', '<=', 0);
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function constrainShippedGate(Builder $query): void
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
            // Scanned / handed over (Siap Kirim), or shipped and completed at the marketplace: the order left.
            $query->whereIn('marketplace_channel_orders.workflow_status', [
                MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP,
                MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT,
                MarketplaceChannelOrderWorkflowStatus::COMPLETED,
            ]);

            return;
        }

        $query->where(function (Builder $outer): void {
            $first = true;
            foreach (
                [
                    MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
                    MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
                ] as $bucket
            ) {
                $method = $first ? 'where' : 'orWhere';
                $first = false;
                $outer->{$method}(function (Builder $scoped) use ($bucket): void {
                    $this->opsBucket->applyOpsBucketFilter(
                        $scoped,
                        $bucket,
                        MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
                    );
                });
            }
        });
    }

    /**
     * Exists / not-exists on transactions.type=SELL matched to the channel order invoice.
     *
     * When {@see $expectedInvoiceOnly} is true and `expected_sell_invoice` column exists, match only
     * `whereColumn(transactions.invoice, expected_sell_invoice)` — skips CONCAT prefix fallbacks.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function whereSellInvoiceInTransactionsExists(
        Builder $query,
        bool $exists = true,
        bool $expectedInvoiceOnly = false,
    ): void {
        $method = $exists ? 'whereExists' : 'whereNotExists';
        $useFast = $expectedInvoiceOnly && $this->hasExpectedSellInvoiceColumn();

        $query->{$method}(function ($sub) use ($useFast): void {
            $sub->selectRaw('1')
                ->from('transactions')
                ->where('transactions.type', Transaction::TYPE_SELL)
                ->where(function ($inv) use ($useFast): void {
                    if ($useFast) {
                        $inv->whereNotNull('marketplace_channel_orders.expected_sell_invoice')
                            ->where('marketplace_channel_orders.expected_sell_invoice', '!=', '')
                            ->whereColumn('transactions.invoice', 'marketplace_channel_orders.expected_sell_invoice');
                    } else {
                        $this->applySellInvoiceMatch($inv, 'transactions.invoice');
                    }
                });
        });
    }

    /**
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $inv
     */
    protected function applySellInvoiceMatch($inv, string $invoiceColumn): void
    {
        if ($this->hasExpectedSellInvoiceColumn()) {
            $inv->where(function ($match) use ($invoiceColumn): void {
                $match->where(function ($stored) use ($invoiceColumn): void {
                    $stored->whereNotNull('marketplace_channel_orders.expected_sell_invoice')
                        ->where('marketplace_channel_orders.expected_sell_invoice', '!=', '')
                        ->whereColumn($invoiceColumn, 'marketplace_channel_orders.expected_sell_invoice');
                })->orWhere(function ($fallback) use ($invoiceColumn): void {
                    $fallback->where(function ($empty): void {
                        $empty->whereNull('marketplace_channel_orders.expected_sell_invoice')
                            ->orWhere('marketplace_channel_orders.expected_sell_invoice', '=', '');
                    });
                    $this->applyOrderRefInvoiceMatch($fallback, $invoiceColumn);
                });
            });

            return;
        }

        $this->applyOrderRefInvoiceMatch($inv, $invoiceColumn);
    }

    protected function hasExpectedSellInvoiceColumn(): bool
    {
        return Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice');
    }

    protected function kpiFlagsAvailable(): bool
    {
        return Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_error');
    }

    protected function shippedInvoiceFlagsAvailable(): bool
    {
        return Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')
            && Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice')
            && Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice');
    }

    /**
     * Indexed blocked / post-errors list filter.
     */
    public function applyBlockedDenormalized(Builder $query, bool $includeShippedScope = false): bool
    {
        $this->constrainExcludeManuallyFinished($query);

        if ($this->kpiFlagsAvailable()) {
            if ($includeShippedScope && Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')) {
                $query->where('marketplace_channel_orders.post_sell_shipped', true);
            }
            $query->where('marketplace_channel_orders.post_sell_kpi_error', true);

            return true;
        }

        if (! $this->shippedInvoiceFlagsAvailable()) {
            return false;
        }

        if ($includeShippedScope) {
            $query->where('marketplace_channel_orders.post_sell_shipped', true);
        }

        $this->applyNotPosted($query);
        $query->where('marketplace_channel_orders.has_sell_invoice', false)
            ->where(function (Builder $outer): void {
                $outer->whereNull('marketplace_channel_orders.aria_warehouse_id')
                    ->orWhere('marketplace_channel_orders.aria_warehouse_id', '<=', 0);
            });

        return true;
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainExcludeManuallyFinished(Builder $query): void
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_at')) {
            $query->whereNull('marketplace_channel_orders.ops_manually_finished_at');
        }
    }

    public function usesExpectedSellInvoiceFastPath(): bool
    {
        return $this->hasExpectedSellInvoiceColumn();
    }

    /**
     * Match Shopee known invoice prefixes and TikTok TT- prefix for the row's order_ref.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $inv
     */
    protected function applyOrderRefInvoiceMatch($inv, string $invoiceColumn): void
    {
        $driver = $inv->getConnection()->getDriverName();

        $inv->where(function ($channelScoped) use ($driver, $invoiceColumn): void {
            $channelScoped->where(function ($shopee) use ($driver, $invoiceColumn): void {
                $shopee->where('marketplace_channel_orders.channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                    ->where(function ($prefixes) use ($driver, $invoiceColumn): void {
                        $first = true;
                        foreach ($this->shopeeInvoicePrefix->allKnownPrefixes() as $prefix) {
                            $prefix = strtoupper((string) $prefix);
                            if ($prefix === '') {
                                continue;
                            }
                            $literal = $prefix.'-';
                            if ($driver === 'sqlite') {
                                $prefixes->{ $first ? 'whereRaw' : 'orWhereRaw' }(
                                    "{$invoiceColumn} = (? || marketplace_channel_orders.order_ref)",
                                    [$literal]
                                );
                            } else {
                                $prefixes->{ $first ? 'whereRaw' : 'orWhereRaw' }(
                                    "{$invoiceColumn} = CONCAT(?, marketplace_channel_orders.order_ref)",
                                    [$literal]
                                );
                            }
                            $first = false;
                        }
                        if ($first) {
                            $prefixes->whereRaw('0 = 1');
                        }
                    });
            })->orWhere(function ($tiktok) use ($driver, $invoiceColumn): void {
                $tiktok->where('marketplace_channel_orders.channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                    ->where(function ($tt) use ($driver, $invoiceColumn): void {
                        if ($driver === 'sqlite') {
                            $tt->whereRaw("{$invoiceColumn} = ('TT-' || marketplace_channel_orders.order_ref)")
                                ->orWhereRaw("{$invoiceColumn} LIKE ('TT-' || marketplace_channel_orders.order_ref || '-%')")
                                ->orWhereRaw("{$invoiceColumn} = marketplace_channel_orders.order_ref")
                                ->orWhere(function ($tp) use ($invoiceColumn): void {
                                    $tp->whereRaw("UPPER(COALESCE(marketplace_channel_orders.commerce_platform, '')) = 'TOKOPEDIA'")
                                        ->where(function ($tpInv) use ($invoiceColumn): void {
                                            $tpInv->whereRaw("{$invoiceColumn} = ('TP-' || marketplace_channel_orders.order_ref)")
                                                ->orWhereRaw("{$invoiceColumn} LIKE ('TP-' || marketplace_channel_orders.order_ref || '-%')");
                                        });
                                });
                        } else {
                            $tt->whereRaw("{$invoiceColumn} = CONCAT('TT-', marketplace_channel_orders.order_ref)")
                                ->orWhereRaw("{$invoiceColumn} LIKE CONCAT('TT-', marketplace_channel_orders.order_ref, '-%')")
                                ->orWhereColumn($invoiceColumn, 'marketplace_channel_orders.order_ref')
                                ->orWhere(function ($tp) use ($invoiceColumn): void {
                                    $tp->whereRaw("UPPER(COALESCE(marketplace_channel_orders.commerce_platform, '')) = 'TOKOPEDIA'")
                                        ->where(function ($tpInv) use ($invoiceColumn): void {
                                            $tpInv->whereRaw("{$invoiceColumn} = CONCAT('TP-', marketplace_channel_orders.order_ref)")
                                                ->orWhereRaw("{$invoiceColumn} LIKE CONCAT('TP-', marketplace_channel_orders.order_ref, '-%')");
                                        });
                                });
                        }
                    });
            });
        });
    }
}
