@extends('layouts.app')

@section('title', $isEdit ? 'Edit pickup address mapping' : 'Tambah pickup address mapping')

@section('content')
@php
$breadcrumbs = [
    ['title' => 'Gudang marketplace', 'href' => route('marketplace.warehouse-sync.index', ['channel' => 'shopee'])],
    ['title' => 'Pickup address', 'href' => route('marketplace.shopee-pickup-addresses.index')],
    ['title' => $isEdit ? 'Edit' : 'Tambah', 'href' => $isEdit ? route('marketplace.shopee-pickup-addresses.edit', $mapping) : route('marketplace.shopee-pickup-addresses.create')],
];
require resource_path('views/partials/form-control-class-vars.php');
$shopRefOld = old('shop_ref', $mapping->shop_ref ?? '');
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="shopee-pickup-address-mapping-form-page">
    <div>
        <a href="{{ route('marketplace.shopee-pickup-addresses.index') }}" class="text-sm text-gray-600 hover:text-gray-900 dark:text-gray-400">← Daftar mapping</a>
        <h1 class="mt-2 text-2xl font-bold text-gray-900 dark:text-gray-100">{{ $isEdit ? 'Edit' : 'Tambah' }} pickup address</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Shop ref = ID shop Shopee (sama dengan kolom shop_ref di matrix gudang).</p>
    </div>

    @if($flash['error'] ?? null)
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $flash['error'] }}</div>
    @endif

    <div class="max-w-xl rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
        <form method="POST"
              action="{{ $isEdit ? route('marketplace.shopee-pickup-addresses.update', $mapping) : route('marketplace.shopee-pickup-addresses.store') }}"
              class="space-y-4"
              data-testid="shopee-pickup-address-mapping-form">
            @csrf
            @if($isEdit)
            @method('PATCH')
            @endif

            <div>
                <label for="shop_ref" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Shop</label>
                @if($shopOptions !== [])
                <select name="shop_ref" id="shop_ref" required class="{{ $formControlClassSm }} mt-1 w-full" data-testid="shopee-pickup-shop-ref">
                    <option value="">— Pilih shop —</option>
                    @foreach($shopOptions as $shop)
                    <option value="{{ $shop['ref'] }}" @selected($shopRefOld === $shop['ref'])>
                        {{ $shop['name'] !== '' ? $shop['name'].' — ' : '' }}ref {{ $shop['ref'] }}
                    </option>
                    @endforeach
                </select>
                @else
                <input type="text" name="shop_ref" id="shop_ref" value="{{ $shopRefOld }}" required maxlength="64"
                       class="{{ $formControlClassSm }} mt-1 w-full font-mono" placeholder="Shop ID Shopee" data-testid="shopee-pickup-shop-ref">
                @endif
                @error('shop_ref')<p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="shop_name" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Nama shop (opsional)</label>
                <input type="text" name="shop_name" id="shop_name" value="{{ old('shop_name', $mapping->shop_name ?? '') }}" maxlength="255"
                       class="{{ $formControlClassSm }} mt-1 w-full">
                @error('shop_name')<p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="warehouse_id" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Gudang Aria</label>
                <select name="warehouse_id" id="warehouse_id" required class="{{ $formControlClassSm }} mt-1 w-full" data-testid="shopee-pickup-aria-warehouse">
                    <option value="">— Pilih gudang —</option>
                    @foreach($warehouses as $wh)
                    <option value="{{ $wh->id }}" @selected((int) old('warehouse_id', $mapping->warehouse_id ?? 0) === (int) $wh->id)>{{ $wh->name }}</option>
                    @endforeach
                </select>
                @error('warehouse_id')<p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="pickup_address_id" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Shopee pickup address_id</label>
                <input type="number" name="pickup_address_id" id="pickup_address_id" min="1" required
                       value="{{ old('pickup_address_id', $mapping->pickup_address_id ?? '') }}"
                       class="{{ $formControlClassSm }} mt-1 w-full font-mono" data-testid="shopee-pickup-address-id">
                @error('pickup_address_id')<p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>

            <div>
                <label for="note" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Catatan (opsional)</label>
                <input type="text" name="note" id="note" value="{{ old('note', $mapping->note ?? '') }}" maxlength="255"
                       class="{{ $formControlClassSm }} mt-1 w-full" placeholder="Contoh: pickup WTC bukan default CITOS">
                @error('note')<p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>

            <div class="flex gap-2 pt-2">
                <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="shopee-pickup-address-submit">Simpan</button>
                <a href="{{ route('marketplace.shopee-pickup-addresses.index') }}" class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm dark:border-gray-600 dark:bg-gray-800">Batal</a>
            </div>
        </form>
    </div>
</div>
@endsection