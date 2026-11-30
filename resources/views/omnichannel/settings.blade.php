@extends('layouts.app')

@section('title', 'Omnichannel — Settings')

@section('content')
@php
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.settings.index')],
    ['title' => 'Settings', 'href' => route('omnichannel.settings.index')],
];
$tabs = [
    'connections' => 'Connections',
    'warehouse' => 'Warehouse mapping',
    'fulfillment' => 'Fulfillment',
    'low-stock' => 'Low stock (Shopee)',
    'listing-sync' => 'Listing sync audit',
];
$postSellGateSelected = old(
    'post_sell_gate',
    in_array($postSellGateStored ?? '', ['shipped', 'awb_printed'], true)
        ? $postSellGateStored
        : ($postSellGateEffective ?? 'shipped'),
);
    require resource_path('views/partials/form-control-class-vars.php');
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-settings-page">
    <div>
        <h1 class="text-2xl font-bold text-gray-900">Omnichannel — Settings</h1>
        <p class="mt-1 text-sm text-gray-600">Konfigurasi saluran, mapping gudang, dan kebijakan stok rendah (read-only / stored — tanpa push stok otomatis di v1).</p>
    </div>

    @if(($flash['success'] ?? null))
    <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ $flash['success'] }}</div>
    @endif
    @if(($flash['error'] ?? null))
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $flash['error'] }}</div>
    @endif

    <div class="flex flex-wrap gap-2 border-b border-gray-200 pb-2 dark:border-gray-700" data-testid="omnichannel-settings-tabs">
        @foreach($tabs as $tabKey => $tabLabel)
        <a href="{{ route('omnichannel.settings.index', ['tab' => $tabKey]) }}"
           class="rounded-lg px-3 py-2 text-sm font-medium transition-colors {{ $tab === $tabKey ? 'bg-gray-900 text-white dark:bg-gray-100 dark:text-gray-900' : 'text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-700/50' }}">
            {{ $tabLabel }}
        </a>
        @endforeach
    </div>

    @if($tab === 'connections')
    <div class="grid gap-4 md:grid-cols-3" data-testid="omnichannel-settings-connections">
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
            <p class="text-xs font-semibold uppercase text-gray-500">Shopee Admin OAuth</p>
            <p class="mt-2 text-lg font-semibold {{ ($shopeeAdminConnection['has_token'] ?? false) && !($shopeeAdminConnection['is_expired'] ?? true) ? 'text-green-700' : 'text-red-700' }}">
                {{ ($shopeeAdminConnection['has_token'] ?? false) ? (($shopeeAdminConnection['is_expired'] ?? false) ? 'Kedaluwarsa' : 'Terhubung') : 'Belum authorize' }}
            </p>
            <p class="mt-1 text-xs text-gray-500">Partner / push config: {{ $shopeePushConfigured ? 'OK' : 'belum' }}</p>
            @php
                $shopeeAuthorizedIds = $shopeeAdminConnection['authorized_shop_ids'] ?? [];
                $shopeeIdList = $shopeeAdminConnection['shop_id_list'] ?? [];
            @endphp
            @if($shopeeAuthorizedIds !== [])
            <p class="mt-2 text-xs text-gray-600">
                Shop ID terotorisasi:
                <span class="font-mono">{{ implode(', ', array_map('strval', $shopeeAuthorizedIds)) }}</span>
            </p>
            @endif
            @if(is_array($shopeeIdList) && $shopeeIdList !== [] && count($shopeeIdList) !== count($shopeeAuthorizedIds))
            <p class="mt-1 text-xs text-gray-500">shop_id_list (authorize terakhir): <span class="font-mono">{{ implode(', ', array_map('strval', $shopeeIdList)) }}</span></p>
            @endif
            @if(filled($shopeeAdminConnection['main_account_id'] ?? null))
            <p class="mt-1 text-xs text-gray-500">Main account: <span class="font-mono">{{ $shopeeAdminConnection['main_account_id'] }}</span></p>
            @endif
            @if(filled($shopeeAdminConnection['last_oauth_callback_at'] ?? null))
            <p class="mt-1 text-xs text-gray-500">Callback terakhir {{ $shopeeAdminConnection['last_oauth_callback_at'] }}
                @if(is_array($shopeeAdminConnection['last_oauth_callback_query'] ?? null))
                · query: <code class="text-[10px]">{{ json_encode($shopeeAdminConnection['last_oauth_callback_query']) }}</code>
                @endif
            </p>
            @endif
            <p class="mt-1 text-xs text-amber-800">Direct Shop (MY): authorize lewat <strong>Main account</strong> — pilih Main + Direct; ID muncul di sini setelah redirect.</p>
            <a href="{{ route('shopee-admin.authorize', ['return' => 'omnichannel']) }}"
               class="mt-3 inline-flex rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">Reconnect Shopee Admin</a>
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
            <p class="text-xs font-semibold uppercase text-gray-500">Shopee Stock OAuth</p>
            <p class="mt-2 text-lg font-semibold {{ ($shopeeStockConnection['has_token'] ?? false) ? 'text-green-700' : 'text-gray-600' }}">
                {{ ($shopeeStockConnection['configured'] ?? false) ? 'Configured' : 'Env belum lengkap' }}
            </p>
            @if($canShopeeSync)
            <a href="{{ route('shopee.sync.authorize') }}"
               class="mt-3 inline-flex rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">Reconnect stock shop</a>
            @endif
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
            <p class="text-xs font-semibold uppercase text-gray-500">TikTok Shop OAuth</p>
            <p class="mt-2 text-lg font-semibold {{ ($tiktokOAuthConnection['has_token'] ?? false) && !($tiktokOAuthConnection['is_expired'] ?? true) ? 'text-green-700' : 'text-red-700' }}">
                {{ ($tiktokOAuthConnection['has_token'] ?? false) ? (($tiktokOAuthConnection['is_expired'] ?? false) ? 'Kedaluwarsa' : 'Terhubung') : 'Belum authorize' }}
            </p>
            <p class="mt-1 text-xs text-gray-500">
                App key: {{ $tiktokAppConfigured ? 'OK' : 'belum' }}@if($tiktokAppKeyHint) ({{ $tiktokAppKeyHint }})@endif
                · driver: {{ $tiktokDriver }}
                · Webhook inbox: {{ $tiktokWebhookInbox ? 'on' : 'off' }}
            </p>
            <a href="{{ route('tiktok-shop.authorize', ['return' => 'omnichannel']) }}"
               class="mt-3 inline-flex rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
               data-testid="tiktok-shop-authorize-button">Authorize TikTok Shop</a>
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
            <p class="text-xs font-semibold uppercase text-gray-500">Tokopedia storefront</p>
            <p class="mt-2 text-sm text-gray-600">TikTok Partner webhooks (Orders). Mapping gudang di tab Warehouse; Jubelio tetap untuk hub terpusat.</p>
            <a href="{{ route('omnichannel.settings.index', ['tab' => 'warehouse']) }}"
               class="mt-3 inline-flex rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">Buka warehouse mapping</a>
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50 md:col-span-2">
            <p class="text-xs font-semibold uppercase text-gray-500">Jubelio API</p>
            <p class="mt-2 text-lg font-semibold {{ ($jubelioConnection['has_token'] ?? false) && !($jubelioConnection['is_expired'] ?? true) ? 'text-green-700' : 'text-red-700' }}">
                {{ $jubelioActive ? 'Aktif' : 'Nonaktif (env)' }} ·
                {{ ($jubelioConnection['has_token'] ?? false) ? 'Token ada' : 'Tanpa token' }}
            </p>
            <a href="{{ route('jubelio.token.index') }}"
               class="mt-3 inline-flex rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">Buka halaman Koneksi Jubelio</a>
        </div>
    </div>
    @elseif($tab === 'warehouse')
    <div class="space-y-6" data-testid="omnichannel-settings-warehouse">
        <section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-gray-900">Jubelio warehouse map</h2>
                @if($canJubelioSync)
                <a href="{{ route('jubelio.sync.index') }}" class="text-xs font-medium text-blue-700 hover:underline">Kelola penuh →</a>
                @else
                <span class="text-xs text-gray-500">Perlu permission <code>jubelio-sync</code></span>
                @endif
            </div>
            @if(!$canJubelioSync)
            <p class="mt-3 text-sm text-gray-500">Anda tidak memiliki akses edit mapping Jubelio.</p>
            @elseif($jubelioSyncRows->isEmpty())
            <p class="mt-3 text-sm text-gray-500">Belum ada baris jubeliosyncs.</p>
            @else
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-gray-100 text-[10px] uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pr-2">Lokasi Jubelio</th>
                            <th class="py-2 pr-2">Gudang Aria</th>
                            <th class="py-2">Customer</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-50">
                        @foreach($jubelioSyncRows as $sync)
                        <tr>
                            <td class="py-2 pr-2">{{ $sync->jubelio_location_name }} ({{ $sync->jubelio_location_id }})</td>
                            <td class="py-2 pr-2">{{ $sync->warehouse->name ?? $sync->warehouse_id }}</td>
                            <td class="py-2">{{ $sync->customer->name ?? '—' }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </section>

        <section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-gray-900">Shopee warehouse map</h2>
                @if($canShopeeSync)
                <span class="flex gap-3 text-xs font-medium">
                    <a href="{{ route('shopee.flexi.index') }}" class="text-orange-700 hover:underline">FLEXI shops (shop_id → prefix)</a>
                    <a href="{{ route('shopee.sync.index') }}" class="text-blue-700 hover:underline">Warehouse map →</a>
                </span>
                @else
                <span class="text-xs text-gray-500">Perlu permission <code>shopee-stock-sync</code></span>
                @endif
            </div>
            @if(!$canShopeeSync)
            <p class="mt-3 text-sm text-gray-500">Anda tidak memiliki akses edit mapping Shopee.</p>
            @elseif($shopeeSyncRows->isEmpty())
            <p class="mt-3 text-sm text-gray-500">Belum ada baris shopee_syncs.</p>
            @else
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-gray-100 text-[10px] uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pr-2">Shopee WH</th>
                            <th class="py-2">Gudang Aria</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-50">
                        @foreach($shopeeSyncRows as $sync)
                        <tr>
                            <td class="py-2 pr-2">{{ $sync->shopee_warehouse_name ?? $sync->shopee_location_id }}</td>
                            <td class="py-2">{{ $sync->warehouse->name ?? $sync->warehouse_id }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </section>

        <section id="omnichannel-settings-flexi-staging" class="rounded-xl border border-orange-200 bg-orange-50/30 p-4 shadow-sm dark:border-orange-800/50 dark:bg-orange-950/20" data-testid="omnichannel-settings-flexi-staging">
            <h2 class="text-sm font-semibold text-gray-900">Shopee FLEXI — gudang staging (shared)</h2>
            <p class="mt-2 text-sm text-gray-600">
                Satu gudang fisik untuk alur MOVE → SELL semua shop FLEXI Malaysia/export. Disimpan di <code class="text-xs">omnichannel_settings</code>
                (kolom generik <code class="text-xs">key</code>/<code class="text-xs">value</code> — tidak ada migrasi terpisah untuk FLEXI; nilai ditulis saat Simpan di halaman ini setelah migrasi tabel <code class="text-xs">omnichannel_settings</code> ada di prod).
            </p>
            @if(! $settingsTableExists)
            <p class="mt-4 text-sm text-amber-800">
                Tabel <code>omnichannel_settings</code> belum ada. Jika baris migrasi <code>2026_11_22_100000_create_omnichannel_settings_table</code> sudah tercatat di prod tetapi form ini tetap kosong, jalankan sekali:
                <code class="mt-1 block text-xs">php artisan migrate --path=database/migrations/2026_11_23_120000_install_omnichannel_settings_table.php --force</code>
                Tidak ada migrasi terpisah untuk FLEXI — hanya tabel ini; pilih gudang lalu <strong>Simpan</strong>.
            </p>
            @else
            <form method="post" action="{{ route('omnichannel.settings.flexi-staging.update') }}" class="mt-4 space-y-3 rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800/80">
                @csrf
                <div>
                    <label for="flexi_staging_warehouse_id" class="mb-1 block text-xs font-medium text-gray-600">Gudang staging</label>
                    <select name="flexi_staging_warehouse_id" id="flexi_staging_warehouse_id"
                            class="w-full max-w-md {{ $formControlClassSm }}"
                            @disabled(! $canEditLowStock)>
                        <option value="0" @selected((int) old('flexi_staging_warehouse_id', $flexiStagingWarehouseId) === 0)>— Belum dipilih —</option>
                        @foreach($physicalWarehouses as $wh)
                        <option value="{{ $wh->id }}"
                                @selected((int) old('flexi_staging_warehouse_id', $flexiStagingWarehouseId) === (int) $wh->id)>
                            #{{ $wh->id }} — {{ $wh->name }}
                            @if($wh->arrangement_enabled)
                            (arrangement)
                            @endif
                        </option>
                        @endforeach
                    </select>
                    @error('flexi_staging_warehouse_id')
                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                    @enderror
                </div>
                @if($canEditLowStock)
                <button type="submit" class="rounded-md bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800" data-testid="omnichannel-flexi-staging-save">Simpan gudang staging FLEXI</button>
                @else
                <p class="text-xs text-gray-500">Perlu permission <code>omnichannel-settings-edit</code> atau superadmin.</p>
                @endif
            </form>
            @endif
        </section>

        <section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-gray-900">TikTok Shop / Tokopedia (Partner)</h2>
                @if($canTiktokSync)
                <a href="{{ route('tiktok-shop.sync.index') }}" class="text-xs font-medium text-blue-700 hover:underline">Kelola penuh →</a>
                @else
                <span class="text-xs text-gray-500">Perlu <code>tiktok-shop-sync</code> atau <code>omnichannel-settings-edit</code></span>
                @endif
            </div>
            <p class="mt-2 text-sm text-gray-600">
                Petakan <code class="text-xs">shop_id</code> webhook TikTok ke gudang Aria. Tokopedia storefront di Orders memakai vocabulary yang sama; filter channel <strong>Tokopedia (TikTok Partner)</strong>.
            </p>
            @if(!$canTiktokSync)
            <p class="mt-3 text-sm text-gray-500">Anda tidak memiliki akses edit mapping TikTok.</p>
            @elseif($tiktokSyncRows->isEmpty())
            <p class="mt-3 text-sm text-gray-500">Belum ada baris <code>tiktok_shop_syncs</code>.</p>
            @else
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-gray-100 text-[10px] uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pr-2">shop_ref</th>
                            <th class="py-2 pr-2">Nama</th>
                            <th class="py-2">Gudang Aria</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-50">
                        @foreach($tiktokSyncRows as $sync)
                        <tr>
                            <td class="py-2 pr-2 font-mono text-[11px]">{{ $sync->shop_ref }}</td>
                            <td class="py-2 pr-2">{{ $sync->shop_name ?: '—' }}</td>
                            <td class="py-2">{{ $sync->warehouse->name ?? $sync->warehouse_id }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </section>

        <section id="tokopedia-via-jubelio" class="rounded-xl border border-amber-200 bg-amber-50/40 p-4 shadow-sm dark:border-amber-800/50 dark:bg-amber-950/20" data-testid="omnichannel-settings-tokopedia">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-gray-900">Tokopedia / channel lain (via Jubelio)</h2>
                @if($canJubelioSync)
                <a href="{{ route('jubelio.sync.index', ['store' => 'tokopedia']) }}"
                   class="text-xs font-medium text-blue-700 hover:underline">Jubelio warehouse map → Tokopedia</a>
                @endif
            </div>
            <p class="mt-2 text-sm text-gray-600">
                Order hub Jubelio (bukan storefront Partner di atas). Pastikan baris <code class="text-xs">jubeliosyncs</code> dengan nama store mengandung &quot;Tokopedia&quot;
                terpetakan ke gudang + customer yang benar (resi scan: <code class="text-xs">config/jubelio_resi_scan.php</code>).
            </p>
            @if($tokopediaSyncRows->isNotEmpty())
            <div class="mt-3 overflow-x-auto rounded-lg border border-amber-100 bg-white dark:border-amber-900/50 dark:bg-gray-800/50">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-gray-100 text-[10px] uppercase text-gray-500">
                        <tr>
                            <th class="py-2 pl-3 pr-2">Jubelio store</th>
                            <th class="py-2 pr-2">store_id</th>
                            <th class="py-2 pr-2">Lokasi</th>
                            <th class="py-2 pr-2">Gudang Aria</th>
                            <th class="py-2 pr-3">Customer</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-50">
                        @foreach($tokopediaSyncRows as $sync)
                        <tr class="bg-amber-50/30">
                            <td class="py-2 pl-3 pr-2 font-medium">{{ $sync->jubelio_store_name }}</td>
                            <td class="py-2 pr-2 font-mono text-[11px]">{{ $sync->jubelio_store_id }}</td>
                            <td class="py-2 pr-2">{{ $sync->jubelio_location_name }}</td>
                            <td class="py-2 pr-2">{{ $sync->warehouse->name ?? $sync->warehouse_id }}</td>
                            <td class="py-2 pr-3">{{ $sync->customer->name ?? '—' }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @else
            <p class="mt-3 text-sm text-gray-500">Belum ada baris jubeliosyncs yang namanya mengandung &quot;Tokopedia&quot;.</p>
            @endif

            @if($settingsTableExists)
            <form method="post" action="{{ route('omnichannel.settings.tokopedia.update') }}" class="mt-4 space-y-3 rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800/80">
                @csrf
                <p class="text-[10px] font-semibold uppercase text-gray-500">Checklist maintainer (opsional)</p>
                <div>
                    <label for="tokopedia_store_id" class="mb-1 block text-xs font-medium text-gray-600">Tokopedia store id (referensi)</label>
                    <input type="text" name="tokopedia_store_id" id="tokopedia_store_id" maxlength="64"
                           value="{{ old('tokopedia_store_id', $tokopediaStoreId) }}"
                           class="w-full max-w-md {{ $formControlClassSm }}"
                           @disabled(! $canEditLowStock)>
                </div>
                <div>
                    <label for="tokopedia_notes" class="mb-1 block text-xs font-medium text-gray-600">Catatan</label>
                    <textarea name="tokopedia_notes" id="tokopedia_notes" rows="3" maxlength="2000"
                              class="w-full {{ $formControlClass }}"
                              @disabled(! $canEditLowStock)>{{ old('tokopedia_notes', $tokopediaNotes) }}</textarea>
                </div>
                @if($canEditLowStock)
                <button type="submit" class="rounded-md bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800">Simpan catatan Tokopedia</button>
                @else
                <p class="text-xs text-gray-500">Perlu permission <code>omnichannel-settings-edit</code> atau superadmin.</p>
                @endif
            </form>
            @endif
        </section>
    </div>
    @elseif($tab === 'fulfillment')
    <div class="max-w-2xl space-y-4" data-testid="omnichannel-settings-fulfillment">
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('omnichannel.settings.cutover-checklist-pdf') }}"
               class="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-sm font-medium text-blue-900 hover:bg-blue-100"
               data-testid="omnichannel-settings-download-cutover-checklist-pdf">Unduh panduan cek cutover (PDF)</a>
        </div>
        <section id="omnichannel-settings-post-sell-gate" class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
            <h2 class="text-sm font-semibold text-gray-900">Native post SELL — eligibility gate</h2>
            <p class="mt-2 text-sm text-gray-600">
                Mengontrol kapan <code class="text-xs">omnichannel:post-shipped-orders</code> boleh memposting transaksi SELL dari
                <code class="text-xs">marketplace_channel_orders</code>. Master enable tetap di env
                <code class="text-xs">OMNICHANNEL_POST_SELLS</code> / dry-run (tetap opt-in, tidak diaktifkan otomatis).
            </p>
            <p class="mt-2 text-xs text-gray-500">
                Cutover native fulfillment (2026-11-30): <strong>Shipped (platform)</strong> disarankan — deduct akuntansi mengikuti sinyal shipped marketplace, bukan cetak AWB di Aria. Tab ready-to-ship / AWB tetap alur ops saja.
            </p>
            <p class="mt-2 text-xs text-gray-500">
                Nilai efektif saat ini: <strong class="font-mono">{{ $postSellGateEffective ?? 'shipped' }}</strong>.
                @if(! in_array($postSellGateStored ?? '', ['shipped', 'awb_printed'], true))
                Belum disimpan di UI — memakai default env/config (<code class="text-xs">OMNICHANNEL_POST_SELL_GATE</code> = <span class="font-mono">{{ $configPostSellGate ?? 'shipped' }}</span>).
                @else
                Tersimpan di <code class="text-xs">omnichannel_settings</code> (mengoverride env).
                @endif
            </p>
            @if(! $settingsTableExists)
            <p class="mt-4 text-sm text-amber-800">
                Tabel <code>omnichannel_settings</code> belum ada. Jalankan migrasi install sebelum menyimpan gate dari UI.
            </p>
            @else
            <form method="post" action="{{ route('omnichannel.settings.post-sell-gate.update') }}" class="mt-4 space-y-4">
                @csrf
                <fieldset class="space-y-3" @disabled(! $canEditLowStock)>
                    <legend class="sr-only">Post-sell gate</legend>
                    <label @class([
                        'flex cursor-pointer gap-3 rounded-lg border p-3 hover:bg-gray-50 dark:hover:bg-gray-700/40',
                        'border-blue-300 bg-blue-50/50 ring-1 ring-blue-200 dark:border-blue-700 dark:bg-blue-950/20' => $postSellGateSelected === 'shipped',
                        'border-gray-200 dark:border-gray-600' => $postSellGateSelected !== 'shipped',
                    ])>
                        <input type="radio" name="post_sell_gate" value="shipped" class="mt-1"
                               @checked($postSellGateSelected === 'shipped')
                               data-testid="omnichannel-post-sell-gate-shipped">
                        <span>
                            <span class="block text-sm font-medium text-gray-900">
                                Shipped (platform)
                                <span class="ml-1 rounded bg-blue-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-blue-800 dark:bg-blue-900/50 dark:text-blue-200">Disarankan</span>
                            </span>
                            <span class="mt-1 block text-xs text-gray-600">
                                Order sudah masuk bucket <strong>in transit</strong> atau <strong>completed</strong> (status map webhook Shopee / TikTok / Tokopedia).
                                <strong>Tidak</strong> mewajibkan kolom <code class="text-xs">awb_printed_at</code>. Default env, seeder, dan cutover native SELL memakai opsi ini.
                            </span>
                        </span>
                    </label>
                    <label @class([
                        'flex cursor-pointer gap-3 rounded-lg border p-3 hover:bg-gray-50 dark:hover:bg-gray-700/40',
                        'border-gray-300 bg-gray-50/80 dark:border-gray-600 dark:bg-gray-800/40' => $postSellGateSelected === 'awb_printed',
                        'border-gray-200 dark:border-gray-600' => $postSellGateSelected !== 'awb_printed',
                    ])>
                        <input type="radio" name="post_sell_gate" value="awb_printed" class="mt-1"
                               @checked($postSellGateSelected === 'awb_printed')
                               data-testid="omnichannel-post-sell-gate-awb">
                        <span>
                            <span class="block text-sm font-medium text-gray-900">AWB printed (Aria)</span>
                            <span class="mt-1 block text-xs text-gray-600">
                                Setelah bulk AWB di Aria — wajib <code class="text-xs">awb_printed_at</code> terisi dan bukan cancelled/unprocessed.
                                Opsional jika tim ingin deduct mengikuti cetak label internal, bukan sinyal platform.
                            </span>
                        </span>
                    </label>
                </fieldset>
                @error('post_sell_gate')
                <p class="text-xs text-red-600">{{ $message }}</p>
                @enderror
                @if($canEditLowStock)
                <button type="submit" class="rounded-md bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800" data-testid="omnichannel-post-sell-gate-save">Simpan gate</button>
                @else
                <p class="text-xs text-gray-500">Perlu permission <code>omnichannel-settings-edit</code> atau superadmin.</p>
                @endif
            </form>
            @endif
        </section>
    </div>
    @elseif($tab === 'low-stock')
    <div class="max-w-lg rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-settings-low-stock">
        <h2 class="text-sm font-semibold text-gray-900">Kebijakan stok rendah Shopee (v1)</h2>
        <p class="mt-2 text-sm text-gray-600">
            Simpan threshold <strong>X</strong>: bila qty listing Shopee &lt; X, kebijakan ini berlaku untuk runbook ops.
            <strong>Tidak ada push stok otomatis</strong> dari halaman ini (hanya penyimpanan threshold).
        </p>
        @if(! $settingsTableExists)
        <p class="mt-4 text-sm text-amber-800">
            Tabel <code>omnichannel_settings</code> belum ada. Jika <code>2026_11_22_100000_create_omnichannel_settings_table</code> sudah tercatat di prod, jalankan:
            <code class="mt-1 block text-xs">php artisan migrate --path=database/migrations/2026_11_23_120000_install_omnichannel_settings_table.php --force</code>
            Threshold disimpan dengan <strong>Simpan</strong> setelah tabel ada (bukan env / migrasi terpisah).
        </p>
        @else
        <form method="post" action="{{ route('omnichannel.settings.low-stock.update') }}" class="mt-4 space-y-3">
            @csrf
            <div>
                <label for="shopee_low_stock_threshold" class="mb-1 block text-xs font-medium text-gray-600">Threshold X (integer ≥ 0)</label>
                <input type="number" name="shopee_low_stock_threshold" id="shopee_low_stock_threshold" min="0" max="999999"
                       value="{{ old('shopee_low_stock_threshold', $lowStockThreshold) }}"
                       class="w-full {{ $formControlClassSm }}"
                       @disabled(! $canEditLowStock)>
                @error('shopee_low_stock_threshold')
                <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>
            @if($canEditLowStock)
            <button type="submit" class="rounded-md bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800" data-testid="omnichannel-low-stock-save">Simpan</button>
            @else
            <p class="text-xs text-gray-500">Perlu permission <code>omnichannel-settings-edit</code> atau superadmin.</p>
            @endif
        </form>
        @endif
    </div>
    @endif

    @if($tab === 'listing-sync')
        @include('omnichannel.partials.settings-listing-sync')
    @endif
</div>
@endsection