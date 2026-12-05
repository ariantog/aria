@php
/** @var string $apiJsonUrl */
@endphp
<div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
     data-testid="omnichannel-marketplace-api-json-panel"
     x-data="{
        open: false,
        loading: false,
        loaded: false,
        raw: null,
        meta: null,
        error: null,
        async fetchJson(refresh) {
            if (! refresh && (this.loaded || this.loading)) {
                this.open = ! this.open;
                return;
            }
            this.loading = true;
            this.open = true;
            this.error = null;
            try {
                const url = refresh
                    ? @js($apiJsonUrl).replace(/\?.*$/, '') + '?refresh=1'
                    : @js($apiJsonUrl);
                const init = {
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                };
                if (refresh) {
                    init.method = 'POST';
                    init.headers['X-CSRF-TOKEN'] = document.querySelector('meta[name=csrf-token]')?.content ?? '';
                }
                const res = await fetch(url, init);
                if (res.status === 403) throw new Error('Tidak berizin (403).');
                if (res.status === 404) throw new Error('Order tidak ditemukan (404).');
                if (!res.ok) throw new Error('HTTP ' + res.status);
                const data = await res.json();
                this.meta = {
                    ok: data.ok,
                    fetched_at: data.fetched_at,
                    source: data.source,
                };
                if (!data.ok) {
                    this.error = data.error || 'API mengembalikan ok=false.';
                    this.raw = data.body != null ? JSON.stringify(data.body, null, 2) : null;
                } else {
                    this.raw = JSON.stringify(data.body, null, 2);
                }
                this.loaded = true;
            } catch (e) {
                this.error = e?.message || 'Gagal memuat JSON marketplace.';
            } finally {
                this.loading = false;
            }
        },
        loadJson() { return this.fetchJson(false); },
        refreshJson() { return this.fetchJson(true); },
     }">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100">Muat JSON marketplace</h2>
            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">Respons mentah API order detail (on-demand, tidak disimpan di baris channel).</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="button"
                    @click="loadJson()"
                    class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                    data-testid="omnichannel-marketplace-api-json-load">
                <span x-show="!open">Load API JSON</span>
                <span x-show="open" x-cloak>Sembunyikan</span>
            </button>
            <button type="button"
                    x-show="loaded"
                    x-cloak
                    @click="refreshJson()"
                    class="inline-flex h-9 items-center rounded-lg bg-blue-700 px-3 text-sm font-medium text-white hover:bg-blue-800"
                    data-testid="omnichannel-marketplace-api-json-refresh">
                Ambil ulang dari API
            </button>
        </div>
    </div>

    <div x-show="open" x-cloak class="mt-4">
        <template x-if="loading">
            <p class="text-sm text-gray-500" data-testid="omnichannel-marketplace-api-json-loading">Memuat JSON…</p>
        </template>
        <template x-if="meta && !loading">
            <p class="mb-2 text-xs text-gray-500"
               data-testid="omnichannel-marketplace-api-json-meta"
               x-text="'ok=' + meta.ok + ' · source=' + meta.source + (meta.fetched_at ? ' · ' + meta.fetched_at : '')"></p>
        </template>
        <template x-if="error">
            <p class="text-sm text-red-600" data-testid="omnichannel-marketplace-api-json-error" x-text="error"></p>
        </template>
        <template x-if="raw">
            <div class="max-h-[32rem] overflow-auto rounded-lg border border-gray-800 bg-gray-900 p-4 font-mono text-xs text-green-300">
                <pre data-testid="omnichannel-marketplace-api-json-body" x-text="raw"></pre>
            </div>
        </template>
    </div>
</div>