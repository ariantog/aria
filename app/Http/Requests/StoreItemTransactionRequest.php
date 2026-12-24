<?php

namespace App\Http\Requests;

use App\Models\Addrbook;
use App\Models\ReportingEntity;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\Jubelio\JubelioUnlinkedSubmitGuard;
use App\Support\ItemQuantityValidator;
use App\Support\SellPaymentTotals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreItemTransactionRequest extends FormRequest
{
    public function rules(): array
    {
        $creatingCashIn = $this->boolean('create_cash_in');
        $creatingShipping = $creatingCashIn && $this->boolean('create_shipping_cash_in');
        $feeAdjust = $creatingCashIn && $this->boolean('create_fee_adjust');

        return [
            'date' => ['required', 'date'],
            'due' => ['nullable', 'date'],
            'type' => ['required', 'string', Rule::in(array_keys(config('transaction_rules', [])))],
            'sender_id' => ['required', 'integer', 'exists:customers,id'],
            'receiver_id' => ['required', 'integer', 'exists:customers,id'],
            'invoice' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'integer', 'exists:items,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:1'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.note' => ['nullable', 'string', 'max:1000'],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'adjustment' => ['nullable', 'numeric'],
            'ppn_included' => ['sometimes', 'boolean'],
            'create_cash_in' => ['sometimes', 'boolean'],
            'cash_in_amount' => [$creatingCashIn ? 'required' : 'nullable', 'numeric', 'min:0.01'],
            'cash_in_account_id' => [$creatingCashIn ? 'required' : 'nullable', 'integer', 'exists:customers,id'],
            'cash_in_date' => ['nullable', 'date'],
            'cash_in_sell_remaining' => [$feeAdjust ? 'required' : 'nullable', 'numeric', 'min:0.01'],
            'create_shipping_cash_in' => ['sometimes', 'boolean'],
            'shipping_amount' => [$creatingShipping ? 'required' : 'nullable', 'numeric', 'min:0.01'],
            'create_fee_adjust' => ['sometimes', 'boolean'],
            'variance_expense_addrbook_id' => [$feeAdjust ? 'required' : 'nullable', 'integer', 'exists:customers,id'],
            'variance_record_ppn' => ['sometimes', 'boolean'],
            'variance_record_pph' => ['sometimes', 'boolean'],
            'variance_ppn_dpp' => ['nullable', 'numeric', 'min:0'],
            'variance_ppn' => ['nullable', 'numeric', 'min:0'],
            'variance_pph' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'At least one item is required.',
            'items.min' => 'At least one item is required.',
            'items.*.item_id.required' => 'Each item must be selected.',
            'items.*.item_id.exists' => 'One or more selected items do not exist.',
            'items.*.quantity.required' => 'Quantity is required for each item.',
            'items.*.quantity.min' => 'Quantity must be at least 1.',
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($this->input('type') !== 'move') {
                return;
            }

            $senderId = (int) $this->input('sender_id');
            $receiverId = (int) $this->input('receiver_id');
            if ($senderId < 1 || $receiverId < 1) {
                return;
            }

            $sender = Addrbook::query()->find($senderId);
            $receiver = Addrbook::query()->find($receiverId);
            if (! $sender || ! $receiver) {
                return;
            }

            try {
                Transaction::assertMovePartiesAllowed($this->user(), $sender, $receiver);
            } catch (\Illuminate\Validation\ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        });

        $validator->after(function (Validator $validator) {
            $items = $this->input('items', []);
            if (! is_array($items)) {
                return;
            }

            foreach (ItemQuantityValidator::validateLines($items) as $message) {
                $validator->errors()->add('items', $message);
            }
        });

        $validator->after(function (Validator $validator) {
            $type = (string) $this->input('type', '');
            if (! in_array($type, ['sell', 'move'], true)) {
                return;
            }

            if (JubelioUnlinkedSubmitGuard::userMaySubmitWithUnlinked($this->user())) {
                return;
            }

            $itemIds = collect($this->input('items', []))
                ->pluck('item_id')
                ->all();

            if (! JubelioUnlinkedSubmitGuard::blocksSubmit(
                $type,
                (int) $this->input('sender_id'),
                (int) $this->input('receiver_id'),
                is_array($itemIds) ? $itemIds : [],
            )) {
                return;
            }

            $validator->errors()->add(
                'items',
                'Satu atau lebih baris belum terhubung ke Jubelio pada gudang terhubung — transaksi tidak dapat disimpan tanpa izin khusus.',
            );
        });

        $validator->after(function (Validator $validator) {
            if (! $this->boolean('create_cash_in')) {
                return;
            }

            if ($this->input('type') !== 'sell') {
                $validator->errors()->add('create_cash_in', 'Cash in can only be created with a sell transaction.');

                return;
            }

            $accountId = (int) $this->input('cash_in_account_id');
            if ($accountId < 1) {
                return;
            }

            $account = Addrbook::query()->find($accountId);
            if (! $account || (int) $account->type !== Addrbook::TYPE_BANK) {
                $validator->errors()->add('cash_in_account_id', 'Select a bank account.');
            }

            $expenseId = (int) $this->input('variance_expense_addrbook_id');
            if ($expenseId > 0) {
                $expense = Addrbook::query()->find($expenseId);
                if (! $expense || (int) $expense->type !== Addrbook::TYPE_ACCOUNT) {
                    $validator->errors()->add('variance_expense_addrbook_id', 'Variance expense account must be a ledger account.');
                }
            }

            if ($this->boolean('create_fee_adjust')) {
                $user = $this->user();
                if (! $user?->can(Transaction::getPermissions()['type-adjust'])) {
                    $validator->errors()->add('create_fee_adjust', 'You do not have permission to create adjustment transactions.');
                }

                $remaining = round(max(0, abs((float) $this->input('cash_in_sell_remaining'))), 2);
                $amount = round(abs((float) $this->input('cash_in_amount')), 2);
                $selisih = SellPaymentTotals::resolveFeeAdjustSelisih($remaining, $amount);
                if ($selisih === null || $selisih < 0.01) {
                    $validator->errors()->add(
                        'create_fee_adjust',
                        'No selisih to post for this amount and remaining balance.',
                    );
                } elseif ($expenseId < 1) {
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

        $validator->after(function (Validator $validator) {
            $type = (string) $this->input('type', '');
            $invoice = trim((string) $this->input('invoice', ''));
            if ($invoice === '') {
                return;
            }

            $guard = app(JubelioSellInvoiceGuard::class);

            if ($type === 'sell' && $guard->sellInvoiceInTransactions($invoice)) {
                $validator->errors()->add(
                    'invoice',
                    'Invoice jual sudah digunakan pada transaksi SELL lain — tidak boleh duplikat.',
                );

                return;
            }

            if ($type === 'return' && $guard->returnInvoiceInTransactions($invoice)) {
                $validator->errors()->add(
                    'invoice',
                    'Invoice retur sudah digunakan pada transaksi RETURN lain — tidak boleh duplikat.',
                );
            }
        });
    }

    public function wantsCashIn(): bool
    {
        return $this->boolean('create_cash_in');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cashInPayload(): ?array
    {
        if (! $this->wantsCashIn()) {
            return null;
        }

        $data = $this->validated();

        return [
            'date' => $data['cash_in_date'] ?? null,
            'account_id' => (int) $data['cash_in_account_id'],
            'amount' => (float) $data['cash_in_amount'],
            'shipping_amount' => $this->boolean('create_shipping_cash_in')
                ? (float) ($data['shipping_amount'] ?? 0)
                : 0,
            'create_fee_adjust' => $this->boolean('create_fee_adjust'),
            'sell_remaining' => isset($data['cash_in_sell_remaining'])
                ? (float) $data['cash_in_sell_remaining']
                : null,
            'variance_expense_addrbook_id' => $data['variance_expense_addrbook_id'] ?? null,
            'variance_record_ppn' => $this->boolean('variance_record_ppn'),
            'variance_record_pph' => $this->boolean('variance_record_pph'),
            'variance_ppn_dpp' => $data['variance_ppn_dpp'] ?? null,
            'variance_ppn' => $data['variance_ppn'] ?? null,
            'variance_pph' => $data['variance_pph'] ?? null,
        ];
    }

    public function validatedType(): int
    {
        $config = config("transaction_rules.{$this->validated('type')}");

        return (int) $config['id'];
    }
}
