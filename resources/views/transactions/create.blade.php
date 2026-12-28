@extends('layouts.app')

@section('title', 'New ' . ucfirst($type) . ' Transaction')

@push('head-css')
<style>
    #barcode-scanner-video { width: 100%; min-height: 220px; border-radius: 0.5rem; background: #000; object-fit: cover; }
</style>
@endpush

@section('content')
<div class="flex flex-col gap-4 p-4"
     x-data="createTransaction()"
     x-init="init()">

    {{-- Header --}}
    <div class="flex flex-col items-start justify-between gap-4 sm:flex-row sm:items-center">
        <div class="flex items-center gap-3">
            <a href="{{ route('transactions.index') }}" class="flex h-9 w-9 items-center justify-center rounded-lg border border-gray-200 hover:bg-gray-50">
                <svg class="h-4 w-4 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
            </a>
            <div>
                <h2 class="text-2xl font-bold tracking-tight text-gray-900">New {{ ucfirst($type) }} Transaction</h2>
                <p class="mt-0.5 text-sm text-gray-500">Create a new {{ $type }} transaction and add items.</p>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <button type="button" onclick="window.history.back()"
                    class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                Discard
            </button>
            <button type="button" @click="submitForm()"
                    :disabled="submitting || !canSubmit()"
                    class="flex min-w-36 items-center justify-center gap-2 rounded-lg bg-blue-700 px-4 py-2 text-sm font-medium text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500">
                <svg x-show="submitting" class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
                <span>Save Transaction</span>
            </button>
        </div>
    </div>

    {{-- Validation errors — Alpine keeps entries on AJAX 422; Blade covers a full-page redirect --}}
    @if ($errors->any())
    <div class="rounded-lg border border-red-200 bg-red-50 p-3">
        <p class="text-sm font-medium text-red-800">Please fix the following:</p>
        <ul class="mt-1 list-disc pl-5 text-sm text-red-700">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
    @endif
    <div x-show="serverErrors.length" x-cloak class="rounded-lg border border-red-200 bg-red-50 p-3">
        <p class="text-sm font-medium text-red-800">Please fix the following:</p>
        <ul class="mt-1 list-disc pl-5 text-sm text-red-700">
            <template x-for="(e, i) in serverErrors" :key="i"><li x-text="e"></li></template>
        </ul>
    </div>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        {{-- Left column --}}
        <div class="space-y-5 xl:col-span-2">

            {{-- Basic Info --}}
            <div class="rounded-xl border border-gray-200 bg-white shadow-sm">
                <div class="border-b border-gray-100 px-5 py-4">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-gray-900">
                        <svg class="h-4 w-4 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        Basic Info
                    </h3>
                </div>
                <div class="grid grid-cols-1 gap-5 p-5 md:grid-cols-2">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Date <span class="text-red-500">*</span></label>
                        <input type="date" x-model="form.date"
                               min="{{ $min_date ?? '' }}"
                               class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500"
                               :class="{'border-red-500': errors.date}">
                        <p x-show="errors.date" x-text="errors.date" class="mt-1 text-xs text-red-500"></p>
                    </div>
                    @if($type !== 'move')
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Due Date</label>
                        <input type="date" x-model="form.due"
                               class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500">
                    </div>
                    @else
                    <div></div>
                    @endif

                    {{-- Sender combobox --}}
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            {{ $config['sender_label'] }} <span class="text-red-500">*</span>
                        </label>
                        <div x-data="asyncCombobox({
                            endpoint: @js($config['sender_route']),
                            placeholder: 'Select {{ $config['sender_label'] }}...',
                            initial: @js(isset($prefill) ? ($prefill['sender'] ?? null) : null),
                            onSelect: (item) => { form.sender_id = item ? String(item.id) : ''; form.sender = item; syncPpnModeFromContact(); refreshRowPricesForContact(); refreshStocks(); refreshJubelioWarnings(); }
                        })" class="relative">
                            <div class="relative flex h-10 w-full overflow-hidden rounded-lg border focus-within:border-blue-500 focus-within:ring-1 focus-within:ring-blue-500"
                                 :class="errors.sender_id ? 'border-red-500' : 'border-gray-300'">
                                <input type="text"
                                       x-model="query"
                                       @input="handleInput()"
                                       @focus="handleFocus()"
                                       @keydown="handleKeydown($event)"
                                       @keyup="handleKeyup($event)"
                                       :readonly="keyboardNavLock()"
                                       :placeholder="placeholder"
                                       class="flex-1 border-none bg-transparent px-3 py-2 text-sm outline-none placeholder-gray-400"
                                       autocomplete="off">
                                <button type="button" @click="open = !open; if(!items.length) doSearch(query)"
                                        class="flex items-center px-2 text-gray-400">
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
                                        <span x-show="item.balance !== undefined" x-text="' — Rp ' + formatAmountId(item.balance || 0)" class="ml-auto text-xs opacity-60"></span>
                                    </div>
                                </template>
                            </div>
                        </div>
                        <p x-show="errors.sender_id" x-text="errors.sender_id" class="mt-1 text-xs text-red-500"></p>
                    </div>

                    {{-- Receiver combobox --}}
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">
                            {{ $config['receiver_label'] }} <span class="text-red-500">*</span>
                        </label>
                        <div x-data="asyncCombobox({
                            endpoint: @js($config['receiver_route']),
                            placeholder: 'Select {{ $config['receiver_label'] }}...',
                            initial: @js(isset($prefill) ? ($prefill['receiver'] ?? null) : null),
                            onSelect: (item) => { form.receiver_id = item ? String(item.id) : ''; form.receiver = item; syncPpnModeFromContact(); refreshRowPricesForContact(); refreshStocks(); refreshJubelioWarnings(); }
                        })" class="relative">
                            <div class="relative flex h-10 w-full overflow-hidden rounded-lg border focus-within:border-blue-500 focus-within:ring-1 focus-within:ring-blue-500"
                                 :class="errors.receiver_id ? 'border-red-500' : 'border-gray-300'">
                                <input type="text"
                                       x-model="query"
                                       @input="handleInput()"
                                       @focus="handleFocus()"
                                       @keydown="handleKeydown($event)"
                                       @keyup="handleKeyup($event)"
                                       :readonly="keyboardNavLock()"
                                       :placeholder="placeholder"
                                       class="flex-1 border-none bg-transparent px-3 py-2 text-sm outline-none placeholder-gray-400"
                                       autocomplete="off">
                                <button type="button" @click="open = !open; if(!items.length) doSearch(query)"
                                        class="flex items-center px-2 text-gray-400">
                                    <svg x-show="!loading" class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l4-4 4 4m0 6l-4 4-4-4"/></svg>
                                    <svg x-show="loading" class="h-4 w-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>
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
                                        <span x-show="item.balance !== undefined" x-text="' — Rp ' + formatAmountId(item.balance || 0)" class="ml-auto text-xs opacity-60"></span>
                                    </div>
                                </template>
                            </div>
                        </div>
                        <p x-show="errors.receiver_id" x-text="errors.receiver_id" class="mt-1 text-xs text-red-500"></p>
                    </div>
                </div>
            </div>

            {{-- Transaction Details --}}
            <div class="rounded-xl border border-gray-200 bg-white shadow-sm">
                <div class="border-b border-gray-100 px-5 py-4">
                    <h3 class="text-sm font-semibold text-gray-900">Transaction Details</h3>
                </div>
                <div class="grid grid-cols-1 gap-5 p-5 md:grid-cols-2">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Invoice Number</label>
                        <input type="text" x-model="form.invoice" placeholder="INV-202X-XXX"
                               class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500">
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Note</label>
                        <textarea x-model="form.note" rows="2" placeholder="Optional notes..."
                                  class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500 resize-none"></textarea>
                    </div>
                </div>
            </div>

            {{-- Line Items --}}
            @php $isMove = $type === 'move'; @endphp
            <div class="rounded-xl border border-gray-200 bg-white shadow-sm">
                <div class="flex items-center justify-between border-b border-gray-100 px-5 py-4">
                    <h3 class="text-sm font-semibold text-gray-900">🛒 Line Items</h3>
                    <div class="flex flex-wrap gap-2">
                        @if(in_array($type, ['sell', 'move'], true))
                        <button type="button"
                                @click="copyRowsTable()"
                                data-testid="copy-line-items-table"
                                title="Copy line items for Excel"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50">
                            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                            <span x-text="copyFeedback ? 'Copied!' : 'Copy rows'"></span>
                        </button>
                        @endif
                        <label class="flex cursor-pointer items-center gap-1.5 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-600 hover:bg-gray-50">
                            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                            Batch CSV
                            <input type="file" accept=".csv,.txt" class="hidden" @change="uploadCSV($event)">
                        </label>
                        <button type="button" @click="addItemRow(true)"
                                class="flex items-center gap-1.5 rounded-lg bg-blue-700 px-3 py-1.5 text-xs font-medium text-white hover:bg-blue-800">
                            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                            Add Row
                        </button>
                    </div>
                </div>

                {{-- Stock warning --}}
                <div x-show="hasStockWarning()" x-cloak
                     class="mx-5 mt-4 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800">
                    <svg class="mt-0.5 h-4 w-4 flex-shrink-0 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                    <span>One or more items exceed available warehouse stock (shown in red).</span>
                </div>

                <div x-show="errors.items" class="mx-5 mt-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" x-text="errors.items"></div>

                {{-- Barcode lookup feedback --}}
                <div x-show="barcodeError" x-cloak data-testid="barcode-error"
                     class="mx-5 mt-4 flex items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    <span x-text="barcodeError"></span>
                    <button type="button" @click="barcodeError = ''" class="text-amber-600 hover:text-amber-800">✕</button>
                </div>

                {{-- Jubelio item-link warning (informational only; does not block submit) --}}
                <div x-show="hasJubelioUnlinkedWarning()" x-cloak data-testid="jubelio-unlinked-warning"
                     class="mx-5 mt-4 flex items-start justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                    <span x-text="jubelioUnlinkedMessage()"></span>
                    <button type="button" @click="dismissJubelioWarning = true" class="shrink-0 text-amber-600 hover:text-amber-800">✕</button>
                </div>

                <div x-show="hasJubelioStockWarning()" x-cloak data-testid="jubelio-stock-warning"
                     class="mx-5 mt-4 flex items-start gap-2 rounded-lg border border-orange-200 bg-orange-50 px-3 py-2 text-sm text-orange-900">
                    <svg class="mt-0.5 h-4 w-4 flex-shrink-0 text-orange-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
                    <span>Stok Jubelio (available / on order) tidak cukup untuk satu atau lebih baris terhubung — cek baris oranye di bawah (oversell marketplace).</span>
                </div>

                {{-- Batch CSV rows that could not be matched (legacy_code then code) --}}
                <div x-show="hasBatchCsvUnmatched()" x-cloak data-testid="batch-csv-unmatched"
                     class="mx-5 mt-4 rounded-lg border border-amber-300 bg-amber-50 px-3 py-3 text-sm text-amber-950">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0 flex-1">
                            <p class="font-medium" x-text="batchCsvUnmatchedTitle()"></p>
                            <p class="mt-1 text-xs text-amber-800">SKU dicari di legacy_code lalu code. Baris yang tidak cocok tidak ditambahkan ke tabel.</p>
                            <ul class="mt-2 max-h-40 space-y-1 overflow-y-auto font-mono text-xs">
                                <template x-for="row in batchCsvUnmatchedRows()" :key="row.line + '-' + row.code">
                                    <li>
                                        <span class="text-amber-700" x-text="'Baris ' + row.line + ':'"></span>
                                        <span x-text="row.code || '(kosong)'"></span>
                                        <span class="text-amber-800" x-text="' × ' + row.qty"></span>
                                    </li>
                                </template>
                            </ul>
                        </div>
                        <button type="button" @click="dismissBatchCsvReport = true" class="shrink-0 text-amber-700 hover:text-amber-900" title="Sembunyikan">✕</button>
                    </div>
                </div>

                {{-- Table header --}}
                <div class="hidden grid-cols-12 gap-2 border-b bg-gray-50 px-5 py-2.5 text-[10px] font-medium uppercase tracking-wide text-gray-500 sm:grid">
                    <div class="col-span-2">Code / Barcode</div>
                    <div class="col-span-3">Item Name</div>
                    <div class="col-span-1 text-center">Qty</div>
                    @if($isMove)
                    <div class="col-span-1 text-center">From Stock</div>
                    <div class="col-span-1 text-center">To Stock</div>
                    @else
                    <div class="col-span-1 text-center">Whs. Stock</div>
                    @endif
                    @unless($isMove)<div class="col-span-1 text-right">Disc %</div>@endunless
                    <div class="col-span-2 text-right">Price</div>
                    <div class="col-span-1 text-right">Subtotal</div>
                    <div class="col-span-1 text-center">×</div>
                </div>

                {{-- Item rows --}}
                @php
                    $rowInput = 'w-full h-9 min-h-9 box-border rounded border border-gray-200 px-2 py-0 text-base leading-9 focus:border-blue-500 focus:ring-1 focus:ring-blue-500 [-moz-appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none';
                @endphp
                <div class="divide-y divide-gray-100 px-0">
                    <template x-for="(item, idx) in form.items" :key="item.uid">
                        <div class="flex flex-col gap-3 px-5 py-4 hover:bg-gray-50 sm:grid sm:grid-cols-12 sm:items-center sm:gap-2 sm:py-2"
                             :class="(isOverStock(item) || itemInvalid(item)) ? 'bg-red-50' : ''">
                            {{-- Code / barcode --}}
                            <div class="sm:col-span-2">
                                <label class="mb-1 block text-xs font-medium text-gray-500 sm:hidden">Code / Barcode</label>
                                <div class="flex items-center gap-1.5">
                                    <input type="text" x-model="item.code" :id="'code_' + idx"
                                           @keydown="rowKeydown(idx, 'code', $event)"
                                           @keyup="rowKeyup(idx, 'code', $event)"
                                           inputmode="text" enterkeyhint="search"
                                           placeholder="ID / SKU" autocomplete="off"
                                           class="{{ $rowInput }} min-w-0 flex-1 font-mono">
                                    <button type="button"
                                            @click="openBarcodeScanner(idx)"
                                            class="flex h-8 w-9 shrink-0 items-center justify-center rounded border border-emerald-600 bg-emerald-600 text-white hover:bg-emerald-700 sm:hidden"
                                            :aria-label="'Scan barcode for row ' + (idx + 1)"
                                            data-testid="barcode-scan-btn">
                                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" aria-hidden="true">
                                            <path stroke-linecap="round" d="M4 7V5a1 1 0 011-1h2M4 17v2a1 1 0 001 1h2M16 4h2a1 1 0 011 1v2M20 16v2a1 1 0 01-1 1h-2"/>
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M7 8h1M7 12h1M7 16h1M10 8h1M10 12h1M10 16h1M13 8h2M13 12h2M13 16h2M16 8h1M16 12h1M16 16h1"/>
                                        </svg>
                                    </button>
                                </div>
                            </div>
                            {{-- Name autocomplete --}}
                            <div class="relative sm:col-span-3">
                                <label class="mb-1 block text-xs font-medium text-gray-500 sm:hidden">Item Name</label>
                                <input type="text" x-model="item.name" :id="'name_' + idx"
                                       @input="searchItems(idx, $event)" @focus="onNameFocus(idx)"
                                       @pointerdown="onNamePointerDown(idx)"
                                       @keydown="nameKeydown(idx, $event)"
                                       @keyup="nameKeyup(idx, $event)"
                                       :readonly="nameKeyboardNavLock(item)"
                                       @click.away="item.showDropdown = false"
                                       placeholder="Search name or code…" autocomplete="off"
                                       class="{{ $rowInput }}">
                                <div x-show="item.showDropdown && item.results.length" class="combobox-options" x-cloak>
                                    <template x-for="(r, ri) in item.results" :key="r.id">
                                        <div @mousedown.prevent="pickItem(idx, r)" @mouseenter="item.activeIndex = ri"
                                             class="combobox-option" :class="{ 'active': item.activeIndex === ri }">
                                            <span class="mr-2 font-mono text-xs text-gray-400" x-text="r.code"></span>
                                            <span x-text="r.name"></span>
                                        </div>
                                    </template>
                                </div>
                                <p x-show="item.jubelio_unlinked_hint && !item.jubelio_unlinked_in_mixed_cart" x-cloak
                                   class="mt-1 text-[10px] text-gray-600"
                                   data-testid="jubelio-unlinked-row-hint">
                                    SKU belum terhubung ke Jubelio (stok marketplace tidak bisa disinkronkan dari baris ini).
                                </p>
                                <p x-show="item.jubelio_unlinked_in_mixed_cart" x-cloak
                                   class="mt-1 text-[10px] font-medium text-amber-700"
                                   data-testid="jubelio-unlinked-mixed-row-hint">
                                    Belum terhubung ke Jubelio — baris ini tidak bisa disinkronkan ke Jubelio.
                                </p>
                                <p x-show="jubelioStockInfoLoading(item)" x-cloak
                                   class="mt-1 text-[10px] text-gray-500"
                                   data-testid="jubelio-stock-info-loading">
                                    Memuat stok Jubelio…
                                </p>
                                <p x-show="jubelioStockInfoLine(item)" x-cloak
                                   class="mt-1 text-[10px] text-gray-600"
                                   data-testid="jubelio-stock-info"
                                   x-text="jubelioStockInfoLine(item)"></p>
                                <p x-show="item.jubelio_stock_warning" x-cloak
                                   class="mt-1 text-[10px] font-medium text-orange-800"
                                   data-testid="jubelio-stock-row-hint"
                                   x-text="item.jubelio_stock_warning"></p>
                            </div>
                            {{-- Qty --}}
                            <div class="sm:col-span-1">
                                <label class="mb-1 block text-xs font-medium text-gray-500 sm:hidden">Qty</label>
                                <input type="number" x-model.number="item.quantity" :id="'qty_' + idx"
                                       @input="recalcItem(idx)"
                                       @keydown="rowKeydown(idx, 'qty', $event)"
                                       @keyup="rowKeyup(idx, 'qty', $event)"
                                       enterkeyhint="next"
                                       min="1" :step="qtyStep(item)"
                                       class="{{ $rowInput }} text-center"
                                       :class="(isOverStock(item) || !quantityValid(item)) ? 'border-red-400 text-red-700' : ''">
                            </div>
                            {{-- Warehouse stock (read-only) — move shows sender + receiver --}}
                            @if($isMove)
                            <div class="flex items-center justify-between sm:col-span-1 sm:block sm:text-center">
                                <span class="text-xs font-medium text-gray-500 sm:hidden">From Stock</span>
                                <span class="text-base tabular-nums"
                                      :class="isOverStock(item) ? 'font-semibold text-red-500' : 'text-gray-400'"
                                      data-testid="move-from-stock">
                                    <span x-show="!item.item_id" x-cloak>—</span>
                                    <span x-show="item.item_id && !rowTracksInventory(item)" x-cloak>∞</span>
                                    <span x-show="item.item_id && rowTracksInventory(item)" x-cloak
                                          x-text="formatNumberId(item.warehouse_stock ?? 0)"></span>
                                </span>
                            </div>
                            <div class="flex items-center justify-between sm:col-span-1 sm:block sm:text-center">
                                <span class="text-xs font-medium text-gray-500 sm:hidden">To Stock</span>
                                <span class="text-base tabular-nums text-gray-400"
                                      data-testid="move-to-stock">
                                    <span x-show="!item.item_id" x-cloak>—</span>
                                    <span x-show="item.item_id && !rowTracksInventory(item)" x-cloak>∞</span>
                                    <span x-show="item.item_id && rowTracksInventory(item)" x-cloak
                                          x-text="formatNumberId(item.receiver_warehouse_stock ?? 0)"></span>
                                </span>
                            </div>
                            @else
                            <div class="flex items-center justify-between sm:col-span-1 sm:block sm:text-center">
                                <span class="text-xs font-medium text-gray-500 sm:hidden">Whs. Stock</span>
                                <span class="text-base tabular-nums"
                                      :class="isOverStock(item) ? 'font-semibold text-red-500' : 'text-gray-400'">
                                    <span x-show="!item.item_id" x-cloak>—</span>
                                    <span x-show="item.item_id && !rowTracksInventory(item)" x-cloak>∞</span>
                                    <span x-show="item.item_id && rowTracksInventory(item)" x-cloak
                                          x-text="formatNumberId(item.warehouse_stock ?? 0)"></span>
                                </span>
                            </div>
                            @endif
                            {{-- Discount % --}}
                            @unless($isMove)
                            <div class="sm:col-span-1">
                                <label class="mb-1 block text-xs font-medium text-gray-500 sm:hidden">Disc %</label>
                                <input type="number" x-model.number="item.discount" :id="'disc_' + idx"
                                       @input="recalcItem(idx)"
                                       @keydown="rowKeydown(idx, 'disc', $event)"
                                       @keyup="rowKeyup(idx, 'disc', $event)"
                                       enterkeyhint="next"
                                       min="0" max="100" step="0.01"
                                       class="{{ $rowInput }} text-right">
                            </div>
                            @endunless
                            {{-- Price --}}
                            <div class="sm:col-span-2">
                                <label class="mb-1 block text-xs font-medium text-gray-500 sm:hidden">Price</label>
                                <input type="number" x-model.number="item.price" :id="'price_' + idx"
                                       @unless($isMove) @input="recalcItem(idx)" @endunless
                                       @keydown="rowKeydown(idx, 'price', $event)"
                                       @keyup="rowKeyup(idx, 'price', $event)"
                                       enterkeyhint="next"
                                       min="0" step="0.01"
                                       @if($isMove) readonly tabindex="-1" @endif
                                       class="{{ $rowInput }} @if($isMove) cursor-default bg-gray-50 text-gray-600 @endif">
                            </div>
                            {{-- Subtotal --}}
                            <div class="flex items-center justify-between sm:col-span-1 sm:block sm:text-right">
                                <span class="text-xs font-medium text-gray-500 sm:hidden">Subtotal</span>
                                <span class="font-medium tabular-nums" x-text="formatAmountId(item.subtotal || 0)"></span>
                            </div>
                            {{-- Remove --}}
                            <div class="sm:col-span-1 sm:text-center">
                                <button type="button" @click="removeItem(idx)"
                                        class="inline-flex h-9 w-full items-center justify-center gap-1.5 rounded border border-red-200 text-red-600 hover:bg-red-50 sm:w-9 sm:border-0 sm:text-gray-400">
                                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                    <span class="sm:hidden">Remove</span>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>

                @if(in_array($type, ['sell', 'move'], true))
                <table x-ref="lineItemsTable" class="sr-only" aria-hidden="true">
                    <thead>
                        <tr>
                            <th data-copy-col="code">Code / Barcode</th>
                            <th data-copy-col="name">Item Name</th>
                            <th data-copy-col="qty">Qty</th>
                            @unless($isMove)
                            <th data-copy-col="disc">Disc %</th>
                            @endunless
                            <th data-copy-col="price">Price</th>
                            <th data-copy-col="subtotal">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="item in lineItemsCopyRows()" :key="'copy-' + item.uid">
                            <tr>
                                <td data-copy-col="code" :data-copy-value="String(item.code || '')" x-text="item.code || ''"></td>
                                <td data-copy-col="name" :data-copy-value="String(item.name || '')" x-text="item.name || ''"></td>
                                <td data-copy-col="qty" :data-copy-value="formatCopyNumber(item.quantity)" x-text="item.quantity ?? ''"></td>
                                @unless($isMove)
                                <td data-copy-col="disc" :data-copy-value="formatCopyNumber(item.discount)" x-text="item.discount ?? ''"></td>
                                @endunless
                                <td data-copy-col="price" :data-copy-value="formatCopyNumber(item.price)" x-text="item.price ?? ''"></td>
                                <td data-copy-col="subtotal" :data-copy-value="formatCopyNumber(item.subtotal)" x-text="item.subtotal ?? ''"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
                @endif
            </div>
        </div>

        {{-- Right column: Summary --}}
        <div class="space-y-5">
            <div class="sticky top-20 rounded-xl border border-gray-200 bg-white shadow-sm">
                <div class="border-b border-gray-100 px-5 py-4">
                    <h3 class="text-sm font-semibold text-gray-900">Summary</h3>
                </div>
                <div class="space-y-3 p-5">
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-500">Total Qty</span>
                        <span class="font-medium tabular-nums" x-text="form.total_quantity.toLocaleString()"></span>
                    </div>
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-500">Total before Disc</span>
                        <span class="tabular-nums" x-text="'Rp ' + formatAmountId(form.gross_total)"></span>
                    </div>
                    @if($type !== 'move')
                    <div class="flex items-center justify-between text-sm">
                        <label class="text-gray-500">Discount %</label>
                        <input type="number" x-model.number="form.discount_percent" @input="recalcTotals()"
                               min="0" max="100" step="0.01"
                               class="w-20 rounded border border-gray-200 px-2 py-1 text-right text-sm focus:border-blue-500">
                    </div>
                    <div class="flex items-center justify-between text-sm">
                        <label class="text-gray-500">Adjustment</label>
                        <input type="number" x-model.number="form.adjustment" @input="recalcTotals()"
                               step="any"
                               class="w-24 rounded border border-gray-200 px-2 py-1 text-right text-sm focus:border-blue-500">
                    </div>
                    @endif
                    @if($type !== 'move')
                    <div class="flex items-center justify-between text-sm" data-testid="ppn-mode-switch">
                        <div>
                            <span class="text-gray-500">PPN mode</span>
                            <p class="text-[11px] text-gray-400" x-text="form.ppn_included ? 'Prices include PPN' : 'PPN added on top'"></p>
                        </div>
                        <label class="inline-flex cursor-pointer items-center gap-2">
                            <span class="text-xs font-medium text-gray-600" x-text="form.ppn_included ? 'Included' : 'Excluded'"></span>
                            <span class="relative inline-flex h-6 w-11 shrink-0 items-center">
                                <input type="checkbox" x-model="form.ppn_included" @change="recalcTotals()"
                                       class="peer sr-only">
                                <span class="absolute inset-0 rounded-full bg-gray-300 peer-checked:bg-blue-600"></span>
                                <span class="absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-5"></span>
                            </span>
                        </label>
                    </div>
                    @endif
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-500">Total before PPN</span>
                        <span class="tabular-nums" x-text="'Rp ' + formatAmountId(form.total_before_ppn)"></span>
                    </div>
                    <div class="flex justify-between text-sm" x-show="form.ppn_amount > 0">
                        <span class="text-gray-500">PPN ({{ $ppn_rate }}%)</span>
                        <span class="tabular-nums" x-text="'Rp ' + formatAmountId(form.ppn_amount)"></span>
                    </div>
                    <div class="border-t border-gray-100 pt-3 flex justify-between">
                        <span class="font-bold text-gray-900">Grand Total</span>
                        <span class="text-lg font-bold tabular-nums text-blue-700" x-text="'Rp ' + formatAmountId(form.grand_total)"></span>
                    </div>
                    @if($type === 'sell' && ($sellCashIn['can_create'] ?? false))
                    <div class="mt-4 rounded-lg border border-gray-100 bg-gray-50 p-3" data-testid="sell-cash-in-card">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <div class="text-sm font-medium text-gray-900">Cash In</div>
                                <p class="text-xs text-gray-500">Same invoice as this sell. Split ongkir or post bank-fee selisih as Adjust.</p>
                            </div>
                            <label class="inline-flex cursor-pointer items-center gap-2">
                                <span class="text-xs font-medium text-gray-600" x-text="form.cash_in_enabled ? 'On' : 'Off'">Off</span>
                                <span class="relative inline-flex h-6 w-11 shrink-0 items-center">
                                    <input type="checkbox" x-model="form.cash_in_enabled" @change="onCashInToggle()"
                                           data-testid="sell-cash-in-switch"
                                           class="peer sr-only">
                                    <span class="absolute inset-0 rounded-full bg-gray-300 peer-checked:bg-blue-600"></span>
                                    <span class="absolute left-0.5 h-5 w-5 rounded-full bg-white shadow transition peer-checked:translate-x-5"></span>
                                </span>
                            </label>
                        </div>
                        <div x-show="form.cash_in_enabled" x-cloak class="mt-3 space-y-3">
                            <div>
                                <label for="create-cash-in-date" class="mb-1 block text-xs font-medium text-gray-700">Date</label>
                                <input type="date" id="create-cash-in-date" x-model="form.cash_in_date"
                                       min="{{ $sellCashIn['min_date'] ?? '' }}"
                                       data-testid="sell-cash-in-date"
                                       class="w-full rounded-lg border px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500"
                                       :class="!cashInDateValid() ? 'border-red-400 bg-red-50' : 'border-gray-300'">
                            </div>
                            <div>
                                <label for="create-cash-in-amount" class="mb-1 block text-xs font-medium text-gray-700">Invoice amount (Rp)</label>
                                <input type="number" id="create-cash-in-amount" min="0.01" step="any"
                                       x-model.number="form.cash_in_amount"
                                       @input="cashInAmountManual = true; onCashInAmountInput()"
                                       data-testid="sell-cash-in-amount"
                                       class="w-full rounded-lg border px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500"
                                       :class="!cashInAmountValid() ? 'border-red-400 bg-red-50' : 'border-gray-300'">
                            </div>
                            <div>
                                <label for="create-cash-in-bank" class="mb-1 block text-xs font-medium text-gray-700">Bank</label>
                                <select id="create-cash-in-bank" x-model="form.cash_in_account_id"
                                        @change="onCashInBankChange()"
                                        data-testid="sell-cash-in-bank"
                                        class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500">
                                    <option value="">Select bank account…</option>
                                    @foreach($sellCashIn['banks'] as $bank)
                                    <option value="{{ $bank->id }}">{{ $bank->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="rounded-lg border border-gray-200 bg-white/80 p-3 space-y-3">
                                <div class="flex items-center justify-between gap-3">
                                    <div>
                                        <p class="text-xs font-medium text-gray-800">Separate ongkir cash-in</p>
                                    </div>
                                    <label class="inline-flex cursor-pointer items-center gap-2">
                                        <span class="text-xs text-gray-600" x-text="form.cash_in_shipping_enabled ? 'On' : 'Off'"></span>
                                        <span class="relative inline-flex h-5 w-9 shrink-0 items-center">
                                            <input type="checkbox" x-model="form.cash_in_shipping_enabled"
                                                   data-testid="sell-cash-in-shipping-switch"
                                                   class="peer sr-only">
                                            <span class="absolute inset-0 rounded-full bg-gray-300 peer-checked:bg-blue-600"></span>
                                            <span class="absolute left-0.5 h-4 w-4 rounded-full bg-white shadow transition peer-checked:translate-x-4"></span>
                                        </span>
                                    </label>
                                </div>
                                <div x-show="form.cash_in_shipping_enabled" x-cloak>
                                    <label for="create-cash-in-shipping-amount" class="mb-1 block text-xs font-medium text-gray-700">Ongkir amount (Rp)</label>
                                    <input type="number" id="create-cash-in-shipping-amount" min="0.01" step="any"
                                           x-model.number="form.cash_in_shipping_amount"
                                           data-testid="sell-cash-in-shipping-amount"
                                           class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                </div>
                                <p x-show="form.cash_in_shipping_enabled && cashInAmountValid() && cashInShippingValid()" x-cloak
                                   class="text-[10px] text-gray-600">
                                    Bank total: <span class="font-medium tabular-nums" x-text="'Rp ' + formatAmountId(cashInBankTotal())"></span>
                                </p>
                            </div>
                            @if($sellCashIn['can_create_fee_adjust'] ?? false)
                            <div class="rounded-lg border border-amber-100 bg-amber-50/50 p-3 space-y-3">
                                <div class="flex items-center justify-between gap-3">
                                    <div>
                                        <p class="text-xs font-medium text-gray-800">Balance selisih (bank fee)</p>
                                    </div>
                                    <label class="inline-flex cursor-pointer items-center gap-2">
                                        <span class="text-xs text-gray-600" x-text="form.cash_in_fee_adjust_enabled ? 'On' : 'Off'"></span>
                                        <span class="relative inline-flex h-5 w-9 shrink-0 items-center">
                                            <input type="checkbox" x-model="form.cash_in_fee_adjust_enabled"
                                                   @change="onCashInFeeAdjustToggle()"
                                                   data-testid="sell-cash-in-fee-adjust-switch"
                                                   class="peer sr-only">
                                            <span class="absolute inset-0 rounded-full bg-gray-300 peer-checked:bg-amber-600"></span>
                                            <span class="absolute left-0.5 h-4 w-4 rounded-full bg-white shadow transition peer-checked:translate-x-4"></span>
                                        </span>
                                    </label>
                                </div>
                                <div x-show="form.cash_in_fee_adjust_enabled" x-cloak class="space-y-2">
                                    <div>
                                        <label for="create-cash-in-variance" class="mb-1 block text-xs text-gray-600">Expense ledger</label>
                                        <select id="create-cash-in-variance" x-model="form.cash_in_variance_expense_id"
                                                @change="syncCashInVarianceTax()"
                                                data-testid="sell-cash-in-variance-expense"
                                                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                            <option value="">Select expense account…</option>
                                            @foreach(($sellCashIn['expense_accounts'] ?? []) as $account)
                                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                                            @endforeach
                                        </select>
                                        <p x-show="cashInVarianceTaxBase() >= 0.01" x-cloak class="mt-1 text-[10px] text-amber-800">
                                            Selisih: <span class="font-medium tabular-nums" x-text="'Rp ' + formatAmountId(cashInVarianceTaxBase())"></span>
                                        </p>
                                    </div>
                                    <div class="rounded-lg border border-dashed border-gray-200 bg-white/80 px-3 py-2"
                                         x-show="cashInVarianceEntityIsPkp && cashInVarianceTaxBase() >= 0.01" x-cloak>
                                        <label class="inline-flex items-center gap-2 text-xs font-medium text-gray-700">
                                            <input type="checkbox" x-model.boolean="cashInVarianceTax.record_ppn"
                                                   @change="onCashInVarianceRecordPpnToggle()"
                                                   class="rounded border-gray-300 text-blue-600"
                                                   data-testid="sell-cash-in-variance-record-ppn">
                                            Record PPN masukan (selisih)
                                        </label>
                                    </div>
                                </div>
                            </div>
                            @endif
                        </div>
                    </div>
                    @endif
                </div>
                <div class="border-t border-gray-100 p-5">
                    <p x-show="jubelioUnlinkedSubmitBlocked()" x-cloak
                       data-testid="jubelio-unlinked-submit-block"
                       class="mb-2 text-center text-xs text-amber-800">
                        Satu atau lebih baris belum terhubung ke Jubelio — simpan dinonaktifkan. Hubungkan SKU di Item Links, atau minta izin <span class="font-mono text-[10px]">transactions-submit-jubelio-unlinked</span>.
                    </p>
                    <p x-show="!canSubmit() && !jubelioUnlinkedSubmitBlocked()" x-cloak class="mb-2 text-center text-xs text-gray-400">
                        Choose sender, receiver, a valid date, and at least one complete item to save.
                    </p>
                    <button type="button" @click="submitForm()" :disabled="submitting || !canSubmit()"
                            class="w-full rounded-lg bg-blue-700 py-2.5 text-sm font-semibold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:bg-gray-300 disabled:text-gray-500">
                        <span x-show="!submitting">Save {{ ucfirst($type) }} Transaction</span>
                        <span x-show="submitting">Saving…</span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- Hidden real form (submitted programmatically) --}}
    <form id="tx-form" method="POST" action="{{ route('transactions.store') }}" style="display:none">
        @csrf
    </form>

    {{-- Mobile barcode scanner modal --}}
    <div x-show="scannerOpen" x-cloak
         class="fixed inset-0 z-[70] flex items-end justify-center bg-black/60 p-0 sm:items-center sm:p-4"
         @keydown.escape.window="closeBarcodeScanner()"
         data-testid="barcode-scanner-modal">
        <div class="w-full max-w-md overflow-hidden rounded-t-2xl bg-white shadow-xl sm:rounded-2xl"
             @click.outside="closeBarcodeScanner()">
            <div class="flex items-center justify-between border-b border-gray-100 px-4 py-3">
                <h3 class="text-sm font-semibold text-gray-900">Scan Barcode</h3>
                <button type="button" @click="closeBarcodeScanner()"
                        class="rounded-lg p-1.5 text-gray-500 hover:bg-gray-100 hover:text-gray-700"
                        aria-label="Close scanner">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="space-y-3 p-4">
                <div x-show="scannerCameras.length > 1" class="flex items-center gap-2">
                    <label for="barcode-camera-select" class="shrink-0 text-xs font-medium text-gray-500">Camera</label>
                    <select id="barcode-camera-select" x-model="scannerCameraId" @change="restartBarcodeScanner()"
                            class="h-9 min-w-0 flex-1 rounded border border-gray-200 px-2 text-sm">
                        <template x-for="cam in scannerCameras" :key="cam.id">
                            <option :value="cam.id" x-text="cam.label || ('Camera ' + (scannerCameras.indexOf(cam) + 1))"></option>
                        </template>
                    </select>
                </div>
                <div class="relative overflow-hidden rounded-lg bg-black">
                    <video id="barcode-scanner-video" playsinline muted autoplay class="min-h-[220px] w-full"></video>
                    <div x-show="scannerLoading" class="absolute inset-0 flex items-center justify-center bg-black/40 text-sm text-white">
                        Opening camera…
                    </div>
                </div>
                <p x-show="scannerError" x-cloak class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700" x-text="scannerError"></p>
                <p class="text-xs text-gray-500">Point the rear camera at a barcode. The code field will fill automatically.</p>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
const _PPNRate = {{ $ppn_rate }};
const _TxType  = '{{ $type }}';
const _MinDate = '{{ $min_date ?? '' }}';
const _PriceSource = @json($config['price_source'] ?? 'price');
const _AddrbookTypeReseller = @json(\App\Models\Addrbook::TYPE_RESELLER);
const _Prefill = @json($prefill ?? null);
const _ItemLookupUrl = @json(route('transactions.item-by-id', ['type' => $type]));
const _ItemLookupByCodeUrl = @json(route('transactions.item-by-code', ['type' => $type]));
const _JubelioSync = @json($jubelio_sync ?? ['synced_warehouse_ids' => []]);
const _JubelioActive = @js((bool) ($jubelio_active ?? false));
const _JubelioStockPreviewUrl = @json(route('transactions.jubelio-stock-preview', ['type' => $type]));
const _CanSubmitJubelioUnlinked = @js((bool) ($can_submit_jubelio_unlinked ?? false));
const _AfterQtyField = @js($isMove ? null : 'disc');
const _BarcodeScannerLibUrl = 'https://cdn.jsdelivr.net/npm/@zxing/browser@0.1.5/umd/zxing-browser.min.js';
const _CanSellCashIn = @js((bool) ($type === 'sell' && ($sellCashIn['can_create'] ?? false)));
const _CashInDefaultAccount = @js($sellCashIn['default_account'] ?? null);
const _CashInDefaultDate = @js($sellCashIn['default_date'] ?? null);
const _CashInMinDate = @js($sellCashIn['min_date'] ?? '');
const _CashInPkpBankIds = @js($type === 'sell' ? ($sellCashIn['pkp_bank_ids'] ?? []) : []);
const _CashInPpnRate = @js($type === 'sell' ? (float) ($sellCashIn['ppn_rate'] ?? 11) : 11);
const _CashInPphRate = @js($type === 'sell' ? (float) ($sellCashIn['pph_rate'] ?? 10) : 10);
const _SystemPpnIncludedDefault = @js((bool) ($ppn_included_system_default ?? true));

function isFrontCameraLabel(label) {
    return /front|user|selfie|facetime|true.?depth|mirror/i.test(String(label || ''));
}

function filterBackCameras(cameras) {
    const list = Array.isArray(cameras) ? cameras : [];
    const back = list.filter(c => !isFrontCameraLabel(c.label));
    return back.length ? back : list;
}

function formatCopyNumber(value) {
    const n = Number(value);
    if (!Number.isFinite(n)) {
        return '0';
    }

    let formatted = n.toFixed(2);
    if (formatted.includes('.')) {
        formatted = formatted.replace(/0+$/, '').replace(/\.$/, '');
    }

    return formatted;
}

async function loadBarcodeScannerLib() {
    if (window.ZXingBrowser) return;
    await new Promise((resolve, reject) => {
        const existing = document.querySelector('script[data-barcode-scanner-lib]');
        if (existing) {
            existing.addEventListener('load', () => resolve(), { once: true });
            existing.addEventListener('error', () => reject(new Error('Failed to load barcode scanner.')), { once: true });
            return;
        }
        const script = document.createElement('script');
        script.src = _BarcodeScannerLibUrl;
        script.async = true;
        script.dataset.barcodeScannerLib = '1';
        script.onload = () => resolve();
        script.onerror = () => reject(new Error('Failed to load barcode scanner.'));
        document.head.appendChild(script);
    });
}

function createTransaction() {
    const today = new Date().toISOString().split('T')[0];
    const startDate = (_MinDate && today < _MinDate) ? _MinDate : today;
    return {
        ...submitGuardFields(),
        errors: {},
        serverErrors: [],
        barcodeError: '',
        dismissJubelioWarning: false,
        jubelioStockFetchFailed: false,
        jubelioStockLoading: false,
        _jubelioStockTimer: null,
        batchCsvReport: null,
        dismissBatchCsvReport: false,
        copyFeedback: false,
        copyFeedbackTimer: null,
        scannerOpen: false,
        scannerIdx: null,
        scannerLoading: false,
        scannerError: '',
        scannerCameraId: '',
        scannerCameras: [],
        _scannerReader: null,
        _scannerControls: null,
        _scannerHandled: false,
        _initialized: false,
        _barcodeFillIdx: null,
        _rowKeyHandled: false,
        _lastScan: { idx: -1, code: '', at: 0 },
        form: {
            date: startDate,
            due: '',
            type: _TxType,
            sender_id: '',
            sender: null,
            receiver_id: '',
            receiver: null,
            invoice: '',
            note: '',
            items: [],
            discount_percent: 0,
            adjustment: 0,
            total_quantity: 0,
            gross_total: 0,
            total_before_discount: 0,
            total_before_ppn: 0,
            ppn_amount: 0,
            grand_total: 0,
            cash_in_enabled: false,
            cash_in_amount: null,
            cash_in_account_id: '',
            cash_in_date: _CashInDefaultDate || startDate,
            cash_in_shipping_enabled: false,
            cash_in_shipping_amount: null,
            cash_in_fee_adjust_enabled: false,
            cash_in_variance_expense_id: '',
            ppn_included: _SystemPpnIncludedDefault,
        },
        cashInAmountManual: false,
        cashInVarianceEntityIsPkp: _CashInPkpBankIds.includes(Number(_CashInDefaultAccount?.id || 0)),
        cashInVarianceTax: { record_ppn: false, record_pph: false, ppn_manual: false },

        init() {
            if (this._initialized) return;
            this._initialized = true;

            if (_CanSellCashIn && _CashInDefaultAccount) {
                this.form.cash_in_account_id = String(_CashInDefaultAccount.id);
            }

            if (_Prefill) {
                this.form.sender_id = String(_Prefill.sender_id || '');
                this.form.sender = _Prefill.sender || null;
                this.form.receiver_id = String(_Prefill.receiver_id || '');
                this.form.receiver = _Prefill.receiver || null;
                if (_Prefill.invoice) this.form.invoice = _Prefill.invoice;
                if (_Prefill.date) this.form.date = _Prefill.date;
                if (_Prefill.note) this.form.note = _Prefill.note;
                if (_Prefill.discount_percent != null) this.form.discount_percent = Number(_Prefill.discount_percent);
                if (_Prefill.adjustment != null) this.form.adjustment = Number(_Prefill.adjustment);
                this.form.items = [];
                (_Prefill.items || []).forEach(ci => {
                    const row = this.newItemRow();
                    row.item_id = String(ci.item_id ?? ci.id ?? '');
                    row.code = ci.code || '';
                    row.name = ci.name || '';
                    row.quantity = Number(ci.quantity || 1);
                    this.storeCatalogPricesOnRow(row, ci);
                    row.price = this.resolveRowPrice(ci, { preferLinePrice: _TxType !== 'move' });
                    this.applyMoveCatalogPrice(row);
                    const gross = Number(row.quantity || 0) * Number(row.price || 0);
                    row.discount = gross > 0 ? (Number(ci.discount || 0) / gross) * 100 : 0;
                    row.warehouse_item = this.warehouseItemsFrom(ci);
                    row.warehouse_stock = this.stockFor(row) || Number(ci.warehouse_stock || 0);
                    if (ci.track_inventory !== undefined && ci.track_inventory !== null) {
                        row.track_inventory = this.coerceTrackInventory(ci.track_inventory);
                    }
                    if (ci.allow_decimal_quantity !== undefined) {
                        row.allow_decimal_quantity = !!ci.allow_decimal_quantity;
                    }
                    row.note = ci.note || '';
                    row.subtotal = gross - (gross * row.discount / 100);
                    row.jubelio_item_id = Number(ci.jubelio_item_id ?? 0);
                    this.form.items.push(row);
                });
                if (_TxType === 'move') {
                    this.consolidateMoveDuplicateRows();
                }
                this.refreshJubelioWarnings();
                this.recalcTotals();
            }

            this.syncPpnModeFromContact();

            if (this.form.items.length === 0) {
                this.addItemRow(false);
            }
            // The warehouse side can change after items are added → refresh their stock.
            this.$watch('form.sender_id', () => { this.refreshStocks(); this.refreshJubelioWarnings(); });
            this.$watch('form.receiver_id', () => { this.refreshStocks(); this.refreshJubelioWarnings(); });
            this.refreshStocks();
            this.refreshJubelioWarnings();
            // PPN is optional: item forms follow the counterparty ppn flag; cash/tax
            // reporting is gated by the bank's PKP reporting entity. Never assume 11%.
            this.$watch('form.sender', () => this.recalcTotals());
            this.$watch('form.receiver', () => this.recalcTotals());
            this.$watch('form.grand_total', () => this.syncCashInAmountFromTotal());
        },

        // Warehouse whose on-hand stock is relevant: receiver for buy/return, sender otherwise.
        warehouseId() {
            return (_TxType === 'buy' || _TxType === 'return') ? this.form.receiver_id : this.form.sender_id;
        },

        taxContact() {
            if (_TxType === 'buy' || _TxType === 'return') {
                return this.form.sender;
            }
            if (_TxType === 'sell' || _TxType === 'return-supplier') {
                return this.form.receiver;
            }

            return null;
        },

        resolvePpnIncludedFromContact(contact) {
            if (!contact || contact.ppn_included === undefined || contact.ppn_included === null) {
                return _SystemPpnIncludedDefault;
            }

            return !!contact.ppn_included;
        },

        syncPpnModeFromContact() {
            this.form.ppn_included = this.resolvePpnIncludedFromContact(this.taxContact());
            this.recalcTotals();
        },

        isResellerSale() {
            return _TxType === 'sell' && Number(this.form.receiver?.type) === Number(_AddrbookTypeReseller);
        },

        storeCatalogPricesOnRow(row, source) {
            row._catalog_price = Number(source?.price ?? 0);
            row._reseller_sell_price = Number(source?.reseller_sell_price ?? 0);
        },

        refreshRowPricesForContact() {
            if (_TxType !== 'sell') {
                return;
            }

            this.form.items.forEach(row => {
                if (!row.item_id) {
                    return;
                }

                if (this.isResellerSale() && row._reseller_sell_price > 0) {
                    row.price = row._reseller_sell_price;
                } else if (row._catalog_price > 0) {
                    row.price = row._catalog_price;
                }
            });
            this.recalcTotals();
        },

        splitPpnFromGross(gross) {
            const rate = _PPNRate / 100;
            const divisor = 1 + rate;
            const dpp = Math.round((gross / divisor) * 100) / 100;
            const ppn = Math.round(dpp * rate * 100) / 100;

            return { dpp, ppn };
        },

        // Laravel JSON uses warehouse_items; item-by-id uses warehouse_item.
        warehouseItemsFrom(source) {
            const raw = source?.warehouse_item || source?.warehouseItems || source?.warehouse_items || [];
            return Array.isArray(raw) ? raw : [];
        },

        // ---- validation (enable/disable submit, highlight rows) ----
        dateValid() {
            if (!this.form.date) return false;
            if (_MinDate && this.form.date < _MinDate) return false;
            return true;
        },
        senderValid() { return !!this.form.sender_id; },
        receiverValid() { return !!this.form.receiver_id; },
        itemStarted(i) { return !!(i.item_id || i.name || i.code); },
        priceIsSet(value) {
            return value !== null && value !== '' && value !== undefined && ! Number.isNaN(Number(value));
        },
        // sell/return → items.price; buy/return-supplier → items.cost (via _PriceSource).
        // Sell to reseller → reseller_sell_price (SKU, then group, then price).
        // Empty rows stay empty until an item is picked; return/CSV prefills may carry line price.
        resolveRowPrice(source, { preferLinePrice = false } = {}) {
            if (! source) {
                return null;
            }

            // Batch CSV sets csv_price; only then is source.price the spreadsheet unit price (not catalog sell).
            if (preferLinePrice && source.csv_price !== undefined && source.csv_price !== null) {
                const linePrice = Number(source.price);
                if (! Number.isNaN(linePrice)) {
                    return linePrice;
                }
            }

            if (this.isResellerSale()) {
                const resellerPrice = Number(source.reseller_sell_price ?? 0);
                if (! Number.isNaN(resellerPrice) && resellerPrice > 0) {
                    return resellerPrice;
                }
            }

            const raw = source[_PriceSource];
            if (raw === null || raw === undefined || raw === '') {
                return null;
            }

            const amount = Number(raw);

            return Number.isNaN(amount) ? null : amount;
        },
        coerceTrackInventory(value) {
            return value !== false && value !== 0 && value !== '0';
        },
        rowTracksInventory(row) {
            return this.coerceTrackInventory(row.track_inventory);
        },
        qtyStep(row) {
            return row.allow_decimal_quantity ? 0.01 : 1;
        },
        quantityValid(row) {
            if (!row.item_id) return true;
            const q = Number(row.quantity);
            if (Number.isNaN(q) || q < 1) return false;
            if (!row.allow_decimal_quantity) {
                return Math.abs(q - Math.round(q)) < 0.00001;
            }
            return Math.abs(q - Math.round(q * 100) / 100) < 0.00001;
        },
        itemValid(i) {
            return !!i.item_id && this.quantityValid(i) && this.priceIsSet(i.price) && Number(i.price) >= 0;
        },
        itemInvalid(i) { return this.itemStarted(i) && !this.itemValid(i); },
        validItems() { return this.form.items.filter(i => this.itemValid(i)); },

        lineItemsCopyRows() {
            return this.form.items.filter((row) => {
                return row.item_id
                    || String(row.code || '').trim() !== ''
                    || String(row.name || '').trim() !== '';
            });
        },

        showCopyFeedback() {
            this.copyFeedback = true;
            clearTimeout(this.copyFeedbackTimer);
            this.copyFeedbackTimer = setTimeout(() => {
                this.copyFeedback = false;
            }, 2000);
        },

        isCopyColumnVisible(col) {
            if (col === 'disc' && _TxType === 'move') {
                return false;
            }

            return true;
        },

        async copyRowsTable() {
            if (await ariaCopyTable(this.$refs.lineItemsTable, (col) => this.isCopyColumnVisible(col))) {
                this.showCopyFeedback();
            }
        },

        formatCopyNumber,
        cashInDateValid() {
            if (!_CanSellCashIn || !this.form.cash_in_enabled) return true;
            if (!this.form.cash_in_date) return false;
            if (_CashInMinDate && this.form.cash_in_date < _CashInMinDate) return false;
            return true;
        },
        cashInAmountValid() {
            if (!_CanSellCashIn || !this.form.cash_in_enabled) return true;
            return Number(this.form.cash_in_amount) >= 0.01;
        },
        cashInAccountValid() {
            if (!_CanSellCashIn || !this.form.cash_in_enabled) return true;
            return !!this.form.cash_in_account_id;
        },
        cashInShippingValid() {
            if (!_CanSellCashIn || !this.form.cash_in_enabled || !this.form.cash_in_shipping_enabled) return true;
            return Number(this.form.cash_in_shipping_amount) >= 0.01;
        },
        cashInFeeAdjustValid() {
            if (!_CanSellCashIn || !this.form.cash_in_enabled || !this.form.cash_in_fee_adjust_enabled) return true;
            if (this.cashInVarianceTaxBase() < 0.01) return false;
            return !!this.form.cash_in_variance_expense_id;
        },
        cashInUnsignedAmount(value) {
            const n = Number(value);
            if (!Number.isFinite(n)) return 0;
            return Math.round(Math.abs(n) * 100) / 100;
        },
        cashInSellRemaining() {
            return this.cashInUnsignedAmount(this.form.grand_total);
        },
        cashInVarianceTaxBase() {
            if (!this.form.cash_in_fee_adjust_enabled) return 0;
            const bank = this.cashInUnsignedAmount(this.form.cash_in_amount);
            const remaining = this.cashInSellRemaining();
            if (remaining < 0.01) return 0;
            if (bank >= remaining - 0.01) {
                return bank <= remaining + 0.01 ? remaining : 0;
            }
            return Math.round((remaining - bank) * 100) / 100;
        },
        cashInBankTotal() {
            let t = Number(this.form.cash_in_amount || 0);
            if (this.form.cash_in_shipping_enabled) t += Number(this.form.cash_in_shipping_amount || 0);
            return Math.round(t * 100) / 100;
        },
        onCashInBankChange() {
            const id = parseInt(this.form.cash_in_account_id, 10);
            this.cashInVarianceEntityIsPkp = _CashInPkpBankIds.includes(id);
            if (!this.cashInVarianceEntityIsPkp) {
                this.cashInVarianceTax.record_ppn = false;
            }
        },
        onCashInAmountInput() {
            if (this.cashInVarianceTax.record_ppn && !this.cashInVarianceTax.ppn_manual) {
                this.syncCashInVarianceTax();
            }
        },
        onCashInFeeAdjustToggle() {
            if (!this.form.cash_in_fee_adjust_enabled) {
                this.form.cash_in_variance_expense_id = '';
                this.cashInVarianceTax.record_ppn = false;
            }
        },
        syncCashInVarianceTax() {
            if (!this.cashInVarianceTax.record_ppn) return;
            const payment = this.cashInVarianceTaxBase();
            if (payment < 0.01) return;
            const ppnRate = _CashInPpnRate / 100;
            const pphRate = this.cashInVarianceTax.record_pph ? (_CashInPphRate / 100) : 0;
            const divisor = 1 + ppnRate - pphRate;
            this.cashInVarianceTax.ppn_dpp = Math.round(payment / divisor * 100) / 100;
            this.cashInVarianceTax.ppn = Math.round(this.cashInVarianceTax.ppn_dpp * ppnRate * 100) / 100;
        },
        onCashInVarianceRecordPpnToggle() {
            if (!this.cashInVarianceTax.record_ppn) {
                this.cashInVarianceTax.record_pph = false;
                this.cashInVarianceTax.ppn_manual = false;
            } else {
                this.syncCashInVarianceTax();
            }
        },
        onCashInToggle() {
            if (this.form.cash_in_enabled) {
                this.syncCashInAmountFromTotal();
                if (!this.form.cash_in_date) {
                    this.form.cash_in_date = _CashInDefaultDate || this.form.date;
                }
            }
        },
        syncCashInAmountFromTotal() {
            if (!_CanSellCashIn || !this.form.cash_in_enabled || this.cashInAmountManual) {
                return;
            }
            this.form.cash_in_amount = Number(this.form.grand_total || 0);
        },
        canSubmit() {
            return this.senderValid() && this.receiverValid() && this.dateValid()
                && this.validItems().length >= 1
                && !this.form.items.some(i => this.itemInvalid(i))
                && this.cashInDateValid()
                && this.cashInAmountValid()
                && this.cashInAccountValid()
                && this.cashInShippingValid()
                && this.cashInFeeAdjustValid()
                && !this.jubelioUnlinkedSubmitBlocked();
        },

        /** Any filled line without jubelio_item_id on a Jubelio-mapped sell/move warehouse. */
        hasJubelioUnlinkedLinesForSubmit() {
            if (_TxType === 'move') {
                return this.moveJubelioUnlinkedSubmitApplies();
            }
            if (_TxType !== 'sell') {
                return false;
            }
            if (! this.jubelioWarehouseMapped()) {
                return false;
            }

            return this.form.items.some(row => row.item_id && ! this.itemJubelioLinked(row));
        },

        /** Move: unlinked SKUs block submit only for mapped receiver or mixed cart from mapped sender. */
        moveJubelioUnlinkedSubmitApplies() {
            if (_TxType !== 'move') {
                return false;
            }
            const receiverMapped = this.jubelioPartyMapped(this.form.receiver_id);
            const senderMapped = this.jubelioPartyMapped(this.form.sender_id);
            if (! receiverMapped && ! senderMapped) {
                return false;
            }
            const hasUnlinked = this.form.items.some(row => row.item_id && ! this.itemJubelioLinked(row));
            if (! hasUnlinked) {
                return false;
            }
            if (receiverMapped) {
                return true;
            }

            return senderMapped && this.jubelioLinkedLineCount() > 0;
        },

        /** Move row hints: any Jubelio-mapped party (strict text only when cart is mixed). */
        moveJubelioUnlinkedHintsActive() {
            return this.jubelioPartyMapped(this.form.sender_id)
                || this.jubelioPartyMapped(this.form.receiver_id);
        },

        jubelioUnlinkedSubmitBlocked() {
            return ! _CanSubmitJubelioUnlinked && this.hasJubelioUnlinkedLinesForSubmit();
        },

        newItemRow() {
            return {
                uid: Math.random().toString(36).slice(2),
                item_id: '', code: '', name: '',
                quantity: 1, price: null, discount: 0,
                warehouse_stock: null, receiver_warehouse_stock: null, warehouse_item: [],
                jubelio_item_id: 0,
                jubelio_unlinked_hint: false,
                jubelio_unlinked_in_mixed_cart: false,
                jubelio_marketplace_stock: null, jubelio_stock_warning: '',
                track_inventory: true, allow_decimal_quantity: false,
                subtotal: 0, note: '',
                results: [], showDropdown: false, activeIndex: -1, searchTimer: null,
            };
        },

        addItemRow(focus = true) {
            if (!focus && this.form.items.some(i => !i.item_id && !String(i.code || '').trim() && !String(i.name || '').trim())) {
                return;
            }
            this.form.items.push(this.newItemRow());
            if (focus) {
                const idx = this.form.items.length - 1;
                suppressFieldNavigation(400);
                deferFocusElement('code_' + idx);
            }
        },

        removeItem(idx) {
            this.form.items.splice(idx, 1);
            if (this.form.items.length === 0) this.addItemRow(false);
            this.recalcTotals();
            this.refreshJubelioWarnings();
        },

        stockAtWarehouse(row, warehouseId) {
            const wid = String(warehouseId || '');
            if (!wid) return 0;
            const wi = (row.warehouse_item || []).find(w => String(w.warehouse_id) === wid);
            return wi ? Number(wi.quantity || 0) : 0;
        },

        stockFor(row) {
            return this.stockAtWarehouse(row, this.warehouseId());
        },

        receiverStockFor(row) {
            return this.stockAtWarehouse(row, this.form.receiver_id);
        },

        refreshStocks() {
            this.form.items.forEach(row => {
                if (!row.item_id) return;
                row.warehouse_stock = this.stockFor(row);
                if (_TxType === 'move') {
                    row.receiver_warehouse_stock = this.receiverStockFor(row);
                }
            });
        },

        // Mutate the existing row object; x-for scopes keep their original reference,
        // so replacing the array entry would leave the inputs bound to the stale row.
        applyItemAtIndex(idx, source) {
            const row = this.form.items[idx];
            if (!row || !source) return;

            row.item_id = String(source.id ?? source.item_id ?? '');
            row.code = source.code || source.item_code || String(source.id ?? '');
            row.name = source.name || source.product_name || '';
            this.storeCatalogPricesOnRow(row, source);
            row.price = this.resolveRowPrice(source, { preferLinePrice: _TxType !== 'move' });
            this.applyMoveCatalogPrice(row);
            row.warehouse_item = this.warehouseItemsFrom(source);
            if (!row.quantity || row.quantity < 1) row.quantity = 1;
            row.track_inventory = source.track_inventory !== undefined && source.track_inventory !== null
                ? this.coerceTrackInventory(source.track_inventory)
                : true;
            row.allow_decimal_quantity = !!source.allow_decimal_quantity;
            row.warehouse_stock = this.stockFor(row);
            if (_TxType === 'move') {
                row.receiver_warehouse_stock = this.receiverStockFor(row);
            }
            row.jubelio_item_id = Number(source.jubelio_item_id ?? 0);
            row.jubelio_marketplace_stock = null;
            row.jubelio_stock_warning = '';
            this.refreshJubelioWarnings();
            row.results = [];
            row.showDropdown = false;
            row.activeIndex = -1;
        },

        jubelioPartyMapped(id) {
            const synced = new Set((_JubelioSync.synced_warehouse_ids || []).map(wid => Number(wid)));
            const n = Number(id);

            return n > 0 && synced.has(n);
        },

        jubelioWarehouseMapped() {
            if (_TxType === 'move') {
                return this.jubelioPartyMapped(this.form.sender_id) || this.jubelioPartyMapped(this.form.receiver_id);
            }
            if (_TxType === 'sell' || _TxType === 'return-supplier') {
                return this.jubelioPartyMapped(this.form.sender_id);
            }
            if (_TxType === 'buy' || _TxType === 'return') {
                return this.jubelioPartyMapped(this.form.receiver_id);
            }

            return false;
        },

        itemJubelioLinked(source) {
            const id = Number(source?.jubelio_item_id ?? 0);

            return id > 0;
        },

        jubelioLinkedLineCount() {
            return this.form.items.filter(row => row.item_id && this.itemJubelioLinked(row)).length;
        },

        /** Mapped warehouse + at least one linked line — fetch Jubelio qty for linked rows. */
        jubelioStockContextActive() {
            if (_TxType === 'sell' || _TxType === 'return-supplier') {
                return this.jubelioWarehouseMapped() && this.jubelioLinkedLineCount() > 0;
            }

            return this.jubelioWarehouseMapped();
        },

        refreshRowJubelioWarning(row) {
            const unlinked = !!row.item_id && !this.itemJubelioLinked(row);
            const mixed = this.jubelioLinkedLineCount() > 0;

            if (_TxType === 'sell' || _TxType === 'return-supplier') {
                const mapped = this.jubelioWarehouseMapped();
                row.jubelio_unlinked_hint = mapped && unlinked;
                row.jubelio_unlinked_in_mixed_cart = row.jubelio_unlinked_hint && mixed;
            } else if (_TxType === 'move') {
                const mapped = this.moveJubelioUnlinkedHintsActive();
                row.jubelio_unlinked_hint = mapped && unlinked;
                row.jubelio_unlinked_in_mixed_cart = row.jubelio_unlinked_hint && mixed;
            } else {
                const mapped = this.jubelioWarehouseMapped();
                row.jubelio_unlinked_hint = mapped && unlinked;
                row.jubelio_unlinked_in_mixed_cart = row.jubelio_unlinked_hint;
            }

            if (row.jubelio_unlinked_in_mixed_cart) {
                this.dismissJubelioWarning = false;
            }

            if (! this.jubelioStockContextActive()) {
                row.jubelio_marketplace_stock = null;
                row.jubelio_stock_warning = '';
            } else if (this.itemJubelioLinked(row)) {
                this.refreshRowJubelioStockWarning(row);
            }
        },

        refreshJubelioWarnings() {
            this.form.items.forEach(row => this.refreshRowJubelioWarning(row));
            this.scheduleJubelioStockPreview();
        },

        jubelioStockInfoLoading(row) {
            return this.jubelioStockContextActive()
                && row.item_id
                && this.itemJubelioLinked(row)
                && this.jubelioStockLoading
                && ! row.jubelio_marketplace_stock;
        },

        jubelioStockInfoLine(row) {
            if (! this.jubelioStockContextActive() || ! row.item_id || ! this.itemJubelioLinked(row)) {
                return '';
            }

            const stock = row.jubelio_marketplace_stock;
            if (! stock || ! stock.linked) {
                return '';
            }

            const fmt = (value) => (value === null || value === undefined ? '—' : String(value));
            const parts = [
                'available ' + fmt(stock.available),
                'on hand ' + fmt(stock.on_hand),
                'on order ' + fmt(stock.on_order),
                'reserved ' + fmt(stock.reserved),
            ];

            return 'Jubelio @ gudang terhubung: ' + parts.join(' · ');
        },

        refreshRowJubelioStockWarning(row) {
            row.jubelio_stock_warning = '';
            if (! this.jubelioStockContextActive() || ! row.item_id || ! this.itemJubelioLinked(row)) {
                return;
            }

            const stock = row.jubelio_marketplace_stock;
            if (! stock || ! stock.linked) {
                if (this.jubelioStockFetchFailed) {
                    row.jubelio_stock_warning = 'Stok Jubelio tidak dapat dimuat.';
                }

                return;
            }

            const qty = Number(row.quantity || 0);
            const avail = stock.available;
            const onOrder = Number(stock.on_order ?? 0);
            const reserved = Number(stock.reserved ?? 0);

            if (avail === null || avail === undefined) {
                if (this.jubelioStockFetchFailed) {
                    row.jubelio_stock_warning = 'Stok Jubelio tidak dapat dimuat.';
                }

                return;
            }

            if (qty > avail) {
                row.jubelio_stock_warning = 'Jumlah jual (' + qty + ') melebihi Jubelio available (' + avail + '). Risiko oversell di marketplace.';

                return;
            }

            if (avail <= 0 && onOrder > 0) {
                row.jubelio_stock_warning = 'Jubelio available 0 — unit sudah on order (' + onOrder + '). Stok online sudah dipesan.';
            } else if (avail <= 0 && qty > 0) {
                row.jubelio_stock_warning = 'Jubelio available 0 — tidak ada stok bebas di marketplace untuk qty ini.';
            }
        },

        scheduleJubelioStockPreview() {
            if (! _JubelioActive || ! _JubelioStockPreviewUrl) {
                return;
            }
            if (! this.jubelioStockContextActive()) {
                this.jubelioStockFetchFailed = false;
                this.jubelioStockLoading = false;

                return;
            }
            clearTimeout(this._jubelioStockTimer);
            this._jubelioStockTimer = setTimeout(() => this.refreshJubelioStockPreview(), 350);
        },

        async refreshJubelioStockPreview() {
            if (! _JubelioActive || ! _JubelioStockPreviewUrl || ! this.jubelioStockContextActive()) {
                return;
            }

            const warehouseId = Number(this.warehouseId() || 0);
            if (warehouseId < 1) {
                return;
            }

            const itemIds = this.form.items
                .filter(row => row.item_id && this.itemJubelioLinked(row))
                .map(row => Number(row.item_id))
                .filter(id => id > 0);

            if (itemIds.length === 0) {
                this.jubelioStockFetchFailed = false;

                return;
            }

            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
            this.jubelioStockLoading = true;
            let data = null;
            try {
                const res = await fetch(_JubelioStockPreviewUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': token,
                    },
                    body: JSON.stringify({ warehouse_id: warehouseId, item_ids: itemIds }),
                });
                if (! res.ok) {
                    this.jubelioStockFetchFailed = true;
                    this.jubelioStockLoading = false;
                    this.form.items.forEach(row => this.refreshRowJubelioStockWarning(row));

                    return;
                }
                data = await res.json();
            } catch (_) {
                this.jubelioStockFetchFailed = true;
                this.jubelioStockLoading = false;
                this.form.items.forEach(row => this.refreshRowJubelioStockWarning(row));

                return;
            }

            this.jubelioStockLoading = false;
            this.jubelioStockFetchFailed = !! data.fetch_failed;
            const stocks = data.stocks ?? {};
            this.form.items.forEach(row => {
                if (! row.item_id || ! this.itemJubelioLinked(row)) {
                    row.jubelio_marketplace_stock = null;

                    return;
                }
                const sid = String(row.item_id);
                row.jubelio_marketplace_stock = stocks[sid] ?? stocks[Number(sid)] ?? null;
                this.refreshRowJubelioStockWarning(row);
            });
        },

        jubelioUnlinkedCount() {
            return this.form.items.filter(row => row.jubelio_unlinked_in_mixed_cart).length;
        },

        jubelioStockWarningCount() {
            return this.form.items.filter(row => String(row.jubelio_stock_warning || '').trim() !== '').length;
        },

        hasJubelioUnlinkedWarning() {
            return !this.dismissJubelioWarning && this.jubelioUnlinkedCount() > 0;
        },

        hasJubelioStockWarning() {
            return this.jubelioStockWarningCount() > 0;
        },

        hasBatchCsvUnmatched() {
            return !this.dismissBatchCsvReport && this.batchCsvUnmatchedRows().length > 0;
        },

        batchCsvUnmatchedRows() {
            return this.batchCsvReport?.unmatched ?? [];
        },

        batchCsvUnmatchedTitle() {
            const summary = this.batchCsvReport?.summary;
            if (!summary) {
                return 'Beberapa baris CSV tidak dapat dimuat.';
            }

            const parsed = summary.parsed_lines ?? 0;
            const matched = summary.matched_lines ?? 0;
            const missed = summary.unmatched_lines ?? 0;

            return `${matched} dari ${parsed} baris dimuat — ${missed} SKU tidak ditemukan`;
        },

        jubelioUnlinkedMessage() {
            const n = this.jubelioUnlinkedCount();
            const prefix = n === 1
                ? '1 baris belum terhubung ke Jubelio'
                : n + ' baris belum terhubung ke Jubelio';

            return prefix + ' — baris terhubung lain tetap bisa disinkronkan, tetapi baris ini tidak. Transaksi tetap bisa disimpan.';
        },

        async fetchJson(url) {
            try {
                const res = await fetch(url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok) return null;
                return await res.json();
            } catch (_) {
                return null;
            }
        },

        // Barcode scans use the numeric item id; typed values resolve through item-by-code
        // (legacy_code, then code, then name — exact match, single result).
        async resolveItemByCode(code) {
            const trimmed = String(code || '').trim();
            if (!trimmed) return null;

            if (/^\d+$/.test(trimmed)) {
                const byId = await this.fetchJson(`${_ItemLookupUrl}?id=${encodeURIComponent(trimmed)}`);
                if (byId?.item) return byId.item;
            }

            const byCode = await this.fetchJson(`${_ItemLookupByCodeUrl}?code=${encodeURIComponent(trimmed)}`);
            return byCode?.item ?? null;
        },

        warnBarcodeNotFound(code, input) {
            this.barcodeError = 'Barcode / ID "' + code + '" tidak ditemukan.';
            this.$nextTick(() => {
                if (input) { input.focus(); input.select?.(); }
            });
        },

        async openBarcodeScanner(idx) {
            this.scannerIdx = idx;
            this.scannerOpen = true;
            this.scannerError = '';
            this.scannerLoading = true;
            this._scannerHandled = false;
            await this.$nextTick();
            try {
                await this.startBarcodeScanner();
            } catch (err) {
                this.scannerError = err?.message || 'Unable to open the camera.';
                this.scannerLoading = false;
            }
        },

        async startBarcodeScanner() {
            await loadBarcodeScannerLib();
            const video = document.getElementById('barcode-scanner-video');
            if (!video) throw new Error('Scanner video element missing.');

            await this.stopScannerEngine();

            // ZXing 1D reader scans the full video frame — much better for Code 128 than
            // html5-qrcode's small QR-oriented scan box / native BarcodeDetector path.
            this._scannerReader = new ZXingBrowser.BrowserMultiFormatOneDReader();

            let devices = [];
            try {
                devices = await ZXingBrowser.BrowserCodeReader.listVideoInputDevices();
            } catch (_) {
                devices = [];
            }

            const cameras = filterBackCameras(devices.map(d => ({ id: d.deviceId, label: d.label })));
            this.scannerCameras = cameras;
            if (cameras.length > 0) {
                const preferred = cameras.find(c => c.id === this.scannerCameraId) || cameras[0];
                this.scannerCameraId = preferred.id;
            } else {
                this.scannerCameraId = '';
            }

            const onResult = (result) => {
                if (result) this.handleBarcodeScan(result.getText());
            };

            try {
                if (this.scannerCameraId) {
                    this._scannerControls = await this._scannerReader.decodeFromVideoDevice(
                        this.scannerCameraId,
                        video,
                        onResult,
                    );
                } else {
                    this._scannerControls = await this._scannerReader.decodeFromConstraints(
                        { video: { facingMode: { ideal: 'environment' } } },
                        video,
                        onResult,
                    );
                }
            } catch (err) {
                if (!this.scannerCameraId) throw err;
                this._scannerControls = await this._scannerReader.decodeFromConstraints(
                    { video: { facingMode: { ideal: 'environment' } } },
                    video,
                    onResult,
                );
            }

            this.scannerLoading = false;
        },

        async restartBarcodeScanner() {
            if (!this.scannerOpen) return;
            this.scannerError = '';
            this.scannerLoading = true;
            this._scannerHandled = false;
            try {
                await this.startBarcodeScanner();
            } catch (err) {
                this.scannerError = err?.message || 'Unable to switch camera.';
                this.scannerLoading = false;
            }
        },

        handleBarcodeScan(code) {
            const trimmed = String(code || '').trim();
            if (!trimmed || this._scannerHandled) return;
            this._scannerHandled = true;

            const idx = this.scannerIdx;
            this.closeBarcodeScanner();

            const row = this.form.items[idx];
            if (!row) return;

            row.code = trimmed;
            this.$nextTick(() => {
                const input = document.getElementById('code_' + idx);
                this.lookupBarcode(idx, { target: input });
            });
        },

        async stopScannerEngine() {
            if (this._scannerControls) {
                try { this._scannerControls.stop(); } catch (_) {}
                this._scannerControls = null;
            }
            if (this._scannerReader) {
                try { this._scannerReader.reset(); } catch (_) {}
                this._scannerReader = null;
            }
            const video = document.getElementById('barcode-scanner-video');
            if (video) video.srcObject = null;
        },

        async closeBarcodeScanner() {
            this.scannerOpen = false;
            this.scannerLoading = false;
            this.scannerError = '';
            await this.stopScannerEngine();
        },

        async lookupBarcode(idx, e) {
            if (!this.form.items[idx] || this._barcodeFillIdx != null) return;

            const input = e?.target ?? document.getElementById('code_' + idx);
            const code = String(input?.value ?? this.form.items[idx].code ?? '').trim();
            if (!code) return;

            // keydown and keyup can both reach here on mobile; ignore the echo.
            const now = Date.now();
            if (this._lastScan.idx === idx && this._lastScan.code === code && now - this._lastScan.at < 700) return;
            this._lastScan = { idx, code, at: now };

            const uid = this.form.items[idx].uid;
            this.barcodeError = '';
            this._barcodeFillIdx = idx;

            try {
                const item = await this.resolveItemByCode(code);
                // Rows can shift while the request is in flight; fall back to the
                // original index when the uid is no longer present.
                const found = this.form.items.findIndex(r => r.uid === uid);
                const rowIdx = found === -1 ? idx : found;
                if (!this.form.items[rowIdx]) return;

                if (item && String(item.id ?? item.item_id ?? '') !== '') {
                    this.pickItem(rowIdx, item, true);
                } else {
                    this.warnBarcodeNotFound(code, input);
                }
            } catch (err) {
                this.warnBarcodeNotFound(code, input);
            } finally {
                this._barcodeFillIdx = null;
            }
        },

        searchItems(idx, e) {
            const row = this.form.items[idx];
            if (!row || this._barcodeFillIdx === idx) return;
            // Ignore programmatic x-model updates (e.g. after barcode fill).
            if (e && !e.isTrusted) return;
            row.item_id = '';
            row.warehouse_stock = null;
            row.receiver_warehouse_stock = null;
            row.warehouse_item = [];
            row.jubelio_item_id = 0;
            row.jubelio_unlinked_hint = false;
            row.jubelio_unlinked_in_mixed_cart = false;
            row.jubelio_marketplace_stock = null;
            row.jubelio_stock_warning = '';
            this.refreshJubelioWarnings();
            const q = String(row.name || '').trim();
            clearTimeout(row.searchTimer);
            if (!q || q.length < COMBOBOX_MIN_CHARS) { row.results = []; row.showDropdown = false; return; }
            row.searchTimer = setTimeout(async () => {
                try {
                    const res = await fetch(`/items?search=${encodeURIComponent(q)}&json=1`, {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    const data = await res.json();
                    row.results = (Array.isArray(data) ? data : (data.data || [])).slice(0, COMBOBOX_MAX_RESULTS);
                    row.activeIndex = -1;
                    row.showDropdown = row.results.length > 0;
                } catch (e) { row.results = []; }
            }, 250);
        },

        // Row navigation is wired through bare keydown/keyup handlers instead of
        // Alpine's .enter/.tab modifiers: Android keyboards report key
        // "Unidentified" (keyCode 229) on keydown, which no modifier can match,
        // and sometimes only the keyup carries a usable key.
        rowKeydown(idx, field, e) {
            if (isFieldNavigationSuppressed()) {
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            this._rowKeyHandled = false;
            if (this._processRowKey(idx, field, e)) {
                this._rowKeyHandled = true;
                e.preventDefault();
                e.stopPropagation();
            }
        },

        rowKeyup(idx, field, e) {
            if (isFieldNavigationSuppressed()) {
                e.preventDefault();
                return;
            }
            if (this._rowKeyHandled) {
                this._rowKeyHandled = false;
                return;
            }
            if (this._processRowKey(idx, field, e)) {
                this._rowKeyHandled = true;
                e.preventDefault();
            }
        },

        _processRowKey(idx, field, e) {
            const key = normalizeNavigationKey(e);
            const isEnter = key === 'Enter';
            // Scanners often terminate with Tab; only the code field claims it.
            const isScanTab = key === 'Tab' && field === 'code';
            if (!isEnter && !isScanTab) return false;

            const row = this.form.items[idx];
            if (!row) return false;

            if (field === 'code') {
                const code = String(e.target?.value ?? row.code ?? '').trim();
                if (!code) return isEnter;
                // Already resolved and unchanged: just advance.
                if (row.item_id && String(row.code || '') === code) {
                    suppressFieldNavigation(400);
                    this.focusField(idx, 'qty');
                    return true;
                }
                this.lookupBarcode(idx, e);
                return true;
            }

            if (field === 'qty') {
                suppressFieldNavigation(400);
                if (_TxType === 'move') {
                    this.priceEnter(idx);
                    return true;
                }
                this.focusField(idx, _AfterQtyField);
                return true;
            }
            if (field === 'disc') { suppressFieldNavigation(400); this.focusField(idx, 'price'); return true; }
            if (field === 'price') { suppressFieldNavigation(400); this.priceEnter(idx); return true; }

            return false;
        },

        applyMoveCatalogPrice(row) {
            if (_TxType !== 'move' || !row?.item_id) {
                return;
            }
            const catalog = Number(row._catalog_price ?? 0);
            if (!Number.isNaN(catalog) && catalog > 0) {
                row.price = catalog;
            }
        },

        findMoveDuplicateRowIdx(idx) {
            if (_TxType !== 'move') return -1;
            const row = this.form.items[idx];
            if (!row?.item_id) return -1;
            const itemId = String(row.item_id);

            return this.form.items.findIndex((other, i) => {
                if (i === idx) return false;

                return String(other.item_id) === itemId;
            });
        },

        mergeMoveDuplicateRowAt(idx) {
            const targetIdx = this.findMoveDuplicateRowIdx(idx);
            if (targetIdx < 0) return idx;
            const row = this.form.items[idx];
            const target = this.form.items[targetIdx];
            this.applyMoveCatalogPrice(target);
            this.applyMoveCatalogPrice(row);
            target.quantity = Number(target.quantity || 0) + Number(row.quantity || 0);
            this.recalcItem(targetIdx);
            this.form.items.splice(idx, 1);
            if (this.form.items.length === 0) this.addItemRow(false);
            this.recalcTotals();
            this.refreshJubelioWarnings();

            return targetIdx;
        },

        consolidateMoveDuplicateRows() {
            if (_TxType !== 'move') return;
            for (let i = this.form.items.length - 1; i >= 0; i--) {
                if (!this.form.items[i]?.item_id) continue;
                this.mergeMoveDuplicateRowAt(i);
            }
        },

        pickItem(idx, item, fromBarcode = false) {
            this.barcodeError = '';
            this.applyItemAtIndex(idx, item);
            this.recalcItem(idx);
            if (_TxType === 'move') {
                idx = this.mergeMoveDuplicateRowAt(idx);
            }
            suppressFieldNavigation(400);
            deferFocusElement('qty_' + idx);
        },

        nameKeyboardNavLock(row) {
            // Only lock while arrow-navigating results; locking as soon as the
            // dropdown opens blocks the mobile soft keyboard when fixing a typo.
            return isMobileComboboxContext() && row.showDropdown && row.results.length > 0 && row.activeIndex >= 0;
        },

        onNameFocus(idx) {
            const row = this.form.items[idx];
            if (!row) return;
            row.showDropdown = true;
            row.activeIndex = -1;
        },

        onNamePointerDown(idx) {
            const row = this.form.items[idx];
            if (!row || !isMobileComboboxContext()) return;
            row.activeIndex = -1;
        },

        nameKeydown(idx, e) {
            if (isFieldNavigationSuppressed()) {
                e.preventDefault();
                return;
            }
            this.form.items[idx]._keydownHandled = false;
            if (this._processNameKey(idx, e)) {
                this.form.items[idx]._keydownHandled = true;
                e.preventDefault();
            }
        },

        nameKeyup(idx, e) {
            const row = this.form.items[idx];
            if (!row) return;
            if (isFieldNavigationSuppressed()) {
                e.preventDefault();
                return;
            }
            if (row._keydownHandled) {
                row._keydownHandled = false;
                return;
            }
            const key = normalizeNavigationKey(e);
            if (['ArrowDown', 'ArrowUp', 'Enter'].includes(key) && this._processNameKey(idx, e)) {
                row._keydownHandled = true;
                e.preventDefault();
            }
        },

        _processNameKey(idx, e) {
            const row = this.form.items[idx];
            const key = normalizeNavigationKey(e);
            if (!key) return false;
            const len = row.results.length;

            if (this.nameKeyboardNavLock(row)) {
                if (key === 'Backspace') {
                    row.name = String(row.name || '').slice(0, -1);
                    this.searchItems(idx);
                    return true;
                }
                if (key === 'Delete') {
                    row.name = '';
                    this.searchItems(idx);
                    return true;
                }
                if (isPrintableComboboxKey(key, e)) {
                    row.name = String(row.name || '') + key;
                    row.activeIndex = -1;
                    this.searchItems(idx);
                    return true;
                }
            }

            if (key === 'ArrowDown') {
                if (len) { row.showDropdown = true; row.activeIndex = (row.activeIndex + 1) % len; }
                return true;
            }
            if (key === 'ArrowUp') {
                if (len) row.activeIndex = row.activeIndex <= 0 ? len - 1 : row.activeIndex - 1;
                return true;
            }
            if (key === 'Enter') {
                if (row.showDropdown && row.activeIndex >= 0 && row.results[row.activeIndex]) {
                    this.pickItem(idx, row.results[row.activeIndex]);
                } else if (len === 1) {
                    this.pickItem(idx, row.results[0]);
                } else {
                    suppressFieldNavigation(400);
                    this.focusField(idx, 'qty');
                }
                return true;
            }
            if (key === 'Escape') {
                row.showDropdown = false;
                row.activeIndex = -1;
                return true;
            }
            return false;
        },

        focusField(idx, field) {
            deferFocusElement(field + '_' + idx);
        },

        priceEnter(idx) {
            if (idx === this.form.items.length - 1) this.addItemRow(true);
            else deferFocusElement('code_' + (idx + 1));
        },

        recalcItem(idx) {
            const item = this.form.items[idx];
            const gross = Number(item.quantity || 0) * Number(item.price || 0);
            item.subtotal = gross - (gross * Number(item.discount || 0) / 100);
            if (item.item_id) item.warehouse_stock = this.stockFor(item);
            this.refreshRowJubelioStockWarning(item);
            this.scheduleJubelioStockPreview();
            this.recalcTotals();
        },

        recalcTotals() {
            const items = this.form.items;
            const totalQty = items.reduce((s, i) => s + Number(i.quantity || 0), 0);
            const gross = items.reduce((s, i) => s + Number(i.quantity || 0) * Number(i.price || 0), 0);
            const afterRowDisc = items.reduce((s, i) => s + Number(i.subtotal || 0), 0);
            const headerDisc = afterRowDisc * (Number(this.form.discount_percent || 0) / 100);
            const withAdj = (afterRowDisc - headerDisc) + Number(this.form.adjustment || 0);
            const contact = this.taxContact();
            const applyPpn = !!(contact?.ppn);

            let totalBeforePpn = withAdj;
            let ppn = 0;
            let grandTotal = withAdj;

            if (applyPpn) {
                if (this.form.ppn_included) {
                    const split = this.splitPpnFromGross(withAdj);
                    totalBeforePpn = split.dpp;
                    ppn = split.ppn;
                    grandTotal = withAdj;
                } else {
                    totalBeforePpn = withAdj;
                    ppn = withAdj * (_PPNRate / 100);
                    grandTotal = withAdj + ppn;
                }
            }

            this.form.total_quantity = totalQty;
            this.form.gross_total = gross;
            this.form.total_before_discount = afterRowDisc;
            this.form.total_before_ppn = totalBeforePpn;
            this.form.ppn_amount = ppn;
            this.form.grand_total = grandTotal;
        },

        isOverStock(item) {
            if (!item.item_id) return false;
            if (!this.rowTracksInventory(item)) return false;
            if (!['sell','move','return-supplier','return_supplier'].includes(_TxType)) return false;
            return Number(item.quantity) > Number(item.warehouse_stock || 0);
        },

        hasStockWarning() {
            return this.form.items.some(i => this.isOverStock(i));
        },

        async uploadCSV(event) {
            const file = event.target.files[0];
            if (!file) return;
            const whId = _TxType === 'buy' || _TxType === 'return' ? this.form.receiver_id : this.form.sender_id;
            if (!whId) { alert('Please select the warehouse first before uploading CSV.'); event.target.value = ''; return; }

            const fd = new FormData();
            fd.append('csv_file', file);
            fd.append('warehouse_id', whId);
            fd.append('type', _TxType);
            const res = await fetch('/transactions/batch-parse', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'X-Requested-With': 'XMLHttpRequest' },
                body: fd,
            });
            const data = await res.json();
            if (!res.ok) {
                alert(data.error || 'Gagal membaca CSV.');
                event.target.value = '';

                return;
            }

            this.batchCsvReport = {
                unmatched: Array.isArray(data.unmatched) ? data.unmatched : [],
                summary: data.summary ?? null,
                fileName: file.name || '',
            };
            this.dismissBatchCsvReport = false;

            if (data.data && data.data.length > 0) {
                this.form.items = this.form.items.filter(r => r.item_id);
                data.data.forEach(ci => {
                    const row = this.newItemRow();
                    row.item_id = String(ci.item_id ?? ci.id ?? '');
                    row.code = ci.code || '';
                    row.name = ci.name || '';
                    row.quantity = Number(ci.quantity || 1);
                    this.storeCatalogPricesOnRow(row, ci);
                    row.price = this.resolveRowPrice(ci, { preferLinePrice: _TxType !== 'move' });
                    this.applyMoveCatalogPrice(row);
                    const gross = Number(row.quantity || 0) * Number(row.price || 0);
                    row.discount = gross > 0 ? (Number(ci.discount || 0) / gross) * 100 : 0;
                    row.warehouse_item = this.warehouseItemsFrom(ci);
                    row.warehouse_stock = this.stockFor(row) || Number(ci.warehouse_stock || 0);
                    row.note = ci.note || '';
                    row.subtotal = gross - (gross * row.discount / 100);
                    row.jubelio_item_id = Number(ci.jubelio_item_id ?? 0);
                    this.form.items.push(row);
                });
                if (_TxType === 'move') {
                    this.consolidateMoveDuplicateRows();
                }
                this.refreshJubelioWarnings();
            }
            if (this.form.items.length === 0) this.addItemRow(false);
            this.recalcTotals();
            event.target.value = '';
        },

        async submitForm() {
            if (!this.canSubmit()) return;
            if (!beginSubmit(this)) return;

            let keepLocked = false;
            this.errors = {};
            this.serverErrors = [];

            const payload = {
                date: this.form.date,
                due: this.form.due,
                type: this.form.type,
                sender_id: this.form.sender_id,
                sender_type: '{{ is_array($config['sender_type'] ?? null) ? implode(',', $config['sender_type']) : ($config['sender_type'] ?? '') }}',
                receiver_id: this.form.receiver_id,
                receiver_type: '{{ is_array($config['receiver_type'] ?? null) ? implode(',', $config['receiver_type']) : ($config['receiver_type'] ?? '') }}',
                invoice: this.form.invoice,
                note: this.form.note,
                items: this.validItems().map(i => {
                    const gross = Number(i.quantity || 0) * Number(i.price || 0);
                    return {
                        item_id: i.item_id,
                        quantity: i.quantity,
                        price: i.price,
                        discount: Number(i.discount || 0),
                        subtotal: i.subtotal,
                        warehouse_id: this.warehouseId(),
                        note: i.note || '',
                    };
                }),
                discount_percent: this.form.discount_percent,
                adjustment: this.form.adjustment,
                ppn_included: !!this.form.ppn_included,
                create_cash_in: !!(_CanSellCashIn && this.form.cash_in_enabled),
                cash_in_amount: _CanSellCashIn && this.form.cash_in_enabled ? Number(this.form.cash_in_amount || 0) : null,
                cash_in_account_id: _CanSellCashIn && this.form.cash_in_enabled ? this.form.cash_in_account_id : null,
                cash_in_date: _CanSellCashIn && this.form.cash_in_enabled ? (this.form.cash_in_date || null) : null,
                cash_in_sell_remaining: _CanSellCashIn && this.form.cash_in_enabled && this.form.cash_in_fee_adjust_enabled
                    ? this.cashInSellRemaining() : null,
                create_shipping_cash_in: !!(_CanSellCashIn && this.form.cash_in_enabled && this.form.cash_in_shipping_enabled),
                shipping_amount: _CanSellCashIn && this.form.cash_in_enabled && this.form.cash_in_shipping_enabled
                    ? Number(this.form.cash_in_shipping_amount || 0) : null,
                create_fee_adjust: !!(_CanSellCashIn && this.form.cash_in_enabled && this.form.cash_in_fee_adjust_enabled),
                variance_expense_addrbook_id: _CanSellCashIn && this.form.cash_in_enabled && this.form.cash_in_fee_adjust_enabled
                    ? (this.form.cash_in_variance_expense_id || null) : null,
                variance_record_ppn: !!(this.cashInVarianceTax.record_ppn),
                variance_record_pph: !!(this.cashInVarianceTax.record_pph),
                variance_ppn_dpp: this.cashInVarianceTax.ppn_dpp,
                variance_ppn: this.cashInVarianceTax.ppn,
                variance_pph: this.cashInVarianceTax.pph,
            };

            try {
                const res = await fetch(@js(route('transactions.store', [], false)), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...idempotencyHeaders(this),
                    },
                    redirect: 'manual',
                    body: JSON.stringify(payload),
                });

                if (res.status === 201 || res.status === 200) {
                    const data = await res.json().catch(() => ({}));
                    if (data.redirect) {
                        keepLocked = true;
                        window.location.href = data.redirect;
                        return;
                    }
                }

                if (res.status === 302 || res.status === 301) {
                    const location = res.headers.get('Location');
                    if (location) {
                        keepLocked = true;
                        window.location.href = location;
                        return;
                    }
                }

                if (res.type === 'opaqueredirect' || res.status === 0) {
                    keepLocked = true;
                    window.location.href = '{{ route('transactions.index', [], false) }}';
                    return;
                }

                // Validation errors — keep every input (no reload) and show what failed.
                if (res.status === 422) {
                    const err = await res.json().catch(() => ({}));
                    if (err.errors) {
                        Object.entries(err.errors).forEach(([k, v]) => {
                            this.errors[k] = Array.isArray(v) ? v[0] : v;
                        });
                        this.serverErrors = Object.values(err.errors).flat();
                    } else {
                        this.serverErrors = [err.message || 'Please fix the highlighted fields.'];
                    }
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                } else {
                    this.serverErrors = ['Something went wrong (HTTP ' + res.status + '). Your entries are still here — please try again.'];
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                }
            } catch (e) {
                console.error(e);
                this.serverErrors = ['Network error — your entries are still here. Please try again.'];
            } finally {
                if (!keepLocked) {
                    endSubmit(this);
                }
            }
        }
    };
}
</script>
@endpush
@endsection
