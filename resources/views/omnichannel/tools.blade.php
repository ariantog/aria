@extends('layouts.app')

@section('title', 'Omnichannel — Tools')

@section('content')
@php
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => 'orders'])],
    ['title' => 'Tools', 'href' => route('omnichannel.tools.index')],
];
$filters = $filters ?? ['drift' => false, 'warehouse_id' => null, 'item_id' => null, 'sku' => null, 'limit' => null];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-tools-page">
    <div class="max-w-4xl">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Tools</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            Pemeliharaan omnichannel (sementara). Mirror dari <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">php artisan omnichannel:reconcile-on-order</code>
            — memanggil service langsung, bukan shell artisan.
        </p>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
            Permission: <code>omnichannel-tools</code> atau superadmin.
        </p>
        <p class="mt-3 flex flex-wrap gap-2">
            <a href="{{ route('omnichannel.tools.panduan-pdf') }}"
               class="inline-flex h-9 items-center rounded-lg border border-blue-200 bg-blue-50 px-3 text-sm font-medium text-blue-900 hover:bg-blue-100 dark:border-blue-800 dark:bg-blue-950/40 dark:text-blue-100 dark:hover:bg-blue-950/60"
               data-testid="omnichannel-tools-download-panduan-pdf">Unduh panduan Tools (PDF)</a>
            <a href="{{ route('omnichannel.tools.shopee-logistics-api.index') }}"
               class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100 dark:hover:bg-gray-700/80"
               data-testid="omnichannel-tools-shopee-logistics-api-link">Shopee logistics API</a>
        </p>
    </div>

    @if(($flash['success'] ?? null))
    <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900 dark:border-green-900 dark:bg-green-950/40" data-testid="omnichannel-tools-flash-success">{{ $flash['success'] }}</div>
    @endif
    @if(($flash['error'] ?? null))
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40" data-testid="omnichannel-tools-flash-error">{{ $flash['error'] }}</div>
    @endif

    @include('omnichannel.partials.tools-on-order-result', ['actionResult' => $actionResult ?? null])

    @if(! ($ready ?? false))
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30" data-testid="omnichannel-tools-not-ready">
        Kolom <code>warehouse_item.on_order</code> atau tabel <code>marketplace_on_order_reservations</code> belum tersedia di database ini.
    </div>
    @else
    @include('omnichannel.partials.tools-on-order-reconcile', [
        'filters' => $filters,
        'warehouseOptions' => $warehouseOptions ?? [],
        'diagnostics' => $diagnostics ?? [],
        'driftRows' => $driftRows ?? [],
        'driftMeta' => $driftMeta ?? [],
    ])
    @endif
</div>
@endsection