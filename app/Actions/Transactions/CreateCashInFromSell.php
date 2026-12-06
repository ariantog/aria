<?php

namespace App\Actions\Transactions;

use App\Models\Addrbook;
use App\Models\Transaction;
use App\Services\SellCashInPresenter;
use App\Services\SellPaymentVariance;
use App\Services\StandaloneInvoiceSettlement;
use App\Services\TransactionService;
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

        $amount = (float) $data['amount'];
        if ($amount < 0.01) {
            throw ValidationException::withMessages([
                'amount' => ['Amount must be at least 0.01.'],
            ]);
        }

        $shippingAmount = (float) ($data['shipping_amount'] ?? 0);
        if ($shippingAmount < 0) {
            throw ValidationException::withMessages([
                'shipping_amount' => ['Shipping amount cannot be negative.'],
            ]);
        }

        $date = ! empty($data['date'])
            ? Carbon::parse((string) $data['date'])->toDateString()
            : Carbon::today()->toDateString();

        $invoice = $sell->invoice ?: (string) $sell->id;
        $cashIns = [];

        return DB::transaction(function () use ($sell, $contactId, $contactType, $account, $date, $amount, $shippingAmount, $invoice, $data, &$cashIns) {
            $cashIns[] = $this->createCashInRow(
                $contactId,
                $contactType,
                $account,
                $date,
                $amount,
                $invoice,
                null,
            );

            if ($shippingAmount >= 0.01) {
                $cashIns[] = $this->createCashInRow(
                    $contactId,
                    $contactType,
                    $account,
                    $date,
                    $shippingAmount,
                    $invoice,
                    'Ongkir / biaya kirim',
                );
            }

            $variance = null;
            if (filter_var($data['create_fee_adjust'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $remaining = isset($data['sell_remaining'])
                    ? (float) $data['sell_remaining']
                    : $sell->displayGrandTotal();
                $expenseId = (int) ($data['variance_expense_addrbook_id'] ?? 0);
                if ($expenseId > 0) {
                    $variance = app(SellPaymentVariance::class)->execute(
                        $sell,
                        $remaining,
                        $amount,
                        $expenseId,
                        $date,
                        $data,
                    );
                }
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
