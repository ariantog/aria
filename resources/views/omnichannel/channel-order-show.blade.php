@extends('layouts.app')

@section('title', $channelLabel.' '.$detail['order_ref'])

@section('content')
@php
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => 'orders'])],
    ['title' => $detail['order_ref'], 'href' => url()->current()],
];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-channel-order-show-page">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">{{ $channelLabel }} {{ $detail['order_ref'] }}</h1>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Riwayat webhook dan ringkasan order (read-only).</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if(!empty($manualPost['can_post']) && !empty($manualPost['post_url']))
            <form method="POST" action="{{ $manualPost['post_url'] }}" onsubmit="return confirm('Proses order ini menjadi transaksi SELL Aria? (Manual native post)')">
                @csrf
                <button type="submit"
                        class="inline-flex items-center gap-2 rounded-lg bg-blue-700 px-4 py-2 text-sm font-medium text-white hover:bg-blue-800"
                        data-testid="omnichannel-manual-post-sell">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                    Buat Transaksi Manual
                </button>
            </form>
            @endif
            <a href="{{ route('omnichannel.orders.index', ['view' => 'orders', 'channel' => $storageChannel === 'tiktok' && ($detail['commerce_platform'] ?? '') === 'TOKOPEDIA' ? 'tokopedia' : $storageChannel]) }}"
               class="text-sm font-medium text-blue-700 hover:underline">← Kembali ke Current orders</a>
        </div>
    </div>

    @if(session('success'))
    <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800" data-testid="omnichannel-channel-order-flash-success">{{ session('success') }}</div>
    @endif
    @if(session('warning'))
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-testid="omnichannel-channel-order-flash-warning">{{ session('warning') }}</div>
    @endif
    @if(session('error'))
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" data-testid="omnichannel-channel-order-flash-error">{{ session('error') }}</div>
    @endif

    @if(!empty($manualPost['block_reason']))
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-testid="omnichannel-manual-post-block-reason">
        <span class="font-medium">Native post diblokir:</span> {{ $manualPost['block_reason'] }}
    </div>
    @endif

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
        @include('omnichannel.partials.order-detail-panel', [
            'detail' => $detail,
            'statusPresenter' => $statusPresenter,
            'stockPost' => $stockPost ?? null,
        ])
    </div>
</div>
@endsection