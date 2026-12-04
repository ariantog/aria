<?php

namespace App\Services\Marketplace;

use App\Models\Jubelioorder;
use App\Models\Transaction;
use Illuminate\Support\Facades\Schema;

/**
 * Bounded lookups of sell invoices / native posted transaction ids for post-sell stats recount.
 */
class OmnichannelPostSellStatsInvoiceIndex
{
    public function __construct(
        private OmnichannelPostSellStatsPartyPairs $partyPairs,
    ) {}

    /**
     * @param  list<string>  $expectedInvoices
     * @return list<string>
     */
    public function anySellInvoicesTaken(array $expectedInvoices): array
    {
        if ($expectedInvoices === []) {
            return [];
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->whereIn('invoice', $expectedInvoices)
            ->distinct()
            ->pluck('invoice')
            ->map(static fn ($v) => (string) $v)
            ->all();
    }

    /**
     * Native omnichannel SELL invoices constrained to mapped warehouse+customer party pairs.
     *
     * @param  list<string>  $expectedInvoices
     * @param  list<int>|null  $scopedWarehouseIds
     * @return list<string>
     */
    public function marketplaceSellInvoicesForPartyPairs(array $expectedInvoices, ?array $scopedWarehouseIds = null): array
    {
        if ($expectedInvoices === []) {
            return [];
        }

        $pairs = $this->partyPairs->pairsForStatsRecount($scopedWarehouseIds);
        if ($pairs === []) {
            return [];
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE)
            ->whereIn('invoice', $expectedInvoices)
            ->where(function ($outer) use ($pairs): void {
                $first = true;
                foreach ($pairs as $pair) {
                    $method = $first ? 'where' : 'orWhere';
                    $first = false;
                    $outer->{$method}(function ($q) use ($pair): void {
                        $q->where('sender_id', $pair['warehouse_id'])
                            ->where('receiver_id', $pair['customer_id']);
                    });
                }
            })
            ->distinct()
            ->pluck('invoice')
            ->map(static fn ($v) => (string) $v)
            ->all();
    }

    /**
     * @param  list<int>|null  $scopedWarehouseIds
     * @return list<int>
     */
    public function nativeMarketplacePostedTransactionIds(?array $scopedWarehouseIds = null): array
    {
        $pairs = $this->partyPairs->pairsForStatsRecount($scopedWarehouseIds);
        if ($pairs === []) {
            return [];
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE)
            ->where(function ($outer) use ($pairs): void {
                $first = true;
                foreach ($pairs as $pair) {
                    $method = $first ? 'where' : 'orWhere';
                    $first = false;
                    $outer->{$method}(function ($q) use ($pair): void {
                        $q->where('sender_id', $pair['warehouse_id'])
                            ->where('receiver_id', $pair['customer_id']);
                    });
                }
            })
            ->pluck('id')
            ->map(static fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Pending Jubelio SELL queue rows matched by invoice list (status = 0).
     *
     * @param  list<string>  $expectedInvoices
     * @return list<string>
     */
    public function pendingJubelioSellInvoices(
        array $expectedInvoices,
        ?OmnichannelJubelioCutoverGate $cutoverGate = null,
    ): array {
        if ($expectedInvoices === [] || ! Schema::hasTable('jubelioorders')) {
            return [];
        }

        $cutoverGate ??= app(OmnichannelJubelioCutoverGate::class);

        $pending = Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('status', 0)
            ->whereIn('invoice', $expectedInvoices)
            ->distinct()
            ->pluck('invoice')
            ->map(static fn ($v) => (string) $v)
            ->all();

        if (! $cutoverGate->stopFeedingJubelioQueue()) {
            return $pending;
        }

        return array_values(array_filter(
            $pending,
            static fn (string $invoice): bool => ! $cutoverGate->isNativeMarketplaceInvoice($invoice),
        ));
    }
}