@php
    require resource_path('views/partials/form-control-class-vars.php');
    $defaultOpen = $defaultOpen ?? true;
    $resetQuery = $resetQuery ?? [];
    $perPage = (int) ($filters['per_page'] ?? request()->query('per_page', 20));
    $workflowStatusTokens = $workflowStatusTokens ?? [];
    $workflowStatusOptions = $workflowStatusOptions ?? [];
@endphp

<div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-returns-filters" x-data="{ showFilters: {{ $defaultOpen ? 'true' : 'false' }} }">
    <div class="flex items-center justify-between gap-2 border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Filters</span>
        <button type="button"
                @click="showFilters = !showFilters"
                class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-gray-700/50"
                data-testid="toggle-omnichannel-returns-filters">
            <span x-text="showFilters ? 'Hide' : 'Show'"></span>
            <svg class="h-4 w-4 transition-transform" :class="showFilters ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>
    </div>
    <div x-show="showFilters" x-cloak class="p-3">
        <form method="get"
              action="{{ route('omnichannel.returns.index') }}"
              class="flex flex-wrap items-end gap-2"
              x-data="{
                  selectedStatuses: @js($workflowStatusTokens),
                  clearAllStatuses() {
                      this.selectedStatuses = [];
                  },
                  prepareWorkflowStatusSubmit(event) {
                      const form = event.target;
                      form.querySelectorAll('input[data-return-status-hidden]').forEach((el) => el.remove());
                      form.querySelectorAll('input[type=checkbox][name=&quot;status[]&quot;]').forEach((el) => {
                          el.disabled = true;
                      });
                      if (this.selectedStatuses.length === 0) {
                          const input = document.createElement('input');
                          input.type = 'hidden';
                          input.name = 'status';
                          input.value = 'all';
                          input.dataset.returnStatusHidden = '1';
                          form.appendChild(input);
                          return;
                      }
                      this.selectedStatuses.forEach((token) => {
                          const input = document.createElement('input');
                          input.type = 'hidden';
                          input.name = 'status[]';
                          input.value = token;
                          input.dataset.returnStatusHidden = '1';
                          form.appendChild(input);
                      });
                  }
              }"
              @submit="prepareWorkflowStatusSubmit($event)">
            <div class="flex flex-col gap-1">
                <label for="returns_channel" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Marketplace</label>
                <select name="channel" id="returns_channel" class="{{ $formControlClassSm }}" data-testid="omnichannel-returns-filter-channel">
                    <option value="all" @selected(($filters['channel'] ?? 'all') === 'all')>Semua</option>
                    <option value="shopee" @selected(($filters['channel'] ?? '') === 'shopee')>Shopee</option>
                    <option value="tiktok" @selected(($filters['channel'] ?? '') === 'tiktok')>TikTok Shop</option>
                    <option value="tokopedia" @selected(($filters['channel'] ?? '') === 'tokopedia')>Tokopedia (TikTok Partner)</option>
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="returns_date_from" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">From</label>
                <input type="date" name="date_from" id="returns_date_from" value="{{ $filters['date_from'] ?? '' }}"
                       class="{{ $formControlClassSm }}">
            </div>
            <div class="flex flex-col gap-1">
                <label for="returns_date_to" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">To</label>
                <input type="date" name="date_to" id="returns_date_to" value="{{ $filters['date_to'] ?? '' }}"
                       class="{{ $formControlClassSm }}">
            </div>
            <div class="flex flex-col gap-1">
                <label for="returns_invoice" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Invoice / return ID</label>
                <input type="text" name="invoice" id="returns_invoice" value="{{ $filters['invoice'] ?? '' }}" placeholder="RT-… / SP-… / order ref" autocomplete="off"
                       class="min-w-[10rem] {{ $formControlClassSm }} font-mono"
                       data-testid="omnichannel-returns-filter-invoice">
            </div>
            <div class="flex flex-col gap-1">
                <label for="returns_order_ref" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Order ref</label>
                <input type="text" name="order_ref" id="returns_order_ref" value="{{ $filters['order_ref'] ?? '' }}" placeholder="Partial match…" autocomplete="off"
                       class="min-w-[10rem] {{ $formControlClassSm }} font-mono"
                       data-testid="omnichannel-returns-filter-order-ref">
            </div>
            <div class="flex flex-col gap-1">
                <label for="returns_order_status" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Platform status</label>
                <input type="text" name="order_status" id="returns_order_status" list="returns-order-status-options" value="{{ $filters['order_status'] ?? '' }}" placeholder="Partial match…" autocomplete="off"
                       class="{{ $formControlClassSm }}"
                       data-testid="omnichannel-returns-filter-order-status">
                <datalist id="returns-order-status-options">
                    @foreach($statusOptions ?? [] as $status)
                    <option value="{{ $status }}"></option>
                    @endforeach
                </datalist>
            </div>
            <div class="flex min-w-[12rem] flex-col gap-1" data-testid="omnichannel-returns-workflow-status-filter">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Workflow status</span>
                    <button type="button"
                            class="text-[10px] font-medium text-blue-700 hover:text-blue-900 dark:text-blue-300"
                            data-testid="omnichannel-returns-workflow-status-clear"
                            @click="clearAllStatuses()">
                        Semua (reset)
                    </button>
                </div>
                <div class="max-h-40 overflow-y-auto rounded-lg border border-gray-200 bg-white p-2 dark:border-gray-600 dark:bg-gray-900/40">
                    @foreach($workflowStatusOptions as $option)
                    @php $statusInputId = 'omnichannel-return-workflow-status-'.$option['value']; @endphp
                    <label for="{{ $statusInputId }}" class="flex cursor-pointer items-start gap-2 rounded-md px-1 py-0.5 text-xs text-gray-800 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-800/60">
                        <input type="checkbox"
                               id="{{ $statusInputId }}"
                               name="status[]"
                               value="{{ $option['value'] }}"
                               class="mt-0.5 shrink-0 rounded border-gray-300 text-blue-700 focus:ring-blue-500"
                               x-model="selectedStatuses"
                               data-testid="omnichannel-returns-workflow-status-{{ $option['value'] }}">
                        <span class="select-none">{{ $option['label'] }}</span>
                    </label>
                    @endforeach
                </div>
            </div>
            @if($showShopFilter ?? false)
            <div class="flex flex-col gap-1" data-testid="omnichannel-returns-filter-shop-ref">
                <label for="returns_shop_ref" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Shop</label>
                <select name="shop_ref" id="returns_shop_ref" class="max-w-[14rem] {{ $formControlClassSm }}">
                    <option value="">Semua</option>
                    @foreach($shopOptions as $shop)
                    <option value="{{ $shop }}" @selected(($filters['shop_ref'] ?? null) === $shop)>{{ $shop }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            @if($showShippingAgentFilter ?? false)
            <div class="flex flex-col gap-1" data-testid="omnichannel-returns-shipping-agent-filter">
                <label for="returns_shipping_agent" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Kurir</label>
                <select name="shipping_agent" id="returns_shipping_agent" class="max-w-[10rem] {{ $formControlClassSm }}" data-testid="omnichannel-returns-shipping-agent-select">
                    <option value="">Semua</option>
                    @foreach($shippingAgentOptions ?? [] as $agent)
                    <option value="{{ $agent }}" @selected(($filters['shipping_agent'] ?? null) === $agent)>{{ $agent }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="flex flex-col gap-1" data-testid="omnichannel-returns-warehouse-filter">
                <label for="returns_warehouse_id" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Gudang</label>
                <select name="warehouse_id" id="returns_warehouse_id" class="max-w-[14rem] {{ $formControlClassSm }}" data-testid="omnichannel-returns-warehouse-select">
                    <option value="">Semua</option>
                    @foreach($warehouseOptions ?? [] as $wid => $wname)
                    <option value="{{ $wid }}" @selected((int) ($filters['warehouse_id'] ?? 0) === (int) $wid)>{{ $wname }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="returns_per_page" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Rows / page</label>
                <select name="per_page" id="returns_per_page" class="{{ $formControlClassSm }}">
                    @foreach([10, 20, 25, 50, 100] as $size)
                    <option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex gap-2">
                <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-returns-filter-submit">Filter</button>
                <a href="{{ route('omnichannel.returns.index', $resetQuery) }}" class="h-9 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">Reset</a>
            </div>
        </form>
        <p class="mt-2 text-[10px] text-gray-500 dark:text-gray-400">
            Rentang tanggal memfilter <span class="font-medium">Tgl order</span> marketplace atau <span class="font-medium">last event</span> (kosongkan = semua tanggal).
            <span class="font-medium">Invoice / return ID</span> memakai lookup indeks (order ref, sell invoice, transaksi RT/SR) — mengabaikan tab workflow dan rentang tanggal.
            <span class="font-medium">Order ref</span> partial match pada <code>order_ref</code> — sama seperti pencarian di Current orders.
            <span class="mt-1 block">Platform status (<code>order_status</code>): partial match pada status marketplace (tidak peka huruf besar/kecil).</span>
            <span class="mt-1 block">Gudang &amp; kurir memakai kolom pada baris return; ACL gudang mengikuti Current orders (unmapped tetap terlihat).</span>
            <span class="mt-1 block">Workflow status: pilih lebih dari satu untuk gabungan baris (OR). Kosongkan semua lalu Filter → <span class="font-medium">Semua</span> workflow (sama seperti tab Semua). Kartu tab memilih satu status (<code>status</code>); gunakan checkbox untuk kombinasi.</span>
        </p>
    </div>
</div>