@php
    require resource_path('views/partials/form-control-class-vars.php');
    $defaultOpen = $defaultOpen ?? true;
    $resetQuery = $resetQuery ?? ['view' => $filters['view'] ?? 'events'];
    $perPage = (int) ($filters['per_page'] ?? request()->query('per_page', 50));
    $listStatusTokens = $listStatusTokens ?? [];
    $listStatusOptions = $listStatusOptions ?? [];
    $showListStatusFilter = ($filters['view'] ?? 'events') === 'orders' && $listStatusOptions !== [];
    $usesStatusQueryParam = request()->query->has('status');
    $legacyOpsBucketHidden = ($filters['ops_bucket'] ?? null)
        && ($filters['ops_bucket'] ?? null) !== \App\Services\Marketplace\MarketplaceChannelOrderOpsBucket::BUCKET_ALL;
@endphp

<div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-orders-filters" x-data="{ showFilters: {{ $defaultOpen ? 'true' : 'false' }} }">
    <div class="flex items-center justify-between gap-2 border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
        <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Filters</span>
        <button type="button"
                @click="showFilters = !showFilters"
                class="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-gray-700/50"
                data-testid="toggle-omnichannel-orders-filters">
            <span x-text="showFilters ? 'Hide' : 'Show'"></span>
            <svg class="h-4 w-4 transition-transform" :class="showFilters ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>
    </div>
    <div x-show="showFilters" x-cloak class="p-3">
        <form method="get" action="{{ route('omnichannel.orders.index') }}" class="flex flex-wrap items-end gap-2"
              @if($showListStatusFilter)
              x-data="{
                  selectedStatuses: @js($listStatusTokens),
                  clearAllStatuses() {
                      this.selectedStatuses = [];
                  },
                  prepareListStatusSubmit(event) {
                      if (this.selectedStatuses.length === 0) {
                          return;
                      }
                      const form = event.target;
                      form.querySelectorAll('input[data-legacy-ops-filter]').forEach((el) => el.remove());
                      form.querySelectorAll('input[type=checkbox][name=&quot;status[]&quot;]').forEach((el) => {
                          el.disabled = true;
                      });
                      this.selectedStatuses.forEach((token) => {
                          const input = document.createElement('input');
                          input.type = 'hidden';
                          input.name = 'status[]';
                          input.value = token;
                          form.appendChild(input);
                      });
                  }
              }"
              @submit="prepareListStatusSubmit($event)"
              @endif>
            @if(($filters['view'] ?? 'events') === 'orders' && ! $usesStatusQueryParam && $legacyOpsBucketHidden)
            <input type="hidden" name="ops_bucket" value="{{ $filters['ops_bucket'] }}" data-legacy-ops-filter>
            @endif
            @if(($filters['view'] ?? 'events') === 'orders' && ! $usesStatusQueryParam && filled($filters['sell_post'] ?? null))
            <input type="hidden" name="sell_post" value="{{ $filters['sell_post'] }}" data-legacy-ops-filter>
            @endif
            @if(($showShippingAgentFilter ?? false) === false && filled($filters['shipping_agent'] ?? null))
            <input type="hidden" name="shipping_agent" value="{{ $filters['shipping_agent'] }}">
            @endif
            @if(($showAwbStateFilter ?? false) === false && filled($filters['awb_state'] ?? null))
            <input type="hidden" name="awb_state" value="{{ $filters['awb_state'] }}">
            @endif
            <div class="flex flex-col gap-1">
                <label for="channel" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Marketplace</label>
                <select name="channel" id="channel" class="{{ $formControlClassSm }}">
                    <option value="all" @selected($filters['channel'] === 'all')>Semua</option>
                    <option value="shopee" @selected($filters['channel'] === 'shopee')>Shopee</option>
                    <option value="tiktok" @selected($filters['channel'] === 'tiktok')>TikTok Shop</option>
                    <option value="tokopedia" @selected($filters['channel'] === 'tokopedia')>Tokopedia (TikTok Partner)</option>
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="view" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Tampilan</label>
                <select name="view" id="view" class="{{ $formControlClassSm }}" data-testid="omnichannel-view-select">
                    <option value="events" @selected(($filters['view'] ?? 'events') === 'events')>Events (history)</option>
                    <option value="orders" @selected(($filters['view'] ?? 'events') === 'orders')>Current orders</option>
                    <option value="missed_push" @selected(($filters['view'] ?? 'events') === 'missed_push')>Missed push (→ halaman khusus)</option>
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="date_from" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">From</label>
                <input type="date" name="date_from" id="date_from" value="{{ $filters['date_from']?->format('Y-m-d') ?? '' }}"
                       class="{{ $formControlClassSm }}"
                       placeholder="All dates">
            </div>
            <div class="flex flex-col gap-1">
                <label for="date_to" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">To</label>
                <input type="date" name="date_to" id="date_to" value="{{ $filters['date_to']?->format('Y-m-d') ?? '' }}"
                       class="{{ $formControlClassSm }}"
                       placeholder="All dates">
            </div>
            <div class="flex flex-col gap-1">
                <label for="order_ref" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Order ref</label>
                <input type="text" name="order_ref" id="order_ref" value="{{ $filters['order_ref'] ?? '' }}" placeholder="Cari nomor order…" autocomplete="off"
                       class="min-w-[10rem] {{ $formControlClassSm }} font-mono">
            </div>
            @if($showTrackingFilter ?? false)
            <div class="flex flex-col gap-1" data-testid="omnichannel-orders-tracking-filter">
                <label for="tracking" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Resi / AWB</label>
                <input type="text" name="tracking" id="tracking" value="{{ $filters['tracking'] ?? '' }}" placeholder="Cari nomor resi…" autocomplete="off"
                       class="min-w-[10rem] {{ $formControlClassSm }} font-mono"
                       data-testid="omnichannel-orders-tracking-input">
            </div>
            @endif
            <div class="flex flex-col gap-1">
                <label for="order_status" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Platform status</label>
                <input type="text" name="order_status" id="order_status" list="order-status-options" value="{{ $filters['order_status'] ?? '' }}" placeholder="Partial match…"
                       class="{{ $formControlClassSm }}">
                <datalist id="order-status-options">
                    @foreach($statusOptions as $status)
                    <option value="{{ $status }}"></option>
                    @endforeach
                </datalist>
            </div>
            @if($showListStatusFilter)
            <div class="flex min-w-[12rem] flex-col gap-1" data-testid="omnichannel-orders-list-status-filter">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Ops / post-sell</span>
                    <button type="button"
                            class="text-[10px] font-medium text-blue-700 hover:text-blue-900 dark:text-blue-300"
                            data-testid="omnichannel-orders-list-status-clear"
                            @click="clearAllStatuses()">
                        Semua (reset)
                    </button>
                </div>
                <div class="max-h-40 overflow-y-auto rounded-lg border border-gray-200 bg-white p-2 dark:border-gray-600 dark:bg-gray-900/40">
                    @php $lastGroup = null; @endphp
                    @foreach($listStatusOptions as $option)
                    @if($lastGroup !== $option['group'])
                    @php $lastGroup = $option['group']; @endphp
                    <p class="mt-1 px-1 text-[9px] font-semibold uppercase tracking-wide text-gray-400 first:mt-0">
                        {{ $option['group'] === 'ops' ? 'Ops bucket' : 'Post-sell' }}
                    </p>
                    @endif
                    @php $statusInputId = 'omnichannel-list-status-'.$option['value']; @endphp
                    <label for="{{ $statusInputId }}" class="flex cursor-pointer items-start gap-2 rounded-md px-1 py-0.5 text-xs text-gray-800 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-800/60">
                        <input type="checkbox"
                               id="{{ $statusInputId }}"
                               name="status[]"
                               value="{{ $option['value'] }}"
                               class="mt-0.5 shrink-0 rounded border-gray-300 text-blue-700 focus:ring-blue-500"
                               x-model="selectedStatuses"
                               data-testid="omnichannel-orders-list-status-{{ $option['value'] }}">
                        <span class="select-none">{{ $option['label'] }}</span>
                    </label>
                    @endforeach
                </div>
            </div>
            @endif
            @if($showShopFilter ?? ($shopOptions->count() > 1))
            <div class="flex flex-col gap-1" data-testid="omnichannel-filter-shop-ref">
                <label for="shop_ref" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Shop</label>
                <select name="shop_ref" id="shop_ref" class="max-w-[14rem] {{ $formControlClassSm }}">
                    <option value="">Semua</option>
                    @foreach($shopOptions as $shop)
                    <option value="{{ $shop }}" @selected($filters['shop_ref'] === $shop)>{{ $shop }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            @if($showShippingAgentFilter ?? false)
            <div class="flex flex-col gap-1" data-testid="omnichannel-orders-shipping-agent-filter">
                <label for="shipping_agent" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Kurir</label>
                <select name="shipping_agent" id="shipping_agent" class="max-w-[10rem] {{ $formControlClassSm }}" data-testid="omnichannel-orders-shipping-agent-select">
                    <option value="">Semua</option>
                    @foreach($shippingAgentOptions ?? [] as $agent)
                    <option value="{{ $agent }}" @selected(($filters['shipping_agent'] ?? null) === $agent)>{{ $agent }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            @if($showAwbStateFilter ?? false)
            <div class="flex flex-col gap-1" data-testid="omnichannel-orders-awb-state-filter">
                <label for="awb_state" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">AWB</label>
                <select name="awb_state" id="awb_state" class="max-w-[11rem] {{ $formControlClassSm }}" data-testid="omnichannel-orders-awb-state-select">
                    <option value="" @selected(blank($filters['awb_state'] ?? null))>Semua</option>
                    <option value="ready" @selected(($filters['awb_state'] ?? null) === 'ready')>Siap unduh</option>
                    <option value="pending" @selected(($filters['awb_state'] ?? null) === 'pending')>Menunggu label</option>
                    <option value="none" @selected(($filters['awb_state'] ?? null) === 'none')>Belum minta AWB</option>
                    <option value="printed" @selected(($filters['awb_state'] ?? null) === 'printed')>Sudah cetak</option>
                </select>
            </div>
            @endif
            <div class="flex flex-col gap-1" data-testid="omnichannel-orders-warehouse-filter">
                <label for="warehouse_id" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Gudang</label>
                <select name="warehouse_id" id="warehouse_id" class="max-w-[14rem] {{ $formControlClassSm }}" data-testid="omnichannel-orders-warehouse-select">
                    <option value="">Semua</option>
                    @foreach($warehouseOptions as $wid => $wname)
                    <option value="{{ $wid }}" @selected((int) $filters['warehouse_id'] === (int) $wid)>{{ $wname }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex flex-col gap-1">
                <label for="per_page" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Rows / page</label>
                <select name="per_page" id="per_page" class="{{ $formControlClassSm }}">
                    @foreach([10, 25, 50, 100] as $size)
                    <option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex gap-2">
                <button type="submit" class="rounded-lg bg-blue-700 px-4 py-1.5 text-sm font-medium text-white hover:bg-blue-800">Filter</button>
                <a href="{{ route('omnichannel.orders.index', $resetQuery) }}" class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">Reset</a>
            </div>
        </form>
        <p class="mt-2 text-[10px] text-gray-500 dark:text-gray-400">
            @if(($filters['view'] ?? 'events') === 'orders')
            Rentang tanggal memfilter <span class="font-medium">Tgl order</span> marketplace (bukan last_event / webhook).
            @else
            Rentang tanggal memfilter waktu webhook diterima Aria.
            @endif
            Order ref: partial match; mengisi ini mengabaikan filter tanggal.
            @if($showTrackingFilter ?? false)
            <span class="block mt-1">Resi / AWB (<code>tracking</code>): partial match pada nomor resi (normalisasi huruf besar, spasi, dan strip).</span>
            @endif
            @if($showListStatusFilter)
            <span class="block mt-1">Ops / post-sell: pilih lebih dari satu untuk gabungan baris (OR). Kosongkan semua lalu Filter → default <span class="font-medium">Belum diproses</span>. Kartu tab di atas tetap memilih satu bucket (<code>ops_bucket</code>); gunakan checkbox untuk kombinasi.</span>
            @endif
        </p>
    </div>
</div>