<?php

namespace App\Actions\Transactions;

use App\Models\Addrbook;
use App\Models\Transaction;
use App\Services\OngkirLedgerResolver;
use App\Services\SellCashInPresenter;
use App\Services\SellPaymentVariance;
use App\Services\StandaloneInvoiceSettlement;
use App\Services\TransactionService;
use App\Support\SellPaymentTotals;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateCashInFromSell
{
    public function __construct(private readonly TransactionService $transactionService) {}

    /**
     * @param  array{
     *     date?: string|null,
     *     account_id: int,
     *     amount: float,
     *     shipping_amount?: float|null,
     *     create_fee_adjust?: bool,
     *     sell_remaining?: float|null,
     *     variance_expense_addrbook_id?: int|null,
     *     variance_record_ppn?: bool,
     *     variance_record_pph?: bool,
     *     variance_ppn_dpp?: float|null,
     *     variance_ppn?: float|null,
     *     variance_pph?: float|null,
     * }  $data
     * @return array{cash_ins: list<Transaction>, variance: Transaction|null}
     */
    public function execute(Transaction $sell, array $data): array
    {
        $this->assertSell($sell);

        $contact = app(SellCashInPresenter::class)->cashInReceiver($sell);
        $contactId = $contact?->id ?: (int) $sell->receiver_id;
        $contactType = $contact ? (int) $contact->type : (int) $sell->receiver_type;
        if ($contactId < 1 || ! in_array($contactType, Addrbook::cashPartyTypes(), true)) {
            throw ValidationException::withMessages([
                'amount' => ['Sell receiver must be a customer, reseller, supplier, or ledger to create cash in.'],
            ]);
        }

        $account = Addrbook::findOrFail((int) $data['account_id']);
        if ((int) $account->type !== Addrbook::TYPE_BANK) {
            throw ValidationException::withMessages([
                'account_id' => ['Select a bank account.'],
            ]);
        }

        $amount = round(abs((float) $data['amount']), 2);
        $shippingAmount = round(max(0, (float) ($data['shipping_amount'] ?? 0)), 2);
        $remaining = round(max(0, abs((float) ($data['sell_remaining'] ?? $sell->displayGrandTotal()))), 2);
        $feeAdjust = filter_var($data['create_fee_adjust'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $selisihOnly = $feeAdjust && SellPaymentTotals::selisihOnlyClose($remaining, $amount);
        $invoiceCashInAmount = $selisihOnly ? 0.0 : $amount;

        if ($invoiceCashInAmount < 0.01 && $shippingAmount < 0.01 && ! $feeAdjust) {
            throw ValidationException::withMessages([
                'amount' => ['Amount must be at least 0.01.'],
            ]);
        }

        if ($feeAdjust) {
            $selisih = SellPaymentTotals::resolveFeeAdjustSelisih($remaining, $amount);
            if ($selisih === null || $selisih < 0.01) {
                throw ValidationException::withMessages([
                    'create_fee_adjust' => 'No selisih to post — lower the amount below remaining or turn off fee adjust.',
                ]);
            }
        } elseif ($invoiceCashInAmount < 0.01) {
            throw ValidationException::withMessages([
                'amount' => ['Amount must be at least 0.01.'],
            ]);
        }

        $date = ! empty($data['date'])
            ? Carbon::parse((string) $data['date'])->toDateString()
            : Carbon::today()->toDateString();

        $invoice = $sell->invoice ?: (string) $sell->id;

        return DB::transaction(function () use ($sell, $contactId, $contactType, $account, $date, $invoiceCashInAmount, $shippingAmount, $invoice, $data, $remaining, $feeAdjust, $selisihOnly) {
            $cashIns = [];

            if ($invoiceCashInAmount >= 0.01) {
                $cashIns[] = $this->createCashInRow(
                    $contactId,
                    $contactType,
                    $account,
                    $date,
                    $invoiceCashInAmount,
                    $invoice,
                    null,
                );
            }

            if ($shippingAmount >= 0.01) {
                $ongkirLedger = app(OngkirLedgerResolver::class)->resolve();
                if (! $ongkirLedger) {
                    throw ValidationException::withMessages([
                        'shipping_amount' => [
                            'Ongkir ledger tidak dikonfigurasi. Atur System Settings → Ongkir ledger (cash-in), atau buat akun bernama Ongkos Kirim / Biaya Ongkir.',
                        ],
                    ]);
                }

                $cashIns[] = $this->createCashInRow(
                    (int) $ongkirLedger->id,
                    Addrbook::TYPE_ACCOUNT,
                    $account,
                    $date,
                    $shippingAmount,
                    $invoice,
                    'Ongkir / biaya kirim',
                );
            }

            $variance = null;
            if ($feeAdjust) {
                $expenseId = (int) ($data['variance_expense_addrbook_id'] ?? 0);
                if ($expenseId > 0) {
                    $bankForVariance = $selisihOnly ? 0.0 : $invoiceCashInAmount;
                    $variance = app(SellPaymentVariance::class)->execute(
                        $sell,
                        $remaining,
                        $bankForVariance,
                        $expenseId,
                        $date,
                        $data,
                    );
                }
            }

            if ($cashIns === [] && $variance === null) {
                throw ValidationException::withMessages([
                    'amount' => ['Nothing to create — check amount, ongkir, or fee adjust settings.'],
                ]);
            }

            app(StandaloneInvoiceSettlement::class)
                ->reconcileByNumber((string) $invoice, Auth::user());

            return [
                'cash_ins' => array_map(
                    fn (Transaction $trx) => $trx->fresh(['sender', 'receiver']) ?? $trx,
                    $cashIns,
                ),
                'variance' => $variance,
            ];
        });
    }

    private function createCashInRow(
        int $contactId,
        int $contactType,
        Addrbook $account,
        string $date,
        float $amount,
        string $invoice,
        ?string $notes,
    ): Transaction {
        $grandTotal = Transaction::signedAmount(Transaction::TYPE_CASH_IN, $amount);

        $trx = Transaction::create([
            'date' => $date,
            'type' => Transaction::TYPE_CASH_IN,
            'sender_type' => $contactType,
            'sender_id' => $contactId,
            'receiver_type' => (int) $account->type,
            'receiver_id' => $account->id,
            'invoice' => $invoice,
            'notes' => $notes,
            'user_id' => Auth::id(),
            'status' => Transaction::STATUS_COMPLETED,
            'total' => $grandTotal,
            'total_items' => 0,
            'adjustment' => 0,
            'discount' => 0,
            'ppn' => 0,
            'ppn_dpp' => null,
            'pph' => null,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        ]);

        $this->transactionService->handleTransaction($trx);

        return $trx;
    }

    private function assertSell(Transaction $sell): void
    {
        if ((int) $sell->type !== Transaction::TYPE_SELL) {
            throw ValidationException::withMessages([
                'amount' => ['Cash in can only be created from a sell transaction.'],
            ]);
        }

        if ((int) $sell->status === Transaction::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'amount' => ['Cash in cannot be created from a cancelled sell.'],
            ]);
        }
    }
}