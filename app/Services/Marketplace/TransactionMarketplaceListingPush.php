<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\Transaction;
use App\Models\TransactionMarketplaceListingSyncRun;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Push current sellable listing qty for transaction line SKUs at one warehouse side.
 */
class TransactionMarketplaceListingPush
{
    public const MODE_ALL = TransactionMarketplaceListingSyncRun::MODE_ALL;

    public const MODE_FAILED_ONLY = TransactionMarketplaceListingSyncRun::MODE_FAILED_ONLY;

    public function __construct(
        private MarketplaceListingStockPusher $pusher,
        private MarketplaceTransactionListingSyncPresenter $presenter,
        private TransactionMarketplaceListingItemChannels $itemChannels,
        private TransactionMarketplaceListingSyncRunRecorder $runRecorder,
    ) {}

    /**
     * @return array{
     *     pushed: int,
     *     skipped: int,
     *     errors: list<string>,
     *     run_id?: int,
     *     no_linked?: bool,
     *     summary_message?: string,
     *     skipped_unlinked?: list<array{item_id: int, item_code: string, reason: string}>
     * }
     */
    public function pushSide(
        Transaction $transaction,
        int $side,
        string $mode = self::MODE_ALL,
        ?int $userId = null,
        ?string $channelOnly = null,
    ): array {
        $transaction->loadMissing(['details.item']);

        $stats = [
            'pushed' => 0,
            'skipped' => 0,
            'errors' => [],
            'skipped_unlinked' => [],
        ];

        if (! $transaction->isManual()) {
            $stats['errors'][] = 'Transaksi bukan input manual — push listing tidak tersedia.';

            return $stats;
        }

        if (! $this->presenter->sideAllowedForTransaction($transaction, $side)) {
            $stats['errors'][] = 'Sisi gudang tidak berlaku untuk tipe transaksi ini atau belum ada mapping marketplace.';

            return $stats;
        }

        $warehouseId = MarketplaceTransactionListingSyncPresenter::warehouseIdForSide($transaction, $side);
        $orderRef = filled($transaction->invoice) ? (string) $transaction->invoice : 'tx-'.$transaction->id;

        $items = $transaction->details
            ->map(fn ($detail) => $detail->item)
            ->filter(fn ($item) => $item instanceof Item)
            ->unique('id')
            ->values();

        $linkable = $items->filter(fn (Item $item) => $this->itemChannels->itemHasAnyPushableChannel($item, $warehouseId))->values();
        $unlinked = $items->filter(fn (Item $item) => ! $this->itemChannels->itemHasAnyPushableChannel($item, $warehouseId))->values();

        $failedOnlyPairs = [];
        if ($mode === self::MODE_FAILED_ONLY) {
            $failedOnlyPairs = $this->runRecorder->failedPairsForRetry((int) $transaction->id, $side);
        }

        $run = $this->runRecorder->start($transaction, $side, $warehouseId, $mode, $userId);
        $runStarted = ($run?->created_at ?? Carbon::now())->copy()->subSecond();

        foreach ($unlinked as $item) {
            $reason = $this->itemChannels->notLinkedReason($item, $warehouseId);
            $stats['skipped_unlinked'][] = [
                'item_id' => (int) $item->id,
                'item_code' => (string) $item->code,
                'reason' => $reason,
            ];
            $stats['skipped']++;
            if ($run !== null) {
                $this->runRecorder->recordSkippedNotLinked($run, (int) $item->id, (string) $item->code, $reason);
            }
        }

        if ($linkable->isEmpty()) {
            $stats['no_linked'] = true;
            $stats['summary_message'] = 'Tidak ada baris SKU yang terhubung ke marketplace — tidak ada API yang dipanggil.';
            if ($run !== null) {
                $this->runRecorder->finalizeRun($run, $stats);
                $stats['run_id'] = (int) $run->id;
            }

            return $stats;
        }

        if ($mode === self::MODE_FAILED_ONLY && $failedOnlyPairs === []) {
            $stats['errors'][] = 'Tidak ada baris gagal dari sync sebelumnya untuk di-retry.';
            if ($run !== null) {
                $this->runRecorder->finalizeRun($run, $stats);
                $stats['run_id'] = (int) $run->id;
            }

            return $stats;
        }

        foreach ($linkable as $item) {
            if ($mode === self::MODE_FAILED_ONLY) {
                foreach ($failedOnlyPairs as $pair) {
                    if ((int) $pair['item_id'] !== (int) $item->id) {
                        continue;
                    }
                    $channel = (string) $pair['channel'];
                    $beforeIds = $this->existingPushIds($orderRef, (int) $item->id, $runStarted);
                    $result = $this->pusher->pushAllChannelsForItemAtWarehouse(
                        $item,
                        $warehouseId,
                        MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL,
                        $orderRef,
                        $channel,
                        bypassIdempotency: true,
                    );
                    $this->mergePushResult($stats, $result, $run, $item, $orderRef, $runStarted, $beforeIds);
                }

                continue;
            }

            $channelsFilter = $channelOnly;
            $beforeIds = $this->existingPushIds($orderRef, (int) $item->id, $runStarted);
            $result = $this->pusher->pushAllChannelsForItemAtWarehouse(
                $item,
                $warehouseId,
                MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL,
                $orderRef,
                $channelsFilter,
            );
            $this->mergePushResult($stats, $result, $run, $item, $orderRef, $runStarted, $beforeIds);
        }

        if ($run !== null) {
            $this->runRecorder->finalizeRun($run, $stats);
            $stats['run_id'] = (int) $run->id;
        }

        return $stats;
    }

    /**
     * @param  array{pushed: int, skipped: int, errors: list<string>}  $result
     * @param  list<int>  $beforeIds
     * @param  array{pushed: int, skipped: int, errors: list<string>, skipped_unlinked: list<mixed>}  $stats
     */
    private function mergePushResult(
        array &$stats,
        array $result,
        ?TransactionMarketplaceListingSyncRun $run,
        Item $item,
        string $orderRef,
        CarbonInterface $runStarted,
        array $beforeIds,
    ): void {
        $stats['pushed'] += $result['pushed'];
        $stats['skipped'] += $result['skipped'];
        $stats['errors'] = array_merge($stats['errors'], $result['errors']);

        if ($run === null) {
            return;
        }

        $newRows = $this->runRecorder->fetchPushesSince($orderRef, (int) $item->id, $runStarted)
            ->reject(fn ($row) => in_array((int) $row->id, $beforeIds, true))
            ->unique('id');

        $this->runRecorder->recordListingPushRows($run, $newRows->all());

        foreach ($result['errors'] as $error) {
            if (! str_contains($error, 'idempoten')) {
                continue;
            }
            if (preg_match('/item=(\d+)/', $error, $matches)) {
                $itemId = (int) $matches[1];
                if ($itemId !== (int) $item->id) {
                    continue;
                }
            }
            $channel = 'shopee';
            if (stripos($error, 'TikTok') !== false) {
                $channel = 'tiktok';
            }
            $this->runRecorder->recordIdempotentSkip(
                $run,
                (int) $item->id,
                (string) $item->code,
                $channel,
                $error,
            );
        }
    }

    /**
     * @return list<int>
     */
    private function existingPushIds(string $orderRef, int $itemId, CarbonInterface $since): array
    {
        return $this->runRecorder->fetchPushesSince($orderRef, $itemId, $since)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}