@extends('layouts.app')

@section('title', 'Matrix gudang marketplace')

@section('content')
@php
    require resource_path('views/partials/form-control-class-vars.php');
    $matrixShopRef = $shopRef;
@endphp

<div class="flex flex-col gap-6 p-4" data-testid="tiktok-shop-sync-matrix">
    @if($flash['success'] ?? null)
        <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950/40 dark:text-green-100">{{ $flash['success'] }}</div>
    @endif
    @if($flash['error'] ?? null)
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-100">{{ $flash['error'] }}</div>
    @endif

    <div class="flex flex-col gap-4 md:flex-row md:items-start md:justify-between">
        <div>
            <a href="{{ route('marketplace.warehouse-sync.index', ['channel' => $channel]) }}" class="mb-2 inline-block text-sm text-gray-600 hover:text-gray-900 dark:text-gray-400">← Daftar {{ $channel }}</a>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Matrix — {{ ucfirst($channel) }}</h1>
            <p class="mt-1 font-mono text-xs text-gray-600 dark:text-gray-400">shop_ref: {{ $shopRef === '_oauth' ? '—' : $shopRef }}</p>
        </div>
        @if($connectionReady)
        <form method="POST" action="{{ route('marketplace.warehouse-sync.matrix.refresh', ['channel' => $channel, 'shopRef' => $matrixShopRef]) }}">
            @csrf
            <button type="submit" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium dark:border-gray-600 dark:bg-gray-800" data-testid="tiktok-shop-sync-refresh">Refresh dari {{ $channel === 'tiktok' ? 'TikTok' : 'Shopee' }}</button>
        </form>
        @endif
    </div>

    <form method="POST" action="{{ route('marketplace.warehouse-sync.matrix.update', ['channel' => $channel, 'shopRef' => $matrixShopRef]) }}" class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="marketplace-warehouse-sync-matrix-form">
        @csrf
        @method('PATCH')
        <div class="border-b border-gray-100 px-4 py-3 dark:border-gray-700">
            <label for="shop_channel_customer_lookup" class="mb-1 block text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Customer channel (post-sell)</label>
            <p class="mb-2 text-[10px] text-gray-500 dark:text-gray-400">Penerima transaksi SELL native untuk shop_ref ini. Saran nama channel + mapping Jubelio lama (hanya bantu memilih — bukan resolver).</p>
            <input type="hidden" name="customer_id" id="shop_channel_customer_id" value="{{ (int) $shopCustomerId }}">
            <div class="max-w-xl">
                @include('jubelio.partials.lookup-combobox', [
                    'endpoint' => $customerLookupRoute,
                    'placeholder' => 'Cari customer…',
                    'hiddenField' => 'shop_channel_customer_id',
                    'hiddenEmptyValue' => '0',
                    'initialId' => $shopCustomerId,
                    'initialName' => $selectedCustomer?->name,
                    'suggestedItems' => $suggestedCustomers->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values()->all(),
                    'testId' => 'marketplace-shop-customer-select',
                ])
            </div>
            @if($suggestedCustomers->isNotEmpty())
                <p class="mt-2 text-[10px] text-gray-500 dark:text-gray-400">
                    Saran:
                    {{ $suggestedCustomers->pluck('name')->join(', ') }}
                </p>
            @endif
            @error('customer_id')<p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>@enderror
        </div>
        @if($channel === 'shopee')
        <div class="border-b border-gray-100 px-4 py-3 text-[11px] text-gray-600 dark:border-gray-700 dark:text-gray-400">
            Kolom <strong>Pickup address ID</strong> (opsional): nilai <code class="font-mono text-[10px]">address_id</code> dari Shopee
            <code class="font-mono text-[10px]">get_shipping_parameter</code> → <code class="font-mono text-[10px]">pickup.address_list[]</code>.
            Dipakai saat Minta AWB jika diisi; kosong = resolusi otomatis (filter config / current_address).
            <a href="{{ route('omnichannel.tools.shopee-logistics-api.index') }}" class="font-medium text-blue-700 hover:underline dark:text-blue-400">Logistics API tools</a>
        </div>
        @endif
        <div class="overflow-x-auto">
            <table class="w-full min-w-[48rem] text-left text-sm">
                <thead class="border-b border-gray-100 bg-gray-50 text-xs uppercase text-gray-500 dark:border-gray-700 dark:bg-gray-900/40">
                    <tr>
                        <th class="px-3 py-3">Location</th>
                        <th class="px-3 py-3">warehouse_id</th>
                        <th class="px-3 py-3">Nama platform</th>
                        @if($showCommerceColumn)
                        <th class="px-3 py-3 w-36">Commerce</th>
                        @endif
                        <th class="px-3 py-3">Gudang Aria</th>
                        @if($channel === 'shopee')
                        <th class="px-3 py-3">Pickup address ID</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach($rows as $index => $row)
                    <tr>
                        <input type="hidden" name="mappings[{{ $index }}][id]" value="{{ $row->id }}">
                        <td class="px-3 py-2 font-mono text-xs">{{ $row->platform_location_id ?: '—' }}</td>
                        <td class="px-3 py-2 font-mono text-xs">{{ $row->platform_warehouse_id }}</td>
                        <td class="px-3 py-2">{{ $row->platform_warehouse_name ?: '—' }}</td>
                        @if($showCommerceColumn)
                        <td class="px-3 py-2">
                            <select name="mappings[{{ $index }}][commerce_platform]" class="{{ $formControlClassLg }} text-sm min-w-[10rem]" data-testid="matrix-commerce-platform-select">
                                <option value="" @selected($row->commerce_platform === '')>Keduanya</option>
                                <option value="TIKTOK_SHOP" @selected($row->commerce_platform === 'TIKTOK_SHOP')>TikTok Shop</option>
                                <option value="TOKOPEDIA" @selected($row->commerce_platform === 'TOKOPEDIA')>Tokopedia</option>
                            </select>
                        </td>
                        @endif
                        <td class="px-3 py-2">
                            <select name="mappings[{{ $index }}][warehouse_id]" class="{{ $formControlClassLg }} text-sm min-w-[12rem]">
                                <option value="0">— belum dipetakan —</option>
                                @foreach($warehouses as $wh)
                                <option value="{{ $wh->id }}" @selected((int) $row->warehouse_id === (int) $wh->id)>{{ $wh->name }}</option>
                                @endforeach
                            </select>
                        </td>
                        @if($channel === 'shopee')
                        <td class="px-3 py-2">
                            <input type="number" name="mappings[{{ $index }}][pickup_address_id]" min="0" step="1"
                                   value="{{ old('mappings.'.$index.'.pickup_address_id', $row->pickup_address_id ?? '') }}"
                                   placeholder="Opsional"
                                   class="{{ $formControlClassLg }} min-w-[8rem] font-mono text-sm"
                                   data-testid="matrix-shopee-pickup-address-id">
                        </td>
                        @endif
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="flex justify-end border-t border-gray-100 px-4 py-3 dark:border-gray-700">
            <button type="submit" class="rounded-lg bg-gray-900 px-4 py-2 text-sm font-medium text-white dark:bg-gray-100 dark:text-gray-900">Simpan mapping</button>
        </div>
    </form>

    @if($channel === 'tiktok')
    <div class="rounded-xl border border-dashed border-gray-300 bg-gray-50/80 p-4 dark:border-gray-600 dark:bg-gray-900/30">
        <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Tambah baris manual</h2>
        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Tanpa refresh API — petakan <code class="font-mono">platform_warehouse_id</code> lalu simpan mapping di atas.</p>
        <form method="POST" action="{{ route('marketplace.warehouse-sync.tiktok.matrix.manual-row', ['shopRef' => $matrixShopRef]) }}" class="mt-3 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-end">
            @csrf
            <input type="hidden" name="shop_cipher" value="{{ $shopCipher }}">
            <input type="hidden" name="shop_name" value="{{ $shopName }}">
            <div class="min-w-[12rem] flex-1">
                <label for="matrix_manual_platform_warehouse_id" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">platform_warehouse_id</label>
                <input type="text" name="platform_warehouse_id" id="matrix_manual_platform_warehouse_id" required maxlength="64" class="{{ $formControlClassLg }} font-mono text-sm" data-testid="tiktok-matrix-manual-warehouse-id">
            </div>
            <div class="min-w-[12rem] flex-1">
                <label for="matrix_manual_platform_warehouse_name" class="mb-1 block text-xs font-medium text-gray-700 dark:text-gray-300">Nama platform</label>
                <input type="text" name="platform_warehouse_name" id="matrix_manual_platform_warehouse_name" maxlength="255" class="{{ $formControlClassLg }} text-sm">
            </div>
            <button type="submit" class="rounded-lg border border-gray-400 bg-white px-4 py-2 text-sm font-medium dark:border-gray-500 dark:bg-gray-800" data-testid="tiktok-matrix-manual-add">Tambah baris</button>
        </form>
    </div>
    @endif
</div>
@endsection