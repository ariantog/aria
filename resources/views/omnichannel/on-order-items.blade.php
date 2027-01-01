@extends('layouts.app')

@section('title', 'On-order items')

@section('content')
@php
$breadcrumbs = [
    ['title' => 'On-order items', 'href' => route('omnichannel.on-order-items.index')],
];
$th = 'px-2 py-2 text-[10px] font-semibold tracking-wide text-gray-500 uppercase';
$td = 'px-2 py-2 align-top text-sm';
$paymentUnpaid = \App\Services\Marketplace\OmnichannelOnOrderItemsQuery::PAYMENT_UNPAID;
$paymentCounts = $paymentCounts ?? ['all' => 0, 'unpaid' => 0];
$pillQueryBase = array_filter(request()->query(), fn ($v) => $v !== null && $v !== '');
unset($pillQueryBase['payment'], $pillQueryBase['page']);
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-on-order-items-page">
    <div class="flex flex-col justify-between gap-3 md:flex-row md:items-end">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">On-order items</h1>
            <p class="mt-1 max-w-3xl text-sm text-gray-600">
                Daftar baca saja dari ledger <code class="text-xs">marketplace_on_order_reservations</code>
                (qty &gt; 0 per pesanan × SKU × gudang). Angka di kartu statistik adalah
                <strong>seluruh baris yang memenuhi filter</strong>, bukan hanya halaman tabel ini.
                Total ini <strong>belum</strong> sama dengan Σ <code class="text-xs">warehouse_item.on_order</code>
                pada daftar item:                 reconcile memakai komitmen <em>aktif</em> (mengurangi reservasi stale untuk pesanan
                yang sudah diposting, dibatalkan, atau <strong>COMPLETED</strong> belum diposting).
                Transisi status ke COMPLETED melepaskan reservasi + menurunkan <code class="text-xs">on_order</code>
                bila pesanan belum native-post. Baris stale lama tetap bisa tampil sampai order di-update atau reconcile.
                Gunakan <a href="{{ route('omnichannel.tools.index') }}" class="text-blue-700 hover:underline">Tools → reconcile</a>
                atau <code class="text-xs">omnichannel:reconcile-on-order</code> untuk menyelaraskan kolom gudang.
            </p>
        </div>
    </div>

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50">
        <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
            <p class="text-sm font-medium text-gray-700 dark:text-gray-300">Filter</p>
        </div>
        <form method="GET" action="{{ route('omnichannel.on-order-items.index') }}" class="flex flex-wrap items-end gap-2 px-3 py-3" data-testid="omnichannel-on-order-items-filters">
            @php require resource_path('views/partials/form-control-class-vars.php'); @endphp
            <label class="flex min-w-[8rem] flex-col gap-0.5">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Channel</span>
                <select name="channel" class="{{ $formControlClassSm }}">
                    <option value="all" @selected(($filters['channel'] ?? 'all') === 'all')>Semua</option>
                    <option value="shopee" @selected(($filters['channel'] ?? '') === 'shopee')>Shopee</option>
                    <option value="tiktok" @selected(($filters['channel'] ?? '') === 'tiktok')>TikTok Shop</option>
                    <option value="tokopedia" @selected(($filters['channel'] ?? '') === 'tokopedia')>Tokopedia</option>
                </select>
            </label>
            <label class="flex min-w-[9rem] flex-col gap-0.5">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Order ref</span>
                <input type="text" name="order_ref" value="{{ $filters['order_ref'] ?? '' }}" placeholder="No pesanan…" class="{{ $formControlClassSm }} md:w-40" data-testid="omnichannel-on-order-items-filter-order-ref">
            </label>
            <label class="flex min-w-[9rem] flex-col gap-0.5">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">SKU / nama</span>
                <input type="text" name="sku" value="{{ $filters['sku'] ?? '' }}" placeholder="Kode atau nama…" class="{{ $formControlClassSm }} md:w-44" data-testid="omnichannel-on-order-items-filter-sku">
            </label>
            @if($warehouseOptions !== [])
            <label class="flex min-w-[10rem] flex-col gap-0.5">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Gudang</span>
                <select name="warehouse_id" class="{{ $formControlClassSm }}">
                    <option value="0" @selected((int) ($filters['warehouse_id'] ?? 0) === 0)>Semua</option>
                    @foreach($warehouseOptions as $wh)
                    <option value="{{ $wh['id'] }}" @selected((int) ($filters['warehouse_id'] ?? 0) === (int) $wh['id'])>{{ $wh['label'] }}</option>
                    @endforeach
                </select>
            </label>
            @endif
            <label class="flex min-w-[9rem] flex-col gap-0.5">
                <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Pembayaran</span>
                <select name="payment" class="{{ $formControlClassSm }}" data-testid="omnichannel-on-order-items-filter-payment">
                    <option value="" @selected(($filters['payment'] ?? '') === '')>Semua</option>
                    <option value="{{ $paymentUnpaid }}" @selected(($filters['payment'] ?? '') === $paymentUnpaid)>Belum dibayar</option>
                </select>
            </label>
            <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-on-order-items-filter-submit">Filter</button>
            <a href="{{ route('omnichannel.on-order-items.index') }}" class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">Reset</a>
        </form>
        <p class="px-3 pb-3 text-[10px] text-gray-500">Hanya baris ledger dengan qty &gt; 0 (tidak ada kolom <code>released_at</code> — release mengurangi qty atau menghapus baris). Shop / status pesanan dari <code>marketplace_channel_orders</code> bila ada.</p>
    </div>

    @if(!$tableReady)
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-6 text-sm text-amber-900">Tabel <code>marketplace_on_order_reservations</code> belum tersedia — jalankan migrasi.</div>
    @else
    <div class="flex flex-wrap items-center gap-1.5" data-testid="omnichannel-on-order-items-pill-bar">
        @foreach([
            ['payment' => '', 'label' => 'Semua', 'count' => $paymentCounts['all'], 'badge' => 'gray'],
            ['payment' => $paymentUnpaid, 'label' => 'Belum Dibayar', 'count' => $paymentCounts['unpaid'], 'badge' => 'fuchsia'],
        ] as $pill)
        @php
            $pillActive = ($filters['payment'] ?? '') === $pill['payment'];
            $pillHref = route('omnichannel.on-order-items.index', array_merge(
                $pillQueryBase,
                $pill['payment'] !== '' ? ['payment' => $pill['payment']] : [],
            ));
        @endphp
        <a href="{{ $pillHref }}"
           data-testid="omnichannel-on-order-items-pill-{{ $pill['payment'] !== '' ? $pill['payment'] : 'all' }}"
           @class([
               'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium transition-colors',
               'border-gray-900 bg-gray-900 text-white' => $pillActive,
               'border-gray-200 bg-white text-gray-700 hover:bg-gray-50' => ! $pillActive,
           ])>
            <span>{{ $pill['label'] }}</span>
            <span @class([
                'min-w-[1.25rem] rounded-full px-1.5 py-0.5 text-center text-[10px] font-bold leading-none',
                'bg-fuchsia-600 text-white' => $pill['badge'] === 'fuchsia',
                'bg-gray-200 text-gray-800' => $pill['badge'] === 'gray',
            ]) data-testid="omnichannel-on-order-items-pill-count-{{ $pill['payment'] !== '' ? $pill['payment'] : 'all' }}">{{ number_format($pill['count']) }}</span>
        </a>
        @endforeach
        <span class="text-[10px] text-gray-500">Belum Dibayar: stok yang dipesan order yang masih menunggu pembayaran. Stok itu kembali sendiri bila pembayaran kedaluwarsa atau order dibatalkan.</span>
    </div>
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="rounded-lg border border-gray-200 bg-white p-3 shadow-sm">
            <p class="text-[10px] font-semibold uppercase text-gray-500">Baris reservasi</p>
            <p class="text-2xl font-bold text-gray-900">{{ number_format($stats['reservation_lines'] ?? 0) }}</p>
        </div>
        <div class="rounded-lg border border-gray-200 bg-white p-3 shadow-sm">
            <p class="text-[10px] font-semibold uppercase text-gray-500" title="Σ qty ledger (qty>0) untuk filter ini — bukan warehouse_item.on_order">Σ qty ledger</p>
            <p class="text-2xl font-bold text-gray-900">{{ number_format($stats['total_qty'] ?? 0, 0, ',', '.') }}</p>
        </div>
        <div class="rounded-lg border border-gray-200 bg-white p-3 shadow-sm">
            <p class="text-[10px] font-semibold uppercase text-gray-500">SKU unik</p>
            <p class="text-2xl font-bold text-gray-900">{{ number_format($stats['distinct_items'] ?? 0) }}</p>
        </div>
        <div class="rounded-lg border border-gray-200 bg-white p-3 shadow-sm">
            <p class="text-[10px] font-semibold uppercase text-gray-500">Pesanan unik</p>
            <p class="text-2xl font-bold text-gray-900">{{ number_format($stats['distinct_orders'] ?? 0) }}</p>
        </div>
    </div>

    <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm">
        <table class="w-full min-w-[56rem] text-left" data-testid="omnichannel-on-order-items-table">
            <thead class="border-b border-gray-100 bg-gray-50">
                <tr>
                    <th class="{{ $th }}">SKU / item</th>
                    <th class="{{ $th }} text-right">Qty on order</th>
                    <th class="{{ $th }}">Order ref</th>
                    <th class="{{ $th }}">Channel</th>
                    <th class="{{ $th }}">Shop</th>
                    <th class="{{ $th }}">Gudang</th>
                    <th class="{{ $th }}">Status pesanan</th>
                    <th class="{{ $th }}">Diperbarui</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($rows as $row)
                @php
                $channelLabel = match (true) {
                    strtolower((string) $row->channel) === 'tiktok' && strtoupper((string) ($row->commerce_platform ?? '')) === 'TOKOPEDIA' => 'Tokopedia',
                    strtolower((string) $row->channel) === 'tiktok' => 'TikTok Shop',
                    strtolower((string) $row->channel) === 'shopee' => 'Shopee',
                    default => strtoupper((string) $row->channel),
                };
                $detailUrl = route('omnichannel.orders.show', ['channel' => $row->channel, 'orderRef' => $row->order_ref]);
                $itemUrl = $itemShowUrlById[(int) $row->item_id] ?? null;
                $itemCodeLabel = trim((string) ($row->item_code ?? '')) !== ''
                    ? $row->item_code
                    : '#'.(int) $row->item_id;
                $whLabel = trim((string) ($row->warehouse_name ?? ''));
                if ($whLabel === '' && (int) $row->warehouse_id > 0) {
                    $whLabel = 'Gudang #'.$row->warehouse_id;
                }
                @endphp
                <tr data-testid="omnichannel-on-order-items-row">
                    <td class="{{ $td }}">
                        @if($itemUrl)
                        <a href="{{ $itemUrl }}" class="font-mono text-sm font-medium text-blue-700 hover:underline">{{ $itemCodeLabel }}</a>
                        @else
                        <span class="font-mono text-sm font-medium text-gray-900">{{ $itemCodeLabel }}</span>
                        @endif
                        @if(trim((string) ($row->item_name ?? '')) !== '')
                        <p class="mt-0.5 text-xs text-gray-600 line-clamp-2">{{ $row->item_name }}</p>
                        @elseif($itemUrl === null)
                        <p class="mt-0.5 text-[10px] text-amber-700">SKU tidak ditemukan di <code>items</code></p>
                        @endif
                    </td>
                    <td class="{{ $td }} text-right font-semibold tabular-nums text-gray-900">{{ number_format((float) $row->qty, 0, ',', '.') }}</td>
                    <td class="{{ $td }}">
                        <a href="{{ $detailUrl }}" class="font-mono text-sm text-blue-700 hover:underline">{{ $row->order_ref }}</a>
                    </td>
                    <td class="{{ $td }}">{{ $channelLabel }}</td>
                    <td class="{{ $td }} font-mono text-xs text-gray-700">{{ $row->shop_ref ?: '—' }}</td>
                    <td class="{{ $td }} text-sm text-gray-800">{{ $whLabel ?: '—' }}</td>
                    <td class="{{ $td }} text-xs text-gray-600">
                        {{ ($row->order_status ?? null) ?: '—' }}
                        @if(\App\Services\Marketplace\OmnichannelOnOrderItemsQuery::orderIsUnpaid($row->order_status ?? null))
                        <span class="ml-1 inline-flex rounded-full bg-fuchsia-100 px-1.5 py-0.5 text-[9px] font-semibold text-fuchsia-900"
                              title="Menunggu pembayaran pembeli. Stok ini kembali sendiri bila pembayaran kedaluwarsa."
                              data-testid="omnichannel-on-order-items-unpaid-chip">Belum dibayar</span>
                        @endif
                    </td>
                    <td class="{{ $td }} text-xs text-gray-500 whitespace-nowrap">{{ $row->updated_at ? \Illuminate\Support\Carbon::parse($row->updated_at)->format('Y-m-d H:i') : '—' }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="8" class="px-4 py-10 text-center text-sm text-gray-500">Tidak ada reservasi on order untuk filter ini.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($rows->hasPages())
    <div class="text-sm">{{ $rows->links() }}</div>
    @endif
    @endif
</div>
@endsection