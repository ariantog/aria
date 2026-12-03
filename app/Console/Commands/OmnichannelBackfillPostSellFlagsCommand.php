<?php

namespace App\Console\Commands;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellStatsInvoiceIndex;
use App\Services\Marketplace\OmnichannelPostSellStatsScope;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
class OmnichannelBackfillPostSellFlagsCommand extends Command
{
    protected $signature = 'omnichannel:backfill-post-sell-flags
                            {--chunk=500 : Rows per batch}
                            {--window : Recompute all orders in the post-sell rolling window (heavy)}
                            {--all : Scan entire marketplace_channel_orders (maintainer; implies --window scope without window filter)}
                            {--dry-run : Count rows that would be updated without writing}';

    protected $description = 'Recompute post-sell KPI flags; default scans only post_sell_kpi_eligible rows';

    public function handle(
        MarketplaceChannelOrderPostSellFlags $flags,
        OmnichannelPostSellStatsScope $scope,
        OmnichannelPostSellEligibility $eligibility,
        OmnichannelPostSellStatsInvoiceIndex $invoiceIndex,
        MarketplaceSellPostGuard $sellPostGuard,
        OmnichannelPostSellStatsStore $postSellStats,
    ): int {
        if (! $flags->columnsReady()) {
            $this->warn('Kolom post_sell_shipped / has_sell_invoice belum ada — jalankan migrasi terlebih dahulu.');

            return self::FAILURE;
        }

        $chunk = max(1, (int) $this->option('chunk'));
        $dryRun = (bool) $this->option('dry-run');
        $scanAll = (bool) $this->option('all');
        $scanWindow = $scanAll || (bool) $this->option('window');

        $query = MarketplaceChannelOrder::query()->orderBy('id');
        if ($scanAll) {
            // entire table
        } elseif ($scanWindow) {
            $query->whereIn('channel', $eligibility->allowedChannels());
            $scope->constrainRollingWindow($query);
        } else {
            if (! $flags->kpiColumnsReady()) {
                $this->warn('Kolom post_sell_kpi_eligible belum ada — gunakan --window atau jalankan migrasi.');

                return self::FAILURE;
            }
            $query->whereIn('channel', $eligibility->allowedChannels())
                ->where('post_sell_kpi_eligible', true);
        }

        $startedAt = microtime(true);
        $rowsScanned = 0;
        $rowsUpdated = 0;
        $lastId = 0;

        if ($dryRun) {
            $this->info('Dry-run — tidak ada baris yang ditulis.');
        }

        $scopeLabel = $scanAll
            ? 'seluruh marketplace_channel_orders'
            : ($scanWindow
                ? 'post-sell rolling window ('.implode(', ', $eligibility->allowedChannels()).')'
                : 'post_sell_kpi_eligible=true ('.implode(', ', $eligibility->allowedChannels()).')');
        $this->line("Memindai: {$scopeLabel}, chunk={$chunk}.");

        $query->chunkById($chunk, function (Collection $orders) use (
            $flags,
            $invoiceIndex,
            $sellPostGuard,
            $dryRun,
            &$rowsScanned,
            &$rowsUpdated,
            &$lastId,
            $startedAt,
        ): void {
            /** @var Collection<int, MarketplaceChannelOrder> $orders */
            $rowsScanned += $orders->count();
            $lastId = (int) $orders->last()->id;

            $sellTaken = $this->sellInvoicesTakenForChunk($orders, $invoiceIndex);
            $nativePostedTxnIds = $this->nativeMarketplacePostedTxnIdsForChunk($orders);
            $jubelioBlocked = $this->jubelioBlockedInvoicesForChunk($orders, $sellPostGuard);

            foreach ($orders as $order) {
                $hasSell = $this->orderHasSellFromBatch($order, $sellTaken);
                $nativePosted = isset($nativePostedTxnIds[(int) ($order->posted_transaction_id ?? 0)]);
                $invoice = trim((string) ($order->expected_sell_invoice ?? ''));
                $jubelioBlocks = $invoice !== '' && ($jubelioBlocked[$invoice] ?? false);

                $next = $flags->computeForOrderBackfill($order, $hasSell, $nativePosted, $jubelioBlocks);
                $patch = [
                    'post_sell_shipped' => $next['post_sell_shipped'],
                    'has_sell_invoice' => $next['has_sell_invoice'],
                ];
                if ($flags->opsBucketColumnReady()) {
                    $patch['ops_bucket_code'] = $next['ops_bucket_code'] ?? null;
                }
                if ($flags->kpiColumnsReady()) {
                    $patch['native_marketplace_posted'] = $next['native_marketplace_posted'] ?? false;
                    $patch['post_sell_kpi_eligible'] = $next['post_sell_kpi_eligible'] ?? false;
                    $patch['post_sell_kpi_error'] = $next['post_sell_kpi_error'] ?? false;
                }
                if ($flags->blockReasonColumnReady()) {
                    $patch['post_sell_block_reason'] = $next['post_sell_block_reason'] ?? null;
                }

                if (! $this->patchDiffersFromModel($order, $patch)) {
                    continue;
                }

                $rowsUpdated++;
                if ($dryRun) {
                    continue;
                }

                MarketplaceChannelOrder::query()->whereKey($order->id)->update($patch);
            }

            $elapsed = round(microtime(true) - $startedAt, 1);
            $this->line(sprintf(
                '… chunk id≤%d | scanned=%d updated=%d elapsed=%ss',
                $lastId,
                $rowsScanned,
                $rowsUpdated,
                $elapsed,
            ));
        });

        $elapsed = round(microtime(true) - $startedAt, 1);
        $verb = $dryRun ? 'akan diperbarui (dry-run)' : 'diperbarui';
        $this->info("Backfill selesai — {$rowsUpdated} baris {$verb}, {$rowsScanned} dipindai, {$elapsed}s.");

        if (! $dryRun && $rowsUpdated > 0) {
            $postSellStats->rebuildFull();
            $this->info('KPI snapshot di-refresh (omnichannel_post_sell_stats).');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, true>
     */
    private function sellInvoicesTakenForChunk(Collection $orders, OmnichannelPostSellStatsInvoiceIndex $invoiceIndex): array
    {
        $invoices = $orders
            ->pluck('expected_sell_invoice')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();

        if ($invoices === []) {
            return [];
        }

        $taken = $invoiceIndex->anySellInvoicesTaken($invoices);

        return array_fill_keys($taken, true);
    }

    /**
     * @return array<int, true>
     */
    private function nativeMarketplacePostedTxnIdsForChunk(Collection $orders): array
    {
        $candidateIds = $orders
            ->pluck('posted_transaction_id')
            ->map(static fn ($v) => (int) $v)
            ->filter(static fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($candidateIds === []) {
            return [];
        }

        $nativeIds = Transaction::query()
            ->whereIn('id', $candidateIds)
            ->where('type', Transaction::TYPE_SELL)
            ->where('submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE)
            ->pluck('id')
            ->map(static fn ($v) => (int) $v)
            ->all();

        return array_fill_keys($nativeIds, true);
    }

    /**
     * @return array<string, bool>
     */
    private function jubelioBlockedInvoicesForChunk(Collection $orders, MarketplaceSellPostGuard $sellPostGuard): array
    {
        $invoices = $orders
            ->pluck('expected_sell_invoice')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();

        if ($invoices === []) {
            return [];
        }

        return $sellPostGuard->jubelioQueueBlocksNativeMap($invoices);
    }

    /**
     * @param  array<string, true>  $sellTaken
     */
    private function orderHasSellFromBatch(MarketplaceChannelOrder $order, array $sellTaken): bool
    {
        $invoice = trim((string) ($order->expected_sell_invoice ?? ''));

        return $invoice !== '' && isset($sellTaken[$invoice]);
    }

    /**
     * @param  array<string, mixed>  $patch
     */
    private function patchDiffersFromModel(MarketplaceChannelOrder $order, array $patch): bool
    {
        foreach ($patch as $column => $value) {
            $current = $order->getAttribute($column);
            if ((string) $current !== (string) $value) {
                return true;
            }
        }

        return false;
    }
}