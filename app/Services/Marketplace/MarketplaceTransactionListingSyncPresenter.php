<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\Transaction;
use App\Models\TransactionMarketplaceListingSyncRun;
use App\Models\TransactionMarketplaceListingSyncRunLine;
use App\Models\User;
use App\Services\Jubelio\JubelioStockSync;
use Illuminate\Support\Facades\Schema;

/**
 * Transaction show — marketplace listing qty push (pilot; listing APIs only).
 */
class MarketplaceTransactionListingSyncPresenter
{
    public function __construct(
        private MarketplaceListingPushTargetResolver $targets,
        private MarketplaceListingPushAllowlist $allowlist,
        private MarketplaceListingPushAuditSummary $auditSummary,
        private TransactionMarketplaceListingItemChannels $itemChannels,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Transaction $transaction): array
    {
        $transaction->loadMissing(['sender', 'receiver', 'details.item']);

        $orderRef = filled($transaction->invoice)
            ? (string) $transaction->invoice
            : 'tx-'.$transaction->id;
        $itemIds = $transaction->details
            ->map(fn ($detail) => (int) ($detail->item_id ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        return array_merge($this->computeSyncState($transaction), [
            'allowlist_missing' => $this->allowlistMissingCount($transaction),
            'wh_a_name' => $transaction->sender->name ?? '',
            'wh_b_name' => $transaction->receiver->name ?? '',
            'target_count_a' => $this->targetCountForSide($transaction, JubelioStockSync::SIDE_SENDER),
            'target_count_b' => $this->targetCountForSide($transaction, JubelioStockSync::SIDE_RECEIVER),
            'order_ref' => $orderRef,
            'side_panels' => $this->sidePanels($transaction, $orderRef, $itemIds),
        ]);
    }

    /**
     * @param  array<string, mixed>  $presented
     */
    public function showSyncUi(array $presented, ?User $user = null): bool
    {
        $user ??= auth()->user();

        return ($presented['can_sync'] ?? false)
            && filled($presented['sync_cek'] ?? null)
            && Transaction::userCanMarketplaceListingSync($user);
    }

    /**
     * @return array<string, mixed>
     */
    private function computeSyncState(Transaction $transaction): array
    {
        $canSync = $transaction->isManual();
        $type = (int) $transaction->type;
        $senderId = (int) $transaction->sender_id;
        $receiverId = (int) $transaction->receiver_id;

        $syncRelevantA = in_array($type, JubelioStockSync::senderPushTypes(), true);
        $syncRelevantB = in_array($type, JubelioStockSync::receiverPushTypes(), true);

        $senderMapped = $syncRelevantA && $this->targets->targetsForWarehouse($senderId) !== [];
        $receiverMapped = $syncRelevantB && $this->targets->targetsForWarehouse($receiverId) !== [];

        $syncCek = $canSync ? $this->resolveSyncCek($type, $senderMapped, $receiverMapped) : null;

        return [
            'can_sync' => $canSync,
            'sync_cek' => $syncCek,
            'side_a_mapped' => $senderMapped,
            'side_b_mapped' => $receiverMapped,
        ];
    }

    private function resolveSyncCek(int $type, bool $senderMapped, bool $receiverMapped): ?string
    {
        if (in_array($type, [Transaction::TYPE_SELL, Transaction::TYPE_RETURN_SUPPLIER], true)) {
            return $senderMapped ? 'S' : null;
        }

        if (in_array($type, [Transaction::TYPE_BUY, Transaction::TYPE_RETURN], true)) {
            return $receiverMapped ? 'R' : null;
        }

        if ($type === Transaction::TYPE_MOVE) {
            return match (true) {
                $senderMapped && $receiverMapped => 'B',
                $senderMapped => 'S',
                $receiverMapped => 'R',
                default => null,
            };
        }

        return null;
    }

    private function allowlistMissingCount(Transaction $transaction): int
    {
        if (! $transaction->relationLoaded('details')) {
            return 0;
        }

        return $transaction->details->filter(function ($detail) {
            $item = $detail->item;

            return ! $item instanceof Item || ! $this->allowlist->allowsItem($item);
        })->count();
    }

    private function targetCountForSide(Transaction $transaction, int $side): int
    {
        $warehouseId = $side === JubelioStockSync::SIDE_SENDER
            ? (int) $transaction->sender_id
            : (int) $transaction->receiver_id;

        return count($this->targets->targetsForWarehouse($warehouseId));
    }

    public static function warehouseIdForSide(Transaction $transaction, int $side): int
    {
        return $side === JubelioStockSync::SIDE_SENDER
            ? (int) $transaction->sender_id
            : (int) $transaction->receiver_id;
    }

    /**
     * @param  list<int>  $itemIds
     * @return list<array{side: int, warehouse_name: string, channels: list<array<string, mixed>>}>
     */
    private function sidePanels(Transaction $transaction, string $orderRef, array $itemIds): array
    {
        $panels = [];
        $syncCek = $this->computeSyncState($transaction)['sync_cek'] ?? null;

        if (in_array($syncCek, ['S', 'B'], true)) {
            $warehouseId = (int) $transaction->sender_id;
            $panels[] = $this->buildSidePanel(
                $transaction,
                JubelioStockSync::SIDE_SENDER,
                $warehouseId,
                $transaction->sender->name ?? '',
                $orderRef,
                $itemIds,
            );
        }

        if (in_array($syncCek, ['R', 'B'], true)) {
            $warehouseId = (int) $transaction->receiver_id;
            $panels[] = $this->buildSidePanel(
                $transaction,
                JubelioStockSync::SIDE_RECEIVER,
                $warehouseId,
                $transaction->receiver->name ?? '',
                $orderRef,
                $itemIds,
            );
        }

        return $panels;
    }

    /**
     * @param  list<int>  $itemIds
     * @return array<string, mixed>
     */
    private function buildSidePanel(
        Transaction $transaction,
        int $side,
        int $warehouseId,
        string $warehouseName,
        string $orderRef,
        array $itemIds,
    ): array {
        $channels = $this->channelsWithStatus(
            $warehouseId,
            $orderRef,
            MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL,
            $itemIds,
        );

        $skippedUnlinked = $this->previewSkippedUnlinked($transaction, $warehouseId);
        $lastRun = $this->lastRunForSide((int) $transaction->id, $side);
        $runSkipped = $this->skippedUnlinkedFromRun($lastRun);

        $aggregateStatus = $this->aggregateChannelStatus($channels);
        if ($lastRun !== null && in_array($lastRun->outcome, [
            TransactionMarketplaceListingSyncRun::OUTCOME_PARTIAL,
            TransactionMarketplaceListingSyncRun::OUTCOME_FAILED,
        ], true)) {
            $aggregateStatus = $lastRun->outcome === TransactionMarketplaceListingSyncRun::OUTCOME_PARTIAL
                ? 'partial'
                : 'failed';
        } elseif ($lastRun !== null && $lastRun->outcome === TransactionMarketplaceListingSyncRun::OUTCOME_SUCCESS) {
            $aggregateStatus = 'success';
        }

        $hasFailedRetry = $lastRun !== null && $lastRun->lines()
            ->where('outcome', TransactionMarketplaceListingSyncRunLine::OUTCOME_FAILED)
            ->where('channel', '!=', '')
            ->exists();

        $linkableCount = $transaction->details
            ->map(fn ($detail) => $detail->item)
            ->filter(fn ($item) => $item instanceof Item)
            ->unique('id')
            ->filter(fn (Item $item) => $this->itemChannels->itemHasAnyPushableChannel($item, $warehouseId))
            ->count();

        return [
            'side' => $side,
            'warehouse_name' => $warehouseName,
            'channels' => $channels,
            'linkable_line_count' => $linkableCount,
            'skipped_unlinked' => $runSkipped !== [] ? $runSkipped : $skippedUnlinked,
            'status' => $aggregateStatus,
            'last_run_at' => $lastRun?->created_at?->format('Y-m-d H:i'),
            'last_run_summary' => $lastRun?->summary_message,
            'has_failed_retry' => $hasFailedRetry,
            'last_run_outcome' => $lastRun?->outcome,
        ];
    }

    /**
     * @return list<array{item_id: int, item_code: string, reason: string}>
     */
    private function previewSkippedUnlinked(Transaction $transaction, int $warehouseId): array
    {
        $rows = [];
        foreach ($transaction->details as $detail) {
            $item = $detail->item;
            if (! $item instanceof Item) {
                continue;
            }
            if ($this->itemChannels->itemHasAnyPushableChannel($item, $warehouseId)) {
                continue;
            }
            $rows[] = [
                'item_id' => (int) $item->id,
                'item_code' => (string) $item->code,
                'reason' => $this->itemChannels->notLinkedReason($item, $warehouseId),
            ];
        }

        return $rows;
    }

    private function lastRunForSide(int $transactionId, int $side): ?TransactionMarketplaceListingSyncRun
    {
        if (! Schema::hasTable('transaction_marketplace_listing_sync_runs')) {
            return null;
        }

        return TransactionMarketplaceListingSyncRun::query()
            ->where('transaction_id', $transactionId)
            ->where('side', $side)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return list<array{item_id: int, item_code: string, reason: string}>
     */
    private function skippedUnlinkedFromRun(?TransactionMarketplaceListingSyncRun $run): array
    {
        if ($run === null || ! Schema::hasTable('transaction_marketplace_listing_sync_run_lines')) {
            return [];
        }

        return $run->lines()
            ->where('outcome', TransactionMarketplaceListingSyncRunLine::OUTCOME_SKIPPED_NOT_LINKED)
            ->get()
            ->map(fn ($line) => [
                'item_id' => (int) $line->item_id,
                'item_code' => (string) $line->item_code,
                'reason' => (string) ($line->detail ?? 'Tidak terhubung ke marketplace.'),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $channels
     */
    private function aggregateChannelStatus(array $channels): ?string
    {
        if ($channels === []) {
            return null;
        }

        $statuses = collect($channels)->pluck('status')->filter()->values();
        if ($statuses->contains('failed')) {
            return 'failed';
        }
        if ($statuses->contains('warning')) {
            return 'warning';
        }
        if ($statuses->contains('success')) {
            return 'success';
        }

        return null;
    }

    /**
     * @param  list<int>  $itemIds
     * @return list<array<string, mixed>>
     */
    private function channelsWithStatus(
        int $warehouseId,
        string $orderRef,
        string $trigger,
        array $itemIds,
    ): array {
        $channels = [];

        foreach ($this->auditSummary->distinctChannelsForWarehouse($warehouseId, $this->targets) as $row) {
            $summary = $this->auditSummary->summarizeChannelBatch(
                $orderRef,
                $trigger,
                $row['channel'],
                $itemIds,
            );
            $channels[] = array_merge($row, $summary);
        }

        return $channels;
    }

    public function sideAllowedForTransaction(Transaction $transaction, int $side): bool
    {
        $presented = $this->computeSyncState($transaction);
        $syncCek = $presented['sync_cek'] ?? null;
        if (! $presented['can_sync'] || ! filled($syncCek)) {
            return false;
        }

        return match ($side) {
            JubelioStockSync::SIDE_SENDER => in_array($syncCek, ['S', 'B'], true)
                && ($presented['side_a_mapped'] ?? false),
            JubelioStockSync::SIDE_RECEIVER => in_array($syncCek, ['R', 'B'], true)
                && ($presented['side_b_mapped'] ?? false),
            default => false,
        };
    }
}