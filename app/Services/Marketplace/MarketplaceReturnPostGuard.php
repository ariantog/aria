<?php

namespace App\Services\Marketplace;

use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\Jubelio\JubelioSellReturnGuard;
use App\Support\PageLookupMemo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Mutual exclusion between omnichannel native RETURN post and Jubelio inbound RETURN cron.
 */
class MarketplaceReturnPostGuard
{
    /** {@see PageLookupMemo} group: sell invoice => newest RETURN id for that sale. */
    private const MEMO_RETURN_FOR_SELL = 'return_txn_for_sell';

    /** {@see PageLookupMemo} group: RETURN invoice => newest RETURN id with that invoice. */
    private const MEMO_RETURN_BY_INVOICE = 'return_txn_by_invoice';

    private const MEMO_JUBELIO_RETURN_DONE = 'jubelio_return_done';

    public function __construct(
        private JubelioSellInvoiceGuard $sellInvoiceGuard,
        private JubelioSellReturnGuard $sellReturnGuard,
        private MarketplaceSellPostGuard $sellPostGuard,
    ) {}

    public function resolveReturnInvoice(string $sellInvoice): string
    {
        $sellInvoice = trim($sellInvoice);
        if ($sellInvoice === '') {
            return '';
        }

        if (str_starts_with(strtoupper($sellInvoice), 'RT-')) {
            return $sellInvoice;
        }

        return 'RT-'.$sellInvoice;
    }

    public function returnInvoiceTaken(string $returnInvoice, ?int $exceptJubelioOrderId = null): bool
    {
        if ($returnInvoice === '') {
            return false;
        }

        if ($this->existingReturnTransactionId($returnInvoice) !== null) {
            return true;
        }

        return PageLookupMemo::remember(
            self::MEMO_JUBELIO_RETURN_DONE.':'.$returnInvoice.':'.($exceptJubelioOrderId ?? ''),
            static fn (): bool => Jubelioorder::query()
                ->where('type', 'RETURN')
                ->where('invoice', $returnInvoice)
                ->when($exceptJubelioOrderId !== null, fn ($q) => $q->where('id', '!=', $exceptJubelioOrderId))
                ->where('status', 2)
                ->where('error_type', JubelioOrderSyncStatus::SUCCESS)
                ->exists(),
        );
    }

    public function sellReturnAlreadyPosted(string $sellInvoice, ?int $exceptJubelioOrderId = null): bool
    {
        return $this->sellReturnGuard->sellAlreadyReturned($sellInvoice, $exceptJubelioOrderId);
    }

    public function nativeReturnAlreadyPosted(MarketplaceChannelOrder $order): bool
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')
            && (int) ($order->posted_return_transaction_id ?? 0) > 0) {
            return true;
        }

        $sellInvoice = $this->sellPostGuard->resolveNativeInvoice($order);
        if ($sellInvoice === '') {
            return false;
        }

        return $this->sellReturnGuard->returnPostedForSell($sellInvoice);
    }

    public function jubelioReturnQueueBlocksNative(string $sellInvoice): bool
    {
        if ($sellInvoice === '') {
            return false;
        }

        return $this->sellReturnGuard->pendingJubelioReturnQueue($sellInvoice);
    }

    public function shouldSkipNativeReturnPost(MarketplaceChannelOrder $order, string $sellInvoice, string $returnInvoice): bool
    {
        return $this->nativeReturnAlreadyPosted($order)
            || $this->jubelioReturnQueueBlocksNative($sellInvoice)
            || $this->sellReturnAlreadyPosted($sellInvoice)
            || $this->returnInvoiceTaken($returnInvoice);
    }

    public function existingReturnTransactionId(string $returnInvoice): ?int
    {
        if ($returnInvoice === '') {
            return null;
        }

        $id = PageLookupMemo::remember(self::MEMO_RETURN_BY_INVOICE.':'.$returnInvoice, static fn () => Transaction::query()
            ->where('type', Transaction::TYPE_RETURN)
            ->where('invoice', $returnInvoice)
            ->orderByDesc('id')
            ->value('id'));

        return $id !== null ? (int) $id : null;
    }

    public function existingReturnForSellTransactionId(string $sellInvoice): ?int
    {
        if ($sellInvoice === '') {
            return null;
        }

        $returnInvoice = $this->resolveReturnInvoice($sellInvoice);
        $srInvoice = $this->srInvoiceFor($sellInvoice);

        $id = PageLookupMemo::remember(self::MEMO_RETURN_FOR_SELL.':'.$sellInvoice, static fn () => Transaction::query()
            ->where('type', Transaction::TYPE_RETURN)
            ->where(function ($query) use ($sellInvoice, $returnInvoice, $srInvoice) {
                $query->where('description', $sellInvoice)
                    ->orWhere('invoice', $sellInvoice)
                    ->orWhere('invoice', $returnInvoice)
                    ->orWhere('invoice', $srInvoice);
            })
            ->orderByDesc('id')
            ->value('id'));

        return $id !== null ? (int) $id : null;
    }

    /**
     * For a list page: the RETURN transactions of many sell invoices in ONE read of transactions, newest
     * first. No index covers `description`, so each single lookup ({@see existingReturnForSellTransactionId()},
     * {@see existingReturnTransactionId()}, {@see JubelioSellReturnGuard::returnPostedForSell()}) reads the
     * whole table; this also leaves their answers for these invoices in {@see PageLookupMemo}, so the per-row
     * checks of the page ask nothing more.
     *
     * $notBefore skips the yearly partitions before it. A page passes the day its oldest order was placed: a
     * RETURN is never dated before its order. Posting and Verify never pass it and never read these answers.
     *
     * @param  list<string>  $sellInvoices
     * @return Collection<int, object{id: int, invoice: ?string, description: ?string}>
     */
    public function returnRowsForSellInvoices(array $sellInvoices, ?\DateTimeInterface $notBefore = null): Collection
    {
        $sellInvoices = array_values(array_unique(array_filter(
            array_map(static fn ($invoice): string => trim((string) $invoice), $sellInvoices),
            static fn (string $invoice): bool => $invoice !== '',
        )));
        if ($sellInvoices === []) {
            return collect();
        }

        $invoiceForms = [];
        foreach ($sellInvoices as $sellInvoice) {
            $invoiceForms[$sellInvoice] = [$sellInvoice, $this->resolveReturnInvoice($sellInvoice), $this->srInvoiceFor($sellInvoice)];
        }

        $rows = Transaction::query()
            ->where('type', Transaction::TYPE_RETURN)
            ->when($notBefore !== null, fn ($query) => $query->where('date', '>=', $notBefore->format('Y-m-d')))
            ->where(function ($match) use ($invoiceForms, $sellInvoices) {
                $match->whereIn('invoice', array_values(array_unique(array_merge(...array_values($invoiceForms)))))
                    ->orWhereIn('description', $sellInvoices);
            })
            ->orderByDesc('id')
            ->toBase()
            ->get(['id', 'invoice', 'description']);

        // MySQL compares without case and without trailing spaces; do the same when matching rows back.
        $key = static fn ($value): string => mb_strtolower(rtrim((string) $value));
        $newestByInvoice = [];
        $newestByDescription = [];
        foreach ($rows as $row) {
            $newestByInvoice[$key($row->invoice)] ??= (int) $row->id;
            $newestByDescription[$key($row->description)] ??= (int) $row->id;
        }

        $posted = [];
        $forSell = [];
        $byInvoice = [];
        foreach ($invoiceForms as $sellInvoice => $forms) {
            $sellKey = $key($sellInvoice);
            $posted[$sellInvoice] = isset($newestByInvoice[$sellKey]) || isset($newestByDescription[$sellKey]);

            $ids = array_filter([$newestByDescription[$sellKey] ?? null]);
            foreach ($forms as $form) {
                $byInvoice[$form] = $newestByInvoice[$key($form)] ?? null;
                $ids[] = $byInvoice[$form];
            }
            $ids = array_filter($ids);
            $forSell[$sellInvoice] = $ids === [] ? null : max($ids);
        }

        PageLookupMemo::prime(JubelioSellReturnGuard::MEMO_RETURN_POSTED, $posted);
        PageLookupMemo::prime(self::MEMO_RETURN_FOR_SELL, $forSell);
        PageLookupMemo::prime(self::MEMO_RETURN_BY_INVOICE, $byInvoice);
        $this->primeJubelioReturnsDone(array_map(
            static fn (array $forms): string => $forms[1],
            array_values($invoiceForms),
        ));

        return $rows;
    }

    /**
     * {@see returnInvoiceTaken()} asks the Jubelio queue per return invoice, and jubelioorders has no index on
     * invoice: answer a page's invoices with one read of that table instead of one per row.
     *
     * @param  list<string>  $returnInvoices
     */
    private function primeJubelioReturnsDone(array $returnInvoices): void
    {
        $returnInvoices = array_values(array_unique(array_filter($returnInvoices, static fn (string $invoice): bool => $invoice !== '')));
        if ($returnInvoices === [] || ! PageLookupMemo::active()) {
            return;
        }

        $key = static fn ($value): string => mb_strtolower(rtrim((string) $value));
        $done = Jubelioorder::query()
            ->where('type', 'RETURN')
            ->whereIn('invoice', $returnInvoices)
            ->where('status', 2)
            ->where('error_type', JubelioOrderSyncStatus::SUCCESS)
            ->toBase()
            ->pluck('invoice')
            ->mapWithKeys(static fn ($invoice): array => [$key($invoice) => true])
            ->all();

        $answers = [];
        foreach ($returnInvoices as $returnInvoice) {
            // Same key as returnInvoiceTaken() without an excepted queue row.
            $answers[$returnInvoice.':'] = isset($done[$key($returnInvoice)]);
        }

        PageLookupMemo::prime(self::MEMO_JUBELIO_RETURN_DONE, $answers);
    }

    private function srInvoiceFor(string $sellInvoice): string
    {
        return str_starts_with(strtoupper($sellInvoice), 'SR-') ? $sellInvoice : 'SR-'.$sellInvoice;
    }

    public function backfillChannelOrderReturnPosted(MarketplaceChannelOrder $order, int $transactionId): void
    {
        if ($transactionId <= 0
            || ! Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')) {
            return;
        }

        if ((int) ($order->posted_return_transaction_id ?? 0) > 0) {
            return;
        }

        $order->forceFill([
            'posted_return_transaction_id' => $transactionId,
            'posted_return_at' => $order->posted_return_at ?? Carbon::now(),
        ])->save();
    }

    /**
     * When RETURN for a sell invoice already exists, mark the Jubelio queue row finished and backfill native channel order.
     *
     * @return array{success: bool, message: string, transaction_id: ?int}
     */
    public function finishJubelioReturnOnExistingReturn(
        Jubelioorder $order,
        int $runCount,
        ?int $executedByUserId,
        string $sellInvoice,
        ?string $returnInvoice = null,
    ): array {
        $sellInvoice = trim($sellInvoice);
        $returnInvoice = trim((string) ($returnInvoice ?? $order->invoice ?? ''));
        $transactionId = $this->existingReturnForSellTransactionId($sellInvoice);
        if ($transactionId === null && $returnInvoice !== '') {
            $transactionId = $this->existingReturnTransactionId($returnInvoice);
        }

        if ($sellInvoice !== '') {
            $channelOrder = $this->sellPostGuard->findChannelOrderByInvoice($sellInvoice);
            if ($channelOrder !== null && $transactionId !== null) {
                $this->backfillChannelOrderReturnPosted($channelOrder, $transactionId);
            }
        }

        $message = $transactionId !== null
            ? "Transaksi sudah ada (RETURN #{$transactionId})."
            : 'Transaksi retur sudah ada.';

        $order->update([
            'run_count' => $runCount,
            'error_type' => JubelioOrderSyncStatus::SUCCESS,
            'error' => $message,
            'stock_error_items' => null,
            'status' => 2,
            'execute_by' => $executedByUserId ?? 0,
            'source_sell_invoice' => $sellInvoice !== '' ? $sellInvoice : $order->source_sell_invoice,
        ]);

        return [
            'success' => true,
            'message' => $message,
            'transaction_id' => $transactionId,
        ];
    }

    public function reconcileNativeSkipBecauseReturnExists(MarketplaceChannelOrder $order, string $sellInvoice, string $returnInvoice): void
    {
        $transactionId = $this->existingReturnForSellTransactionId($sellInvoice);
        if ($transactionId !== null) {
            $this->backfillChannelOrderReturnPosted($order, $transactionId);
        }

        Jubelioorder::query()
            ->where('type', 'RETURN')
            ->where(function ($query) use ($sellInvoice, $returnInvoice) {
                $query->where('source_sell_invoice', $sellInvoice)
                    ->orWhere('invoice', $returnInvoice);
            })
            ->where(function ($query): void {
                $query->where('status', 0)
                    ->orWhere('error_type', JubelioOrderSyncStatus::ERROR_DUPLICATE);
            })
            ->each(function (Jubelioorder $jubelioOrder) use ($sellInvoice): void {
                $this->finishJubelioReturnOnExistingReturn(
                    $jubelioOrder,
                    (int) $jubelioOrder->run_count,
                    null,
                    $sellInvoice,
                    (string) $jubelioOrder->invoice,
                );
            });
    }

    public function jubelioBlockedByNativeReturn(string $sellInvoice): bool
    {
        if ($sellInvoice === '') {
            return false;
        }

        $channelOrder = $this->sellPostGuard->findChannelOrderByInvoice($sellInvoice);
        if ($channelOrder !== null
            && Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')
            && (int) ($channelOrder->posted_return_transaction_id ?? 0) > 0) {
            return true;
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_RETURN)
            ->where('submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE)
            ->where('description', $sellInvoice)
            ->exists();
    }

    public function linkedSellExists(string $sellInvoice): bool
    {
        if ($sellInvoice === '') {
            return false;
        }

        if ($this->sellInvoiceGuard->sellInvoiceInTransactions($sellInvoice)) {
            return true;
        }

        return $this->sellInvoiceGuard->matchingSellInvoiceInTransactions($sellInvoice) !== null;
    }

    /**
     * Invoice string on an existing SELL for this channel order (canonical, suffix needle, or posted_transaction_id).
     */
    public function resolveLinkedSellInvoice(MarketplaceChannelOrder $order, ?string $preferredInvoice = null): ?string
    {
        if ($this->sellPostGuard->verifiedPostedSellTransactionId($order) !== null) {
            $postedId = (int) ($order->posted_transaction_id ?? 0);
            if ($postedId > 0) {
                $txnInvoice = trim((string) $this->sellPostGuard->postedSellTransaction($postedId)?->invoice);

                if ($txnInvoice !== '') {
                    return $txnInvoice;
                }
            }
        }

        $existing = $this->sellPostGuard->resolveExistingSellInvoice($order);
        if ($existing !== null) {
            return $existing;
        }

        $preferredInvoice = trim((string) ($preferredInvoice ?? $this->sellPostGuard->resolveNativeInvoice($order)));
        if ($preferredInvoice === '') {
            return null;
        }

        if ($this->sellInvoiceGuard->sellInvoiceInTransactions($preferredInvoice)) {
            return $preferredInvoice;
        }

        $matched = $this->sellInvoiceGuard->matchingSellInvoiceInTransactions($preferredInvoice);

        return $matched !== null ? $matched : null;
    }

    public function linkedSellExistsForOrder(MarketplaceChannelOrder $order, ?string $preferredInvoice = null): bool
    {
        return $this->resolveLinkedSellInvoice($order, $preferredInvoice) !== null;
    }
}
