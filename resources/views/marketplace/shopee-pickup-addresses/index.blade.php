@extends('layouts.app')

@section('title', 'Shopee pickup address mapping')

@section('content')
@php
$breadcrumbs = [
    ['title' => 'Gudang marketplace', 'href' => route('marketplace.warehouse-sync.index', ['channel' => 'shopee'])],
    ['title' => 'Pickup address (AWB)', 'href' => route('marketplace.shopee-pickup-addresses.index')],
];
require resource_path('views/partials/form-control-class-vars.php');
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="shopee-pickup-address-mappings-page">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Shopee pickup address — AWB</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                Petakan <strong>shop</strong> + <strong>gudang Aria</strong> ke <code class="text-xs">pickup.address_id</code> dari
                <code class="text-xs">get_shipping_parameter</code>. Mapping maintainer menang atas resolusi otomatis (filter config / current_address).
            </p>
            <p class="mt-1 text-xs text-gray-500">
                Cek <code class="text-[10px]">address_id</code> lewat
                <a href="{{ route('omnichannel.tools.shopee-logistics-api.index') }}" class="font-medium text-blue-700 hover:underline dark:text-blue-400">Shopee logistics API tools</a>
                atau snapshot parameter di detail order.
            </p>
        </div>
        <a href="{{ route('marketplace.shopee-pickup-addresses.create') }}"
           class="inline-flex h-9 items-center rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
           data-testid="shopee-pickup-address-create-link">Tambah mapping</a>
    </div>

    @if($flash['success'] ?? null)
    <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-900 dark:bg-green-950/40 dark:text-green-100">{{ $flash['success'] }}</div>
    @endif
    @if($flash['error'] ?? null)
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-100">{{ $flash['error'] }}</div>
    @endif

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
        <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
            <form method="GET" action="{{ route('marketplace.shopee-pickup-addresses.index') }}" class="flex flex-wrap items-end gap-2">
                <div>
                    <label for="filter_shop_ref" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Filter shop</label>
                    <select name="shop_ref" id="filter_shop_ref" class="{{ $formControlClassSm }} mt-1 min-w-[12rem]">
                        <option value="">Semua shop</option>
                        @foreach($shopOptions as $shop)
                        <option value="{{ $shop['ref'] }}" @selected(($filters['shop_ref'] ?? '') === $shop['ref'])>
                            {{ $shop['name'] !== '' ? $shop['name'].' — ' : '' }}ref {{ $shop['ref'] }}
                        </option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:hover:bg-gray-700/50">Filter</button>
                @if(($filters['shop_ref'] ?? '') !== '')
                <a href="{{ route('marketplace.shopee-pickup-addresses.index') }}" class="h-9 rounded-lg px-3 text-sm text-gray-600 hover:underline dark:text-gray-400">Reset</a>
                @endif
            </form>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm" data-testid="shopee-pickup-address-mappings-table">
                <thead class="border-b border-gray-100 bg-gray-50 text-left text-xs font-medium uppercase text-gray-500 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-400">
                    <tr>
                        <th class="px-3 py-2">Shop</th>
                        <th class="px-3 py-2">Gudang Aria</th>
                        <th class="px-3 py-2">pickup address_id</th>
                        <th class="px-3 py-2">Catatan</th>
                        <th class="px-3 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse($mappings as $row)
                    <tr>
                        <td class="px-3 py-2">
                            <span class="font-mono text-xs">{{ $row->shop_ref }}</span>
                            @if($row->shop_name !== '')
                            <span class="mt-0.5 block text-xs text-gray-500">{{ $row->shop_name }}</span>
                            @endif
                        </td>
                        <td class="px-3 py-2">{{ $row->warehouse?->name ?? '—' }} <span class="font-mono text-[10px] text-gray-500">#{{ $row->warehouse_id }}</span></td>
                        <td class="px-3 py-2 font-mono">{{ $row->pickup_address_id }}</td>
                        <td class="px-3 py-2 text-xs text-gray-600 dark:text-gray-400">{{ $row->note !== '' ? $row->note : '—' }}</td>
                        <td class="px-3 py-2 text-right whitespace-nowrap">
                            <a href="{{ route('marketplace.shopee-pickup-addresses.edit', $row) }}" class="text-blue-700 hover:underline dark:text-blue-400">Edit</a>
                            <form method="POST" action="{{ route('marketplace.shopee-pickup-addresses.destroy', $row) }}" class="ml-3 inline"
                                  onsubmit="return confirm('Hapus mapping ini?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-red-700 hover:underline dark:text-red-400">Hapus</button>
                            </form>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="5" class="px-3 py-8 text-center text-sm text-gray-500">Belum ada mapping — tambah baris untuk memaksa address_id saat Minta AWB.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($mappings->hasPages())
        <div class="border-t border-gray-100 px-3 py-2 dark:border-gray-700">{{ $mappings->links() }}</div>
        @endif
    </div>
</div>
@endsection