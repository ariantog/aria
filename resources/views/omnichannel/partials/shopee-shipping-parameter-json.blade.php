@php
/** @var string $shippingParameterJsonUrl */
/** @var array<string, mixed>|null $shopeeShippingParameterSavedSnapshot */
$snapshotService = app(\App\Services\Marketplace\ShopeeShippingParameterSnapshot::class);
$defaultSavedEntry = $snapshotService->defaultDisplayEntry($shopeeShippingParameterSavedSnapshot ?? null);
@endphp
<div class="rounded-xl border border-amber-200 bg-amber-50/40 p-4 shadow-sm dark:border-amber-800 dark:bg-amber-950/20"
     data-testid="omnichannel-shopee-shipping-parameter-json-panel"
     x-data="{
        open: false,
        loading: false,
        loaded: false,
        liveMode: false,
        packageNumber: '',
        raw: null,
        preview: null,
        meta: null,
        error: null,
        savedSnapshot: @js($shopeeShippingParameterSavedSnapshot ?? null),
        savedDefaultEntry: @js($defaultSavedEntry),
        savedEntryForPackage(pkg) {
            const packages = this.savedSnapshot?.packages;
            if (!packages || typeof packages !== 'object') {
                return null;
            }
            const trimmed = (pkg || '').trim();
            const key = trimmed !== '' ? trimmed : '_unsplit';
            const entry = packages[key];
            return entry && typeof entry === 'object' ? entry : this.savedDefaultEntry;
        },
        applySavedEntry(entry) {
            if (!entry) {
                return;
            }
            this.meta = {
                ok: true,
                fetched_at: entry.captured_at || null,
                source: 'tersimpan_aria',
                query: entry.query || {},
                captured_via: entry.captured_via || null,
            };
            this.preview = entry.aria_ship_order_body != null
                ? JSON.stringify(entry.aria_ship_order_body, null, 2)
                : null;
            this.raw = entry.response != null ? JSON.stringify(entry.response, null, 2) : null;
            this.error = null;
            this.loaded = true;
            this.liveMode = false;
        },
        async fetchJson() {
            if (this.loading) {
                return;
            }
            this.loading = true;
            this.open = true;
            this.error = null;
            this.liveMode = true;
            try {
                let url = @js($shippingParameterJsonUrl);
                const pkg = (this.packageNumber || '').trim();
                if (pkg) {
                    url += (url.includes('?') ? '&' : '?') + 'package_number=' + encodeURIComponent(pkg);
                }
                const res = await fetch(url, {
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                if (res.status === 403) throw new Error('Tidak berizin — hanya superadmin.');
                if (res.status === 404) throw new Error('Order tidak ditemukan (404).');
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const data = await res.json();
                this.meta = {
                    ok: data.ok,
                    fetched_at: data.fetched_at,
                    source: data.source,
                    query: data.query,
                };
                this.preview = data.aria_ship_order_preview != null
                    ? JSON.stringify(data.aria_ship_order_preview, null, 2)
                    : null;
                if (!data.ok) {
                    this.error = data.error || 'API mengembalikan ok=false.';
                }
                this.raw = data.body != null ? JSON.stringify(data.body, null, 2) : null;
                this.loaded = true;
            } catch (e) {
                this.error = e?.message || 'Gagal memuat parameter pengiriman.';
            } finally {
                this.loading = false;
            }
        },
        toggle() {
            if (!this.open && !this.loaded) {
                const entry = this.savedEntryForPackage(this.packageNumber);
                if (entry) {
                    this.open = true;
                    this.applySavedEntry(entry);
                    return;
                }
                this.fetchJson();
                return;
            }
            this.open = !this.open;
        },
        reload() { this.loaded = false; return this.fetchJson(); },
        showSaved() {
            this.open = true;
            const entry = this.savedEntryForPackage(this.packageNumber);
            if (!entry) {
                this.error = 'Tidak ada snapshot tersimpan untuk package ini.';
                this.loaded = false;
                this.liveMode = false;
                return;
            }
            this.applySavedEntry(entry);
        },
     }"
     x-init="if (savedDefaultEntry) { /* saved banner visible without opening panel */ }">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100">Parameter pengiriman Shopee (maintainer)</h2>
            <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">
                <code class="text-[11px]">get_shipping_parameter</code> — alamat kurir pickup (<code class="text-[11px]">pickup.address_id</code>), terpisah dari <code class="text-[11px]">product_location_id</code> gudang fulfilment di <code class="text-[11px]">get_order_detail</code>.
            </p>
            <template x-if="savedDefaultEntry">
                <p class="mt-2 text-xs text-amber-900 dark:text-amber-200"
                   data-testid="omnichannel-shopee-shipping-parameter-saved-banner">
                    <span class="font-medium">Tersimpan di Aria</span>
                    <span x-text="savedDefaultEntry.captured_at ? ' (' + savedDefaultEntry.captured_at + ')' : ''"></span>
                    <span x-show="savedDefaultEntry.captured_via" x-cloak
                          x-text="' · via ' + savedDefaultEntry.captured_via"></span>
                    — snapshot dari Minta AWB / muat live; bukan panggilan API baru.
                </p>
            </template>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <label class="flex flex-col gap-0.5">
                <span class="text-[10px] font-medium uppercase text-gray-500">package_number (split)</span>
                <input type="text" x-model="packageNumber" placeholder="opsional"
                       class="h-9 w-40 rounded-lg border border-gray-300 bg-white px-2 text-sm dark:border-gray-600 dark:bg-gray-900"
                       data-testid="omnichannel-shopee-shipping-parameter-package-input">
            </label>
            <button type="button"
                    x-show="savedDefaultEntry"
                    x-cloak
                    @click="showSaved()"
                    class="inline-flex h-9 items-center rounded-lg border border-gray-400 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                    data-testid="omnichannel-shopee-shipping-parameter-show-saved">
                Lihat tersimpan
            </button>
            <button type="button"
                    @click="toggle()"
                    class="inline-flex h-9 items-center rounded-lg border border-amber-600 bg-white px-3 text-sm font-medium text-amber-900 hover:bg-amber-100 dark:border-amber-700 dark:bg-gray-900 dark:text-amber-100"
                    data-testid="omnichannel-shopee-shipping-parameter-load">
                <span x-show="!open">Lihat parameter pengiriman</span>
                <span x-show="open" x-cloak>Sembunyikan</span>
            </button>
            <button type="button"
                    x-show="loaded"
                    x-cloak
                    @click="reload()"
                    class="inline-flex h-9 items-center rounded-lg bg-blue-700 px-3 text-sm font-medium text-white hover:bg-blue-800"
                    data-testid="omnichannel-shopee-shipping-parameter-reload">
                Muat ulang (live API)
            </button>
        </div>
    </div>

    <div x-show="open" x-cloak class="mt-4">
        <template x-if="loading">
            <p class="text-sm text-gray-500" data-testid="omnichannel-shopee-shipping-parameter-loading">Memuat…</p>
        </template>
        <template x-if="meta && !loading">
            <p class="mb-2 text-xs text-gray-500"
               data-testid="omnichannel-shopee-shipping-parameter-meta"
               x-text="(liveMode ? 'Live API · ' : 'Tersimpan · ')
                    + 'ok=' + meta.ok
                    + ' · query=' + JSON.stringify(meta.query)
                    + (meta.fetched_at ? ' · ' + meta.fetched_at : '')
                    + (meta.captured_via ? ' · via ' + meta.captured_via : '')"></p>
        </template>
        <template x-if="error">
            <p class="text-sm text-red-600" data-testid="omnichannel-shopee-shipping-parameter-error" x-text="error"></p>
        </template>
        <template x-if="preview">
            <div>
                <p class="mb-1 text-xs font-medium text-gray-700 dark:text-gray-300">Preview body ship_order yang dipakai Aria (Minta AWB)</p>
                <pre class="mb-3 max-h-48 overflow-auto rounded-lg border border-gray-300 bg-white p-3 font-mono text-xs text-gray-800 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"
                     data-testid="omnichannel-shopee-shipping-parameter-preview" x-text="preview"></pre>
            </div>
        </template>
        <template x-if="raw">
            <div class="max-h-[32rem] overflow-auto rounded-lg border border-gray-800 bg-gray-900 p-4 font-mono text-xs text-green-300">
                <pre data-testid="omnichannel-shopee-shipping-parameter-body" x-text="raw"></pre>
            </div>
        </template>
    </div>
</div>