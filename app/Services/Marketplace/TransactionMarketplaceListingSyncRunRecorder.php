<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceListingStockPush;
use App\Models\Transaction;
use App\Models\TransactionMarketplaceListingSyncRun;
use App\Models\TransactionMarketplaceListingSyncRunLine;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;

class TransactionMarketplaceListingSyncRunRecorder
{
    public function start(
        Transaction $transaction,
        int $side,
        int $warehouseId,
        string $mode,
        ?int $userId,
    ): ?TransactionMarketplaceListingSyncRun {
        if (! Schema::hasTable('transaction_marketplace_listing_sync_runs')) {
            return null;
        }

        return TransactionMarketplaceListingSyncRun::query()->create([
            'transaction_id' => (int) $transaction->id,
            'side' => $side,
            'warehouse_id' => $warehouseId,
            'user_id' => $userId,
            'mode' => $mode,
            'outcome' => 'pending',
        ]);
    }

    public function recordSkippedNotLinked(
        TransactionMarketplaceListingSyncRun $run,
        int $itemId,
        string $itemCode,
        string $reason,
    ): void {
        if (! Schema::hasTable('transaction_marketplace_listing_sync_run_lines')) {
            return;
        }

        TransactionMarketplaceListingSyncRunLine::query()->create([
            'sync_run_id' => $run->id,
            'item_id' => $itemId,
            'item_code' => $itemCode,
            'channel' => '',
            'outcome' => TransactionMarketplaceListingSyncRunLine::OUTCOME_SKIPPED_NOT_LINKED,
            'detail' => $reason,
        ]);
    }

    /**
     * @param  list<MarketplaceListingStockPush>  $rows
     */
    public function recordListingPushRows(TransactionMarketplaceListingSyncRun $run, array $rows): void
    {
        if (! Schema::hasTable('transaction_marketplace_listing_sync_run_lines')) {
            return;
        }

        foreach ($rows as $row) {
            $outcome = match ((string) $row->outcome) {
                'success' => TransactionMarketplaceListingSyncRunLine::OUTCOME_SUCCESS,
                'failed' => TransactionMarketplaceListingSyncRunLine::OUTCOME_FAILED,
                default => TransactionMarketplaceListingSyncRunLine::OUTCOME_SKIPPED_IDEMPOTENT,
            };

            TransactionMarketplaceListingSyncRunLine::query()->create([
                'sync_run_id' => $run->id,
                'item_id' => (int) $row->item_id,
                'item_code' => (string) ($row->item?->code ?? ''),
                'channel' => (string) $row->channel,
                'outcome' => $outcome,
                'detail' => filled($row->error_message) ? (string) $row->error_message : $row->response_snippet,
                'listing_push_id' => (int) $row->id,
            ]);
        }
    }

    public function recordIdempotentSkip(
        TransactionMarketplaceListingSyncRun $run,
        int $itemId,
        string $itemCode,
        string $channel,
        string $detail,
    ): void {
        if (! Schema::hasTable('transaction_marketplace_listing_sync_run_lines')) {
            return;
        }

        TransactionMarketplaceListingSyncRunLine::query()->create([
            'sync_run_id' => $run->id,
            'item_id' => $itemId,
            'item_code' => $itemCode,
            'channel' => $channel,
            'outcome' => TransactionMarketplaceListingSyncRunLine::OUTCOME_SKIPPED_IDEMPOTENT,
            'detail' => $detail,
        ]);
    }

    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>, run_id?: int}  $stats
     */
    public function finalizeRun(TransactionMarketplaceListingSyncRun $run, array $stats): void
    {
        $pushed = (int) ($stats['pushed'] ?? 0);
        $skipped = (int) ($stats['skipped'] ?? 0);
        $errors = $stats['errors'] ?? [];

        $failedLineCount = $run->lines()
            ->where('outcome', TransactionMarketplaceListingSyncRunLine::OUTCOME_FAILED)
            ->count();

        $outcome = match (true) {
            ($stats['no_linked'] ?? false) => TransactionMarketplaceListingSyncRun::OUTCOME_NO_LINKED,
            $pushed > 0 && $failedLineCount === 0 => TransactionMarketplaceListingSyncRun::OUTCOME_SUCCESS,
            $pushed > 0 && $failedLineCount > 0 => TransactionMarketplaceListingSyncRun::OUTCOME_PARTIAL,
            $failedLineCount > 0 => TransactionMarketplaceListingSyncRun::OUTCOME_FAILED,
            default => TransactionMarketplaceListingSyncRun::OUTCOME_FAILED,
        };

        $summary = $stats['summary_message'] ?? null;
        if ($summary === null && $errors !== []) {
            $summary = implode(' ', array_slice($errors, 0, 3));
        }

        $run->update([
            'outcome' => $outcome,
            'summary_message' => $summary,
            'pushed_count' => $pushed,
            'skipped_count' => $skipped,
            'failed_count' => $failedLineCount,
        ]);
    }

    /**
     * @return list<array{item_id: int, channel: string}>
     */
    public function failedPairsForRetry(int $transactionId, int $side): array
    {
        if (! Schema::hasTable('transaction_marketplace_listing_sync_runs')) {
            return [];
        }

        $run = TransactionMarketplaceListingSyncRun::query()
            ->where('transaction_id', $transactionId)
            ->where('side', $side)
            ->whereHas('lines', function ($query) {
                $query->where('outcome', TransactionMarketplaceListingSyncRunLine::OUTCOME_FAILED)
                    ->where('channel', '!=', '');
            })
            ->orderByDesc('id')
            ->first();

        if ($run === null) {
            return [];
        }

        return $run->lines()
            ->where('outcome', TransactionMarketplaceListingSyncRunLine::OUTCOME_FAILED)
            ->where('channel', '!=', '')
            ->get(['item_id', 'channel'])
            ->map(fn ($line) => [
                'item_id' => (int) $line->item_id,
                'channel' => strtolower((string) $line->channel),
            ])
            ->unique(fn (array $row) => $row['item_id'].'|'.$row['channel'])
            ->values()
            ->all();
    }

    public function fetchPushesSince(
        string $orderRef,
        int $itemId,
        CarbonInterface $since,
    ): \Illuminate\Support\Collection {
        if (! Schema::hasTable('marketplace_listing_stock_pushes')) {
            return collect();
        }

        return MarketplaceListingStockPush::query()
            ->with('item:id,code')
            ->where('order_ref', $orderRef)
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->where('item_id', $itemId)
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->get();
    }
}