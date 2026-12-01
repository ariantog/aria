@extends('layouts.app')

@section('title', 'Omnichannel — Listing qty push')

@section('content')
@php
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => 'orders'])],
    ['title' => 'Listing qty push', 'href' => route('omnichannel.listing-qty-push.index')],
];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-listing-qty-push-page">
    <div class="flex flex-col justify-between gap-3 md:flex-row md:items-end">
        <div class="max-w-3xl">
            <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Listing qty push (maintainer)</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                Uji push stok ke API marketplace untuk satu SKU yang sudah punya link Shopee dan/atau TikTok Shop.
                Hanya menulis ke listing API — tidak mengubah <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">warehouse_item</code>.
            </p>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                <a href="{{ route('omnichannel.item-links.index') }}" class="text-blue-700 hover:underline dark:text-blue-400">Item links</a>
                ·
                <a href="{{ $settingsAuditUrl }}" class="text-blue-700 hover:underline dark:text-blue-400">Listing sync audit</a>
                (Settings)
            </p>
        </div>
    </div>

    @if(session('success'))
    <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900 dark:border-green-900 dark:bg-green-950/40" data-testid="listing-qty-push-flash-success">{{ session('success') }}</div>
    @endif
    @if(session('error'))
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40" data-testid="listing-qty-push-flash-error">{{ session('error') }}</div>
    @endif

    @include('omnichannel.partials.listing-qty-push-form', [
        'pushActionUrl' => route('omnichannel.listing-qty-push.store'),
        'settingsAuditUrl' => $settingsAuditUrl,
    ])
</div>
@endsection