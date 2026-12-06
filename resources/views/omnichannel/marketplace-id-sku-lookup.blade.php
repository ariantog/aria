@extends('layouts.app')

@section('title', 'Omnichannel — Cari SKU dari ID marketplace')

@section('content')
@php
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => 'orders'])],
    ['title' => 'Item links', 'href' => route('omnichannel.item-links.index')],
    ['title' => 'Cari SKU (ID marketplace)', 'href' => route('omnichannel.marketplace-id-sku-lookup.index')],
];
require resource_path('views/partials/form-control-class-vars.php');
$rows = $result['rows'] ?? [];
$hints = $result['hints'] ?? [];
$mode = $result['mode'] ?? 'empty';
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-marketplace-id-sku-lookup-page">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100" data-testid="omnichannel-marketplace-id-sku-lookup-title">Cari SKU Aria dari ID marketplace</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            Maintainer: cari <strong>items.code</strong> dari ID Shopee atau TikTok Shop yang tersimpan di
            <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">item_marketplace_links</code>
            (dan kolom legacy di <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">items</code> jika belum ada baris link).
            Bukan <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">jubelio_item_id</code>.
        </p>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
            <a href="{{ route('omnichannel.item-links.index') }}" class="text-blue-700 hover:underline dark:text-blue-400">Item links</a>
            · Satu angka = cocokkan ke <em>item_id</em>, <em>model_id</em> Shopee, atau <em>product_id</em> / <em>sku_id</em> TikTok.
            · Pasangan: <span class="font-mono">12345/67890</span> (Shopee item/model atau TikTok product/sku).
        </p>
    </div>

    @if(! $tableReady)
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40" data-testid="omnichannel-marketplace-id-sku-lookup-table-warn">
        Tabel <code class="text-xs">item_marketplace_links</code> belum ada di DB ini — hanya kolom legacy <code class="text-xs">items.*</code> yang dipakai.
    </div>
    @endif

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-marketplace-id-sku-lookup-form-card">
        <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
            <span class="text-sm font-medium text-gray-700 dark:text-gray-200">ID marketplace</span>
        </div>
        <form method="get" action="{{ route('omnichannel.marketplace-id-sku-lookup.index') }}" class="flex flex-wrap items-end gap-2 p-3" data-testid="omnichannel-marketplace-id-sku-lookup-form">
            <h2 class="sr-only" id="omni-marketplace-id-search-heading">Marketplace ID Lookup</h2>
            <div class="flex min-w-[12rem] flex-1 flex-col gap-1">
                <label for="marketplace_id_q" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Cari</label>
                <input type="text"
                       name="q"
                       id="marketplace_id_q"
                       value="{{ $q }}"
                       placeholder="contoh: 50001 atau 50001/60001"
                       class="{{ $formControlClassSm }} w-full max-w-md"
                       autocomplete="off"
                       data-testid="omnichannel-marketplace-id-sku-lookup-input" />
            </div>
            <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-marketplace-id-sku-lookup-submit">Cari</button>
            @if($q !== '')
            <a href="{{ route('omnichannel.marketplace-id-sku-lookup.index') }}" class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200">Reset</a>
            @endif
        </form>
        <p class="border-t border-gray-100 px-3 py-2 text-[10px] text-gray-500 dark:border-gray-700">
            Izin: <code class="text-[10px]">omnichannel-view</code>, <code class="text-[10px]">shopee-stock-sync</code>, atau <code class="text-[10px]">tiktok-shop-item-link</code>.
        </p>
    </div>

    @if($mode !== 'empty')
        @foreach($hints as $hint)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40" data-testid="omnichannel-marketplace-id-sku-lookup-hint">{{ $hint }}</div>
        @endforeach

        @if($rows === [])
        <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-300" data-testid="omnichannel-marketplace-id-sku-lookup-empty">
            Tidak ada SKU yang cocok untuk <span class="font-mono">{{ $q }}</span>.
        </div>
        @else
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-marketplace-id-sku-lookup-results">
            <div class="border-b border-gray-100 px-3 py-2.5 text-sm text-gray-600 dark:border-gray-700 dark:text-gray-300">
                {{ count($rows) }} baris — mode {{ $mode === 'pair' ? 'pasangan' : 'satu ID' }}
            </div>
            <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900/50">
                    <tr>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase text-gray-500">Channel</th>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase text-gray-500">ID marketplace</th>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase text-gray-500">SKU Aria</th>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase text-gray-500">Nama</th>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase text-gray-500">Cocok pada</th>
                        <th class="px-3 py-2 text-left text-xs font-medium uppercase text-gray-500">Sumber</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach($rows as $row)
                    <tr class="hover:bg-gray-50/80 dark:hover:bg-gray-900/30" data-testid="omnichannel-marketplace-id-sku-lookup-row">
                        <td class="px-3 py-2 whitespace-nowrap">{{ $row['channel_label'] }}</td>
                        <td class="px-3 py-2 font-mono text-xs">{{ $row['marketplace_label'] }}</td>
                        <td class="px-3 py-2">
                            <a href="{{ $row['item_show_url'] }}" class="font-medium text-blue-700 hover:underline dark:text-blue-400" data-testid="omnichannel-marketplace-id-sku-lookup-item-link">{{ $row['item_code'] }}</a>
                        </td>
                        <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ $row['item_name'] }}</td>
                        <td class="px-3 py-2 text-xs text-gray-600 dark:text-gray-400">{{ $row['matched_on'] }}</td>
                        <td class="px-3 py-2 text-xs text-gray-600 dark:text-gray-400">
                            {{ $row['source'] }}
                            @if($row['shop_ref'] !== '')
                            <span class="text-gray-500">· shop {{ $row['shop_ref'] }}</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    @endif
</div>
@endsection