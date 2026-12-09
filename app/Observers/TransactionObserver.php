<?php

namespace App\Observers;

use App\Jobs\UpdateTransactionSummaries;
use App\Models\Transaction;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use App\Services\Marketplace\ShopeeFlexiEscrowAutoPostBlock;
use App\Services\TransactionService;

class TransactionObserver
{
    public function created(Transaction $transaction): void
    {
        if ((int) $transaction->status === Transaction::STATUS_COMPLETED) {
            UpdateTransactionSummaries::dispatch($transaction->id);
        }

        $this->refreshPostSellInvoiceFlags($transaction);
    }

    public function updated(Transaction $transaction): void
    {
        if ($transaction->wasChanged('status') && (int) $transaction->status === Transaction::STATUS_COMPLETED) {
            UpdateTransactionSummaries::dispatch($transaction->id);
        }

        if ($transaction->wasChanged(['type', 'invoice'])) {
            $this->refreshPostSellInvoiceFlags($transaction);
            if ((int) $transaction->getOriginal('type') === Transaction::TYPE_SELL) {
                $this->refreshPostSellInvoiceFlagsForInvoice(trim((string) $transaction->getOriginal('invoice')));
            }
        }

        if (TransactionService::isPostingRunningBalances()) {
            return;
        }

        if (
            (int) $transaction->status !== Transaction::STATUS_COMPLETED
            && (int) $transaction->getOriginal('status') !== Transaction::STATUS_COMPLETED
        ) {
            return;
        }

        if (! $transaction->wasChanged([
            'date',
            'total',
            'type',
            'sender_id',
            'receiver_id',
            'sender_type',
            'receiver_type',
            'status',
        ])) {
            return;
        }

        app(TransactionService::class)->recalculateAffectedRunningBalances($transaction, includeOriginal: true);
    }

    public function deleted(Transaction $transaction): void
    {
        if (TransactionService::isPostingRunningBalances()) {
            return;
        }

        app(TransactionService::class)->recalculateAffectedRunningBalances(
            $transaction,
            includeOriginal: false,
            excludeId: (int) $transaction->id,
        );

        $this->refreshPostSellInvoiceFlags($transaction);
        app(ShopeeFlexiEscrowAutoPostBlock::class)->blockAfterDeletedSell($transaction);
    }

    private function refreshPostSellInvoiceFlags(Transaction $transaction): void
    {
        if ((int) $transaction->type !== Transaction::TYPE_SELL) {
            return;
        }

        $this->refreshPostSellInvoiceFlagsForInvoice(trim((string) $transaction->invoice));
    }

    private function refreshPostSellInvoiceFlagsForInvoice(string $invoice): void
    {
        if ($invoice === '') {
            return;
        }

        $changes = app(MarketplaceChannelOrderPostSellFlags::class)
            ->refreshHasSellInvoiceForExpectedInvoice($invoice);

        if ($changes !== []) {
            app(OmnichannelPostSellStatsStore::class)
                ->recordOrdersAfterBulkHasSellInvoiceRefresh($changes);
        }
    }
}
