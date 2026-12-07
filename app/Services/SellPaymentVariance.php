<?php

namespace App\Services;

use App\Models\Addrbook;
use App\Models\Transaction;
use App\Support\SellPaymentTotals;
use App\Support\VarianceCashTaxAmounts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SellPaymentVariance
{
    public function __construct(
        private readonly TransactionService $transactionService,
    ) {}

    /**
     * Post bank-fee / potongan selisih as Adjust: expense ledger (sender) → sell counterparty (receiver).
     * Matches manual Adjust convention so customer balance moves like cash-in (+receiver) and expense grows (sender −).
     *
     * @param  array{variance_record_ppn?: bool, variance_record_pph?: bool, variance_ppn_dpp?: float|null, variance_ppn?: float|null, variance_pph?: float|null}  $varianceOptions
     */
    public function execute(
        Transaction $sell,
        float $sellRemaining,
        float $invoiceBankAmount,
        int $varianceExpenseAddrbookId,
        ?string $date = null,
        array $varianceOptions = [],
    ): ?Transaction {
        $selisih = SellPaymentTotals::selisihAmount($sellRemaining, $invoiceBankAmount);
        if ($selisih === null || $selisih < 0.01) {
            return null;
        }

        $expenseAccount = Addrbook::query()->find($varianceExpenseAddrbookId);
        if (! $expenseAccount || (int) $expenseAccount->type !== Addrbook::TYPE_ACCOUNT) {
            throw ValidationException::withMessages([
                'variance_expense_addrbook_id' => ['Variance expense account must be a ledger account.'],
            ]);
        }

        $counterparty = app(SellCashInPresenter::class)->cashInReceiver($sell);
        if (! $counterparty || ! in_array((int) $counterparty->type, Addrbook::cashPartyTypes(), true)) {
            throw ValidationException::withMessages([
                'variance_expense_addrbook_id' => ['Cannot post variance without a sell receiver (customer / reseller / supplier).'],
            ]);
        }

        $amount = $selisih;
        $postDate = $date ?? now()->toDateString();
        $grandTotal = Transaction::signedAmount(Transaction::TYPE_ADJUST, $amount);
        $taxInput = [
            'record_ppn' => filter_var($varianceOptions['variance_record_ppn'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'record_pph' => filter_var($varianceOptions['variance_record_pph'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'ppn_dpp' => $varianceOptions['variance_ppn_dpp'] ?? null,
            'ppn' => $varianceOptions['variance_ppn'] ?? null,
            'pph' => $varianceOptions['variance_pph'] ?? null,
        ];
        $tax = VarianceCashTaxAmounts::resolve($amount, $taxInput);

        $invoice = $sell->invoice ?: (string) $sell->id;

        return DB::transaction(function () use ($counterparty, $expenseAccount, $postDate, $grandTotal, $amount, $tax, $invoice, $sell) {
            $transaction = Transaction::create([
                'date' => $postDate,
                'type' => Transaction::TYPE_ADJUST,
                'sender_type' => Addrbook::TYPE_ACCOUNT,
                'sender_id' => $expenseAccount->id,
                'receiver_type' => (int) $counterparty->type,
                'receiver_id' => $counterparty->id,
                'invoice' => $invoice,
                'notes' => sprintf(
                    'Selisih pembayaran sell #%d (Rp %s)',
                    $sell->id,
                    number_format($amount, 2, '.', ''),
                ),
                'user_id' => Auth::id(),
                'status' => Transaction::STATUS_COMPLETED,
                'total' => $grandTotal,
                'total_items' => 0,
                'adjustment' => 0,
                'discount' => 0,
                'ppn' => $tax['ppn'],
                'ppn_dpp' => $tax['ppn_dpp'],
                'pph' => $tax['pph'],
                'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            ]);

            $this->transactionService->handleTransaction($transaction);

            return $transaction;
        });
    }
}