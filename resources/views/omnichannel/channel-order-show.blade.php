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
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Order detail — riwayat webhook dan readout marketplace (read-only).</p>
            @if($detailFetchedNow ?? false)
            <p class="mt-1 text-xs text-gray-500" data-testid="omnichannel-detail-fetched-now">Detail marketplace dimuat sekarang dari API.</p>
            @elseif($detailFromCache ?? false)
            <p class="mt-1 text-xs text-gray-500" data-testid="omnichannel-detail-from-cache">Detail dari cache tersimpan — gunakan Ambil data terbaru untuk memuat ulang dari API.</p>
            @endif
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if(!empty($detailAwb['row']))
            @if(!empty($detailAwb['show_request']) && !empty($detailAwb['request_url']))
            <form method="POST" action="{{ $detailAwb['request_url'] }}">
                @csrf
                <input type="hidden" name="rows[0][channel]" value="{{ $detailAwb['row']['channel'] }}">
                <input type="hidden" name="rows[0][order_ref]" value="{{ $detailAwb['row']['order_ref'] }}">
                <input type="hidden" name="rows[0][shop_ref]" value="{{ $detailAwb['row']['shop_ref'] }}">
                <button type="submit"
                        class="inline-flex h-9 items-center rounded-lg bg-indigo-600 px-3 text-sm font-medium text-white hover:bg-indigo-700"
                        data-testid="omnichannel-order-detail-awb-request">
                    Minta AWB
                </button>
            </form>
            @endif
            @if(!empty($detailAwb['show_download']) && !empty($detailAwb['download_url']))
            <form method="POST" action="{{ $detailAwb['download_url'] }}">
                @csrf
                <input type="hidden" name="rows[0][channel]" value="{{ $detailAwb['row']['channel'] }}">
                <input type="hidden" name="rows[0][order_ref]" value="{{ $detailAwb['row']['order_ref'] }}">
                <input type="hidden" name="rows[0][shop_ref]" value="{{ $detailAwb['row']['shop_ref'] }}">
                <button type="submit"
                        class="inline-flex h-9 items-center rounded-lg bg-blue-600 px-3 text-sm font-medium text-white hover:bg-blue-700"
                        data-testid="omnichannel-order-detail-awb-download">
                    Unduh AWB
                </button>
            </form>
            @endif
            @if(!empty($detailAwb['show_reload']) && !empty($detailAwb['reload_url']))
            <form method="POST" action="{{ $detailAwb['reload_url'] }}">
                @csrf
                <button type="submit"
                        class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        data-testid="omnichannel-order-detail-awb-reload">
                    Muat ulang AWB
                </button>
            </form>
            @endif
            @endif
            @if(!empty($awbScanSkip['show']) && !empty($awbScanSkip['post_url']))
            <form method="POST" action="{{ $awbScanSkip['post_url'] }}"
                  onsubmit="return confirm('Lewati scan barcode dan pindahkan ke Siap kirim?');">
                @csrf
                <button type="submit"
                        class="inline-flex h-9 items-center rounded-lg bg-blue-700 px-3 text-sm font-medium text-white hover:bg-blue-800"
                        data-testid="omnichannel-order-mark-awb-ready">
                    Lewati scan → Siap kirim
                </button>
            </form>
            @endif
            @if(!empty($readyToShipClear['show']) && !empty($readyToShipClear['post_url']))
            <form method="POST" action="{{ $readyToShipClear['post_url'] }}"
                  onsubmit="return confirm('Tandai sudah diserahkan kurir dan keluarkan dari tab Siap kirim?');">
                @csrf
                <button type="submit"
                        class="inline-flex h-9 items-center rounded-lg border border-indigo-600 bg-white px-3 text-sm font-medium text-indigo-700 hover:bg-indigo-50"
                        data-testid="omnichannel-order-clear-ready-to-ship">
                    Sudah diserahkan kurir
                </button>
            </form>
            @endif
            @if(!empty($liveUpdateUrl))
            <form method="POST" action="{{ $liveUpdateUrl }}">
                @csrf
                <button type="submit"
                        class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
                        data-testid="omnichannel-order-detail-update">
                    Ambil data terbaru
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
            'manualPost' => $manualPost ?? null,
            'flexiManualPost' => $flexiManualPost ?? null,
            'showDetailLink' => false,
            'canMarkFinished' => $canMarkFinished ?? false,
            'showWarehouseRelocationProofJson' => (bool) auth()->user()?->is_superadmin,
        ])
    </div>

    @if(!empty($marketplaceApiJsonUrl))
    @include('omnichannel.partials.marketplace-api-json', ['apiJsonUrl' => $marketplaceApiJsonUrl])
    @endif

    @if(!empty($shopeeShippingParameterJsonUrl))
    @include('omnichannel.partials.shopee-shipping-parameter-json', [
        'shippingParameterJsonUrl' => $shopeeShippingParameterJsonUrl,
        'shopeeShippingParameterSavedSnapshot' => $shopeeShippingParameterSavedSnapshot ?? null,
    ])
    @endif
</div>
@endsection