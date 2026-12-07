@php
    use App\Models\Addrbook;
    $sellCashIn = $sellCashIn ?? null;
    $transaction = $transaction ?? null;
    $invoiceOnly = (bool) ($sellCashIn['invoice_only'] ?? false);
    $canCreate = (bool) ($sellCashIn['can_create'] ?? false);
    $canCreateCashIn = (bool) ($sellCashIn['can_create_cash_in'] ?? $canCreate);
    $canPostSelisih = (bool) ($sellCashIn['can_post_selisih'] ?? false);
    $banks = $sellCashIn['banks'] ?? collect();
    $cashPartyLookupUrl = route('transactions.lookup', [
        'type' => 'cash-in',
        'role' => 'sender',
        'addrbook_type' => $invoiceOnly
            ? Addrbook::invoiceCashInSenderTypes()
            : Addrbook::cashPartyTypes(),
    ]);
    $initialSender = null;
    if (old('sender_id')) {
        $oldSender = Addrbook::query()->find((int) old('sender_id'));
        if ($oldSender) {
            $initialSender = ['id' => $oldSender->id, 'name' => $oldSender->name];
        }
    }
    $defaultAccount = $sellCashIn['default_account'] ?? null;
    $linked = $sellCashIn['linked'] ?? collect();
    $defaultAmount = (float) ($sellCashIn['default_amount'] ?? 0);
    $defaultDate = $sellCashIn['default_date'] ?? now()->toDateString();
    $minDate = $sellCashIn['min_date'] ?? '';
    $paidTotal = (float) ($sellCashIn['paid_total'] ?? 0);
    $remaining = (float) ($sellCashIn['remaining'] ?? 0);
    $sellTotal = (float) ($sellCashIn['sell_total'] ?? 0);
    $autoEnable = (bool) ($sellCashIn['auto_enable'] ?? false);
    $hideDate = (bool) ($sellCashIn['hide_date'] ?? false);
    $returnInvoiceId = $sellCashIn['return_invoice_id'] ?? null;
    $formAction = $invoiceOnly
        ? ($sellCashIn['cash_in_store_url'] ?? '#')
        : ($transaction ? route('transactions.sell-cash-in.store', $transaction) : '#');
    $hasCashInErrors = $errors->has('amount') || $errors->has('account_id') || $errors->has('date') || $errors->has('sender_id');
    $fmt = fn ($n) => format_table_amount($n);
    $initialEnabled = ($autoEnable || $hasCashInErrors) ? 'true' : 'false';
    $defaultFeeAdjust = (bool) ($sellCashIn['default_fee_adjust'] ?? false);
    $hasLinkedCashIn = $linked->isNotEmpty();
    $initialAmount = $hasCashInErrors && old('amount') !== null ? (float) old('amount') : $defaultAmount;
    $showCard = $sellCashIn && ($transaction || $invoiceOnly) && ($canCreate || $linked->isNotEmpty());
    $canCreateFeeAdjust = (bool) ($sellCashIn['can_create_fee_adjust'] ?? false);
    $sellRemaining = round(max(0, abs((float) ($sellCashIn['remaining'] ?? $defaultAmount))), 2);
    $expenseAccounts = $sellCashIn['expense_accounts'] ?? collect();
    $ppnRate = (float) ($sellCashIn['ppn_rate'] ?? 11);
    $pphRate = (float) ($sellCashIn['pph_rate'] ?? 10);
    $pkpBankIds = $sellCashIn['pkp_bank_ids'] ?? [];
    $defaultBankId = (int) ($defaultAccount['id'] ?? 0);
    $varianceEntityIsPkp = in_array($defaultBankId, $pkpBankIds, true);
    $invoiceOnlyPanel = $invoiceOnly;
@endphp
@if($showCard)
<div class="print:hidden rounded-xl border border-gray-200 bg-white shadow-sm"
     data-testid="sell-cash-in-card"
     x-data="sellCashInPanel(@js([
         'enabled' => ($autoEnable || $hasCashInErrors),
         'amount' => $initialAmount,
         'sellRemaining' => $sellRemaining,
         'accountId' => (string) old('account_id', $defaultAccount['id'] ?? ''),
         'senderId' => (string) old('sender_id', ''),
         'date' => old('date', $defaultDate),
         'minDate' => $minDate,
         'hideDate' => $hideDate,
         'invoiceOnly' => $invoiceOnlyPanel,
         'shippingEnabled' => (bool) old('create_shipping_cash_in'),
         'shippingAmount' => (float) old('shipping_amount', 0),
         'feeAdjustEnabled' => (bool) old('create_fee_adjust', $defaultFeeAdjust),
         'autoEnable' => (bool) $autoEnable,
         'canCreateCashIn' => $canCreateCashIn,
         'canPostSelisih' => $canPostSelisih,
         'hasLinkedCashIn' => $hasLinkedCashIn,
         'canCreateFeeAdjust' => $canCreateFeeAdjust,
         'varianceExpenseId' => (string) old('variance_expense_addrbook_id', ''),
         'ppnRate' => $ppnRate,
         'pphRate' => $pphRate,
         'pkpBankIds' => $pkpBankIds,
         'varianceEntityIsPkp' => $varianceEntityIsPkp,
     ]))">
    <div class="flex items-start justify-between gap-3 border-b border-gray-100 px-4 py-3 sm:px-5">
        <div>
            <h2 class="text-sm font-semibold text-gray-900">Cash In</h2>
            @if($invoiceOnly)
            <p class="mt-0.5 text-xs text-gray-500">Record payment against invoice {{ $sellCashIn['invoice_number'] ?? '' }}. Link a sell later to reconcile stock.</p>
            @else
            <p class="mt-0.5 text-xs text-gray-500">Record payment from {{ $transaction->receiver?->name ?: 'the receiver' }} with the same invoice. Split ongkir as a second cash-in, or post bank-fee selisih as Adjust.</p>
            @endif
            @if($paidTotal > 0.009 || ($autoEnable && ($remaining > 0.009 || $sellTotal > 0.009)))
            <p class="mt-1 text-xs text-gray-600" data-testid="sell-cash-in-summary">
                Paid {{ $fmt($paidTotal) }} of {{ $fmt($sellTotal) }}
                @if($remaining > 0.009)
                    · Remaining {{ $fmt($remaining) }}
                @endif
            </p>
            @endif
        </div>
        @if(($canCreateCashIn || $canPostSelisih) && ! $autoEnable)
        <label class="inline-flex cursor-pointer items-center gap-2" title="Create cash in">
            <span class="text-xs font-medium text-gray-600" x-text="enabled ? 'On' : 'Off'">Off</span>
            <span class="relative inline-flex h-6 w-11 shrink-0 items-center">
                <input type="checkbox" x-model="enabled" data-testid="sell-cash-in-switch"
                       class="peer sr-only">
                <span class="absolute inset-0 rounded-full bg-gray-300 peer-checked:bg-blue-600"></span>
                <span class="absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-5"></span>
            </span>
        </label>
        @endif
    </div>

    @if($linked->isNotEmpty())
    <div class="border-b border-gray-100 px-4 py-3 sm:px-5">
        <h3 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500">Linked cash-in ({{ $linked->count() }})</h3>
        <ul class="divide-y divide-gray-100 rounded-lg border border-gray-100">
            @foreach($linked as $cashIn)
            <li class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                <a href="{{ route('transactions.show', $cashIn) }}" class="font-medium text-blue-700 hover:underline">
                    #{{ $cashIn->id }}
                    <span class="font-normal text-gray-500">{{ $cashIn->receiver?->name }}</span>
                </a>
                <span class="font-mono tabular-nums text-gray-900">{{ $fmt($cashIn->displayGrandTotal()) }}</span>
            </li>
            @endforeach
        </ul>
    </div>
    @endif

    @if($canCreate)
    <form method="POST" action="{{ $formAction }}"
          @if(! $autoEnable) x-show="enabled" x-cloak @endif
          @submit="guardSellCashInSubmit($event)"
          class="space-y-4 px-4 py-4 sm:px-5"
          data-testid="sell-cash-in-form">
        @csrf
        @if($returnInvoiceId && ! $invoiceOnly)
            <input type="hidden" name="return_invoice_id" value="{{ $returnInvoiceId }}">
        @endif
        @if($hideDate)
            <input type="hidden" name="date" value="{{ $defaultDate }}">
        @endif
        <div class="space-y-4">
            @if($invoiceOnly)
            <div>
                <label for="sell-cash-in-sender-query" class="mb-1 block text-sm font-medium text-gray-700">From (customer)</label>
                <input type="hidden" name="sender_id" x-model="senderId">
                <div x-data="asyncCombobox({
                    endpoint: @js($cashPartyLookupUrl),
                    placeholder: 'Search customer or reseller…',
                    initial: @js($initialSender),
                    onSelect: (item) => { senderId = item ? String(item.id) : ''; }
                })" class="relative">
                    <div class="relative flex h-10 w-full overflow-hidden rounded-lg border focus-within:border-blue-500 focus-within:ring-1 focus-within:ring-blue-500"
                         :class="!senderValid() ? 'border-red-400 bg-red-50' : 'border-gray-300'">
                        <input type="text" id="sell-cash-in-sender-query"
                               x-model="query"
                               @input="handleInput()"
                               @focus="handleFocus()"
                               @keydown="handleKeydown($event)"
                               @keyup="handleKeyup($event)"
                               :readonly="keyboardNavLock()"
                               data-testid="sell-cash-in-sender"
                               :placeholder="placeholder"
                               class="flex-1 border-none bg-transparent px-3 py-2 text-sm outline-none placeholder-gray-400"
                               autocomplete="off">
                        <button type="button" @click="open = !open; if(!items.length) doSearch(query)"
                                class="flex shrink-0 items-center px-2 text-gray-400">
                            <svg x-show="!loading" class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l4-4 4 4m0 6l-4 4-4-4"/></svg>
                            <svg x-show="loading" class="h-4 w-4 animate-spin text-gray-400" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                        </button>
                    </div>
                    <div x-show="open" x-cloak @click.away="open = false" class="combobox-options" x-ref="optionsList">
                        <div x-show="!loading && items.length === 0" class="px-3 py-2 text-sm text-gray-400" x-text="emptyMessage()"></div>
                        <template x-for="(item, idx) in items" :key="item.id">
                            <div @click="selectItem(item)"
                                 @mouseenter="activeIndex = idx"
                                 class="combobox-option"
                                 :class="{ 'active': activeIndex === idx }">
                                <span x-text="item.name"></span>
                            </div>
                        </template>
                    </div>
                </div>
                @error('sender_id')
                    <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                @enderror
            </div>
            @endif
            <div @class([
                'grid grid-cols-1 items-end gap-4',
                'sm:grid-cols-2' => $hideDate || $invoiceOnly,
                'sm:grid-cols-3' => ! $hideDate && ! $invoiceOnly,
            ])>
                @if(! $hideDate)
                <div>
                    <label for="sell-cash-in-date" class="mb-1 block text-sm font-medium text-gray-700">Date</label>
                    <input type="date" id="sell-cash-in-date" name="date" x-model="date"
                           min="{{ $minDate }}"
                           data-testid="sell-cash-in-date"
                           class="w-full rounded-lg border px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500"
                           :class="!dateValid() ? 'border-red-400 bg-red-50' : 'border-gray-300'">
                    @error('date')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                @endif
                <div>
                    <label for="sell-cash-in-amount" class="mb-1 block text-sm font-medium text-gray-700">Invoice amount (Rp)</label>
                    <input type="number" id="sell-cash-in-amount" name="amount" min="0.01" step="any"
                           x-model.number="amount"
                           @input="onAmountChange()"
                           data-testid="sell-cash-in-amount"
                           class="w-full rounded-lg border px-3 py-2 text-right text-sm font-mono tabular-nums focus:border-blue-500 focus:ring-1 focus:ring-blue-500"
                           :class="!amountValid() ? 'border-red-400 bg-red-50' : 'border-gray-300'">
                    @error('amount')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="sell-cash-in-bank" class="mb-1 block text-sm font-medium text-gray-700">Bank</label>
                    <select id="sell-cash-in-bank" name="account_id" x-model="accountId"
                            @change="onBankChange()"
                            data-testid="sell-cash-in-bank"
                            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500">
                        <option value="">Select bank account…</option>
                        @foreach($banks as $bank)
                        <option value="{{ $bank->id }}" @selected((string) ($defaultAccount['id'] ?? '') === (string) $bank->id)>{{ $bank->name }}</option>
                        @endforeach
                    </select>
                    @error('account_id')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
            </div>
            @if(! $invoiceOnly && $canCreateCashIn)
            <div class="rounded-lg border border-gray-100 bg-gray-50/80 p-3 space-y-3">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <p class="text-sm font-medium text-gray-800">Separate ongkir cash-in</p>
                        <p class="text-[11px] text-gray-500">Second cash-in, same invoice — when transfer includes shipping.</p>
                    </div>
                    <label class="inline-flex cursor-pointer items-center gap-2">
                        <span class="text-xs font-medium text-gray-600" x-text="shippingEnabled ? 'On' : 'Off'"></span>
                        <span class="relative inline-flex h-6 w-11 shrink-0 items-center">
                            <input type="hidden" name="create_shipping_cash_in" :value="shippingEnabled ? '1' : '0'">
                            <input type="checkbox" x-model="shippingEnabled"
                                   class="peer sr-only" data-testid="sell-cash-in-shipping-switch">
                            <span class="absolute inset-0 rounded-full bg-gray-300 peer-checked:bg-blue-600"></span>
                            <span class="absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-5"></span>
                        </span>
                    </label>
                </div>
                <div x-show="shippingEnabled" x-cloak>
                    <label for="sell-cash-in-shipping-amount" class="mb-1 block text-xs font-medium text-gray-700">Ongkir amount (Rp)</label>
                    <input type="number" id="sell-cash-in-shipping-amount" name="shipping_amount" min="0.01" step="any"
                           x-model.number="shippingAmount"
                           :disabled="!shippingEnabled"
                           data-testid="sell-cash-in-shipping-amount"
                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-right text-sm font-mono tabular-nums">
                    @error('shipping_amount')
                        <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                    @enderror
                </div>
                <p x-show="shippingEnabled && amountValid() && shippingValid()" x-cloak class="text-[11px] text-gray-600">
                    Bank total (both cash-ins): <span class="font-medium tabular-nums" x-text="'Rp ' + formatAmountId(bankTotal())"></span>
                </p>
            </div>
            @endif
            @if(! $invoiceOnly && $canCreateFeeAdjust && $canPostSelisih)
            <div class="rounded-lg border border-amber-100 bg-amber-50/50 p-3 space-y-3">
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <p class="text-sm font-medium text-gray-800">Balance selisih (bank fee / potongan)</p>
                        <p class="text-[11px] text-gray-600">Post outstanding gap to expense. Match remaining with fee adjust on to close via Adjust only (no extra invoice cash-in).</p>
                    </div>
                    <label class="inline-flex cursor-pointer items-center gap-2">
                        <span class="text-xs font-medium text-gray-600" x-text="feeAdjustEnabled ? 'On' : 'Off'"></span>
                        <span class="relative inline-flex h-6 w-11 shrink-0 items-center">
                            <input type="hidden" name="create_fee_adjust" :value="feeAdjustEnabled ? '1' : '0'">
                            <input type="checkbox" x-model="feeAdjustEnabled"
                                   @change="onFeeAdjustToggle()"
                                   class="peer sr-only" data-testid="sell-cash-in-fee-adjust-switch">
                            <span class="absolute inset-0 rounded-full bg-gray-300 peer-checked:bg-amber-600"></span>
                            <span class="absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-5"></span>
                        </span>
                    </label>
                </div>
                @include('transactions.partials.sell-cash-in-variance-fields', [
                    'expenseAccounts' => $expenseAccounts,
                    'varianceEntityIsPkp' => $varianceEntityIsPkp,
                ])
                @error('create_fee_adjust')
                    <p class="text-xs text-red-500">{{ $message }}</p>
                @enderror
            </div>
            @endif
        </div>
        <div class="flex flex-wrap items-center justify-end gap-3">
            <p x-show="!canShowCashInSubmit() && !canShowSelisihSubmit()" x-cloak class="mr-auto text-xs text-gray-400" x-text="submitHint()"></p>
            <button type="submit" x-show="canShowCashInSubmit()" x-cloak
                    data-testid="sell-cash-in-submit"
                    class="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500">
                Create Cash In
            </button>
            <button type="button" x-show="canShowSelisihSubmit()" x-cloak
                    @click="submitSelisih($event)"
                    data-testid="sell-selisih-submit"
                    class="rounded-lg bg-amber-700 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-800 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500">
                Post selisih (Adjust)
            </button>
        </div>
    </form>
    @endif
</div>
@once
@push('scripts')
<script>
document.addEventListener('alpine:init', () => {
    Alpine.data('sellCashInPanel', (config) => ({
        enabled: !!config.enabled,
        amount: Number(config.amount || 0),
        sellRemaining: Number(config.sellRemaining || 0),
        accountId: config.accountId || '',
        senderId: config.senderId || '',
        date: config.date || '',
        minDate: config.minDate || '',
        hideDate: !!config.hideDate,
        invoiceOnly: !!config.invoiceOnly,
        shippingEnabled: !!config.shippingEnabled,
        shippingAmount: Number(config.shippingAmount || 0),
        feeAdjustEnabled: !!config.feeAdjustEnabled,
        autoEnable: !!config.autoEnable,
        canCreateCashIn: config.canCreateCashIn !== false,
        canPostSelisih: !!config.canPostSelisih,
        hasLinkedCashIn: !!config.hasLinkedCashIn,
        canCreateFeeAdjust: !!config.canCreateFeeAdjust,
        varianceExpenseId: config.varianceExpenseId || '',
        ppnRate: Number(config.ppnRate || 11),
        pphRate: Number(config.pphRate || 10),
        pkpBankIds: config.pkpBankIds || [],
        varianceEntityIsPkp: !!config.varianceEntityIsPkp,
        tax: { record_ppn: false, record_pph: false, ppn_dpp: null, ppn: null, pph: null, ppn_manual: false },
        dateValid() {
            if (this.hideDate) return true;
            if (!this.date) return false;
            if (this.minDate && this.date < this.minDate) return false;
            return true;
        },
        amountValid() {
            return Number(this.amount) >= 0.01;
        },
        shippingValid() {
            if (!this.shippingEnabled) return true;
            return Number(this.shippingAmount) >= 0.01;
        },
        accountValid() {
            return !!this.accountId;
        },
        senderValid() {
            if (this.invoiceOnly) return !!this.senderId;
            return true;
        },
        formActive() {
            return this.autoEnable || this.enabled;
        },
        unsignedAmount(value) {
            const n = Number(value);
            if (!Number.isFinite(n)) return 0;
            return Math.round(Math.abs(n) * 100) / 100;
        },
        invoiceBankAmount() {
            return this.unsignedAmount(this.amount);
        },
        sellRemainingAmount() {
            return this.unsignedAmount(this.sellRemaining);
        },
        feeAdjustValid() {
            if (!this.feeAdjustEnabled) return true;
            if (!this.varianceExpenseId) return false;
            return this.varianceTaxBase() >= 0.01;
        },
        selisihOnlyClose() {
            if (!this.feeAdjustEnabled) return false;
            const bank = this.invoiceBankAmount();
            const remaining = this.sellRemainingAmount();
            return remaining >= 0.01
                && bank >= remaining - 0.01
                && bank <= remaining + 0.01;
        },
        canSubmit() {
            return this.formActive() && this.dateValid() && this.amountValid() && this.shippingValid()
                && this.accountValid() && this.senderValid() && this.feeAdjustValid();
        },
        canShowCashInSubmit() {
            if (!this.canCreateCashIn) return false;
            if (this.selisihOnlyClose() && this.hasLinkedCashIn) return false;
            return this.canSubmit();
        },
        canShowSelisihSubmit() {
            if (!this.canPostSelisih || !this.formActive()) return false;
            if (!this.dateValid() || !this.accountValid() || !this.senderValid()) return false;
            if (!this.feeAdjustEnabled || !this.feeAdjustValid()) return false;
            if (!this.amountValid()) return false;
            if (this.selisihOnlyClose() && this.hasLinkedCashIn) return true;
            if (this.hasLinkedCashIn && this.varianceTaxBase() >= 0.01 && !this.shippingEnabled) {
                return this.invoiceBankAmount() < this.sellRemainingAmount() - 0.01;
            }
            return false;
        },
        prepareFormFieldsForSubmit(form) {
            const shippingAmount = form.querySelector('[name="shipping_amount"]');
            if (shippingAmount) {
                shippingAmount.disabled = !this.shippingEnabled;
            }
        },
        guardSellCashInSubmit(event) {
            const form = event.target;
            if (this.canShowSelisihSubmit() && !this.canShowCashInSubmit()) {
                this.prepareFormFieldsForSubmit(form);

                return;
            }
            if (!this.canShowCashInSubmit()) {
                event.preventDefault();

                return;
            }
            this.prepareFormFieldsForSubmit(form);
        },
        submitSelisih(event) {
            if (!this.canShowSelisihSubmit()) {
                return;
            }
            const form = event.target.closest('form');
            if (!form) {
                return;
            }
            this.prepareFormFieldsForSubmit(form);
            if (typeof form.requestSubmit === 'function') {
                const proxy = document.createElement('button');
                proxy.type = 'submit';
                proxy.hidden = true;
                form.appendChild(proxy);
                form.requestSubmit(proxy);
                proxy.remove();
            } else {
                form.submit();
            }
        },
        submitHint() {
            if (!this.formActive()) return 'Turn on Cash In to create a payment.';
            if (!this.dateValid()) return 'Choose a valid date.';
            if (!this.amountValid()) return 'Enter the invoice amount (bank received for this sell).';
            if (!this.shippingValid()) return 'Enter the ongkir amount or turn off separate ongkir.';
            if (!this.accountValid()) return 'Select a bank account.';
            if (this.invoiceOnly && !this.senderValid()) return 'Choose who paid.';
            if (this.feeAdjustEnabled && this.varianceTaxBase() < 0.01) {
                return 'Fee adjust needs selisih — enter bank received below remaining, or match remaining to post full gap as Adjust only.';
            }
            if (this.feeAdjustEnabled && !this.varianceExpenseId) return 'Choose an expense ledger for the selisih.';
            return 'Complete the required fields above.';
        },
        bankTotal() {
            let t = Number(this.amount || 0);
            if (this.shippingEnabled) t += Number(this.shippingAmount || 0);
            return Math.round(t * 100) / 100;
        },
        varianceTaxBase() {
            if (!this.feeAdjustEnabled) return 0;
            const bank = this.invoiceBankAmount();
            const remaining = this.sellRemainingAmount();
            if (remaining < 0.01) return 0;
            if (bank >= remaining - 0.01) {
                return bank <= remaining + 0.01 ? remaining : 0;
            }
            return Math.round((remaining - bank) * 100) / 100;
        },
        onAmountChange() {
            if (this.tax.record_ppn && !this.tax.ppn_manual) this.syncTaxFromVariance();
        },
        onBankChange() {
            const id = parseInt(this.accountId, 10);
            this.varianceEntityIsPkp = this.pkpBankIds.includes(id);
            if (!this.varianceEntityIsPkp) {
                this.tax.record_ppn = false;
                this.tax.record_pph = false;
            }
        },
        onFeeAdjustToggle() {
            if (!this.feeAdjustEnabled) {
                this.varianceExpenseId = '';
                this.tax.record_ppn = false;
                this.tax.record_pph = false;
            } else if (!this.tax.ppn_manual) {
                this.syncTaxFromVariance();
            }
        },
        syncTaxFromVariance() {
            if (!this.tax.record_ppn) return;
            const payment = this.varianceTaxBase();
            if (payment < 0.01) {
                this.tax.ppn_dpp = null;
                this.tax.ppn = null;
                this.tax.pph = null;
                return;
            }
            const ppnRate = this.ppnRate / 100;
            const pphRate = this.tax.record_pph ? (this.pphRate / 100) : 0;
            const divisor = 1 + ppnRate - pphRate;
            this.tax.ppn_dpp = Math.round(payment / divisor * 100) / 100;
            this.tax.ppn = Math.round(this.tax.ppn_dpp * ppnRate * 100) / 100;
            this.tax.pph = this.tax.record_pph ? Math.round(this.tax.ppn_dpp * pphRate * 100) / 100 : null;
        },
        onRecordPpnToggle() {
            if (!this.tax.record_ppn) {
                this.tax.record_pph = false;
                this.tax.ppn_dpp = null;
                this.tax.ppn = null;
                this.tax.pph = null;
                this.tax.ppn_manual = false;
                return;
            }
            this.tax.ppn_manual = false;
            this.syncTaxFromVariance();
        },
        onRecordPphToggle() {
            if (!this.tax.record_pph) this.tax.pph = null;
            if (!this.tax.ppn_manual) this.syncTaxFromVariance();
        },
        markPpnManual() { this.tax.ppn_manual = true; },
        formatAmountId(value) {
            return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(Number(value || 0));
        },
    }));
});
</script>
@endpush
@endonce
@endif
