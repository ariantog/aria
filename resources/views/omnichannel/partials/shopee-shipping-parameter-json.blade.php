@php
/** @var string $shippingParameterJsonUrl */
@endphp
<div class="rounded-xl border border-amber-200 bg-amber-50/40 p-4 shadow-sm dark:border-amber-800 dark:bg-amber-950/20"
     data-testid="omnichannel-shopee-shipping-parameter-json-panel"
     x-data="{
        open: false,
        loading: false,
        loaded: false,
        packageNumber: '',
        raw: null,
        preview: null,
        meta: null,
        error: null,
        async fetchJson() {
            if (this.loading) {
                return;
            }
            this.loading = true;
            this.open = true;
            this.error = null;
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
                this.fetchJson();
                return;
            }
            this.open = !this.open;
        },
        reload() { this.loaded = false; return this.fetchJson(); },
     }">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100">Parameter pengiriman Shopee (maintainer)</h2>
            <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">
                <code class="text-[11px]">get_shipping_parameter</code> — alamat kurir pickup (<code class="text-[11px]">pickup.address_id</code>), terpisah dari <code class="text-[11px]">product_location_id</code> gudang fulfilment di <code class="text-[11px]">get_order_detail</code>.
            </p>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <label class="flex flex-col gap-0.5">
                <span class="text-[10px] font-medium uppercase text-gray-500">package_number (split)</span>
                <input type="text" x-model="packageNumber" placeholder="opsional"
                       class="h-9 w-40 rounded-lg border border-gray-300 bg-white px-2 text-sm dark:border-gray-600 dark:bg-gray-900"
                       data-testid="omnichannel-shopee-shipping-parameter-package-input">
            </label>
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
                Muat ulang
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
               x-text="'ok=' + meta.ok + ' · query=' + JSON.stringify(meta.query) + (meta.fetched_at ? ' · ' + meta.fetched_at : '')"></p>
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