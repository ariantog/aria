<?php

namespace App\Http\Requests;

use App\Models\Addrbook;
use App\Models\ReportingEntity;
use App\Models\Transaction;
use App\Services\SellCashInPresenter;
use App\Services\StandaloneInvoiceSettlement;
use App\Support\SellPaymentTotals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreSellCashInRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creatingShipping = $this->boolean('create_shipping_cash_in');
        $feeAdjust = $this->boolean('create_fee_adjust');

        return [
            'date' => ['nullable', 'date'],
            'account_id' => ['required', 'integer', 'exists:customers,id'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'create_shipping_cash_in' => ['sometimes', 'boolean'],
            'shipping_amount' => [$creatingShipping ? 'required' : 'nullable', 'numeric', 'min:0.01'],
            'create_fee_adjust' => ['sometimes', 'boolean'],
            'variance_expense_addrbook_id' => [$feeAdjust ? 'required' : 'nullable', 'integer', 'exists:customers,id'],
            'variance_record_ppn' => ['sometimes', 'boolean'],
            'variance_record_pph' => ['sometimes', 'boolean'],
            'variance_ppn_dpp' => ['nullable', 'numeric', 'min:0'],
            'variance_ppn' => ['nullable', 'numeric', 'min:0'],
            'variance_pph' => ['nullable', 'numeric', 'min:0'],
            'return_invoice_id' => ['nullable', 'integer', 'exists:standalone_invoices,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $accountId = (int) $this->input('account_id');
            if ($accountId < 1) {
                return;
            }

            $account = Addrbook::query()->find($accountId);
            if (! $account || (int) $account->type !== Addrbook::TYPE_BANK) {
                $validator->errors()->add('account_id', 'Select a bank account.');
            }

            $expenseId = (int) $this->input('variance_expense_addrbook_id');
            if ($expenseId > 0) {
                $expense = Addrbook::query()->find($expenseId);
                if (! $expense || (int) $expense->type !== Addrbook::TYPE_ACCOUNT) {
                    $validator->errors()->add('variance_expense_addrbook_id', 'Variance expense account must be a ledger account.');
                }
            }

            /** @var Transaction|null $sell */
            $sell = $this->route('transaction');
            if (! $sell || (int) $sell->type !== Transaction::TYPE_SELL) {
                return;
            }

            $amount = (float) $this->input('amount');
            $feeAdjust = $this->boolean('create_fee_adjust');

            if ($feeAdjust) {
                $user = $this->user();
                if (! $user?->can(Transaction::getPermissions()['type-adjust'])) {
                    $validator->errors()->add('create_fee_adjust', 'You do not have permission to create adjustment transactions.');
                }

                $invoiceSettlement = app(StandaloneInvoiceSettlement::class)->snapshotForTransaction($sell);
                $formContext = app(SellCashInPresenter::class)->forSell($sell, $user, $invoiceSettlement);
                $remaining = round(max(0, abs((float) ($formContext['remaining'] ?? $sell->displayGrandTotal()))), 2);
                $amount = round(abs($amount), 2);

                if ($amount >= $remaining - 0.01) {
                    $validator->errors()->add(
                        'create_fee_adjust',
                        'Fee adjustment is only needed when the invoice cash-in amount is less than the remaining sell balance.',
                    );
                }

                $selisih = SellPaymentTotals::selisihAmount($remaining, $amount);
                if ($selisih !== null && $selisih >= 0.01 && $expenseId < 1) {
                    $validator->errors()->add(
                        'variance_expense_addrbook_id',
                        'Choose an expense ledger account for the bank fee / potongan selisih.',
                    );
                }
            }

            $recordPpn = filter_var($this->input('variance_record_ppn', false), FILTER_VALIDATE_BOOLEAN);
            if ($recordPpn && $accountId > 0) {
                $entity = ReportingEntity::findActiveForBank($accountId);
                if (! $entity?->is_pkp) {
                    $validator->errors()->add('variance_record_ppn', 'PPN on variance is only for PKP reporting entities.');
                }
            }
        });
    }
}