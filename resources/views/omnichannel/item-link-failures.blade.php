@extends('layouts.app')

@section('title', 'Auto-link failures')

@section('content')
@php
use App\Models\ShopeeItemLinkAttempt;
use App\Models\TikTokShopItemLinkAttempt;
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;

$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.index')],
    ['title' => 'Item links', 'href' => route('omnichannel.item-links.index')],
    ['title' => 'Auto-link failures', 'href' => route('omnichannel.item-link-failures.index')],
];
$buildQuery = fn (array $overrides = []) => array_filter(
    array_merge([
        'warehouse_id' => $filters['warehouse_id'] ?? null,
        'channel' => $filters['channel'] ?? 'both',
        'stock_only' => ($filters['stock_only'] ?? false) ? '1' : '0',
        'q' => $filters['q'] ?? '',
    ], $overrides),
    fn ($v) => $v !== null && $v !== ''
);
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-item-link-failures-page">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900" data-testid="omnichannel-item-link-failures-title">Marketplace auto-link failures</h1>
            <p class="mt-1 text-sm text-gray-600">
                SKU masih tanpa ID Shopee/TikTok setelah cron auto-link mencapai batas {{ \App\Services\Shopee\ShopeeItemAutoLinkService::MAX_ATTEMPTS }} percobaan gagal — reset counter lalu coba lagi dari
                <a href="{{ route('omnichannel.item-links.index') }}" class="font-medium text-blue-700 hover:underline">item links hub</a>
                atau tab manual di item.
            </p>
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
            <a href="{{ route('omnichannel.item-links.index', $buildQuery()) }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 font-medium text-gray-700 hover:bg-gray-50" data-testid="omnichannel-item-link-failures-back-hub">Back to item links</a>
        </div>
    </div>

    @if($flash['success'] ?? null)
    <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" data-testid="omnichannel-item-link-failures-flash-success">{{ $flash['success'] }}</div>
    @endif
    @if($flash['error'] ?? null)
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">{{ $flash['error'] }}</div>
    @endif

    <form method="GET" action="{{ route('omnichannel.item-link-failures.index') }}" class="grid grid-cols-1 items-end gap-4 rounded-xl border border-gray-200 bg-white p-4 shadow-sm md:grid-cols-5" data-testid="omnichannel-item-link-failures-filters">
        <div>
            <label for="warehouse_id" class="mb-1 block text-xs font-medium uppercase text-gray-500">Gudang</label>
            <select name="warehouse_id" id="warehouse_id" class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm" data-testid="omnichannel-item-link-failures-warehouse">
                <option value="">Semua gudang</option>
                @foreach($warehouseOptions as $wh)
                <option value="{{ $wh['id'] }}" @selected((int) ($filters['warehouse_id'] ?? 0) === (int) $wh['id'])>{{ $wh['name'] }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="channel" class="mb-1 block text-xs font-medium uppercase text-gray-500">Channel</label>
            <select name="channel" id="channel" class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm" data-testid="omnichannel-item-link-failures-channel">
                <option value="both" @selected(($filters['channel'] ?? 'both') === 'both')>Shopee + TikTok</option>
                <option value="shopee" @selected(($filters['channel'] ?? '') === 'shopee')>Shopee only</option>
                <option value="tiktok" @selected(($filters['channel'] ?? '') === 'tiktok')>TikTok only</option>
            </select>
        </div>
        <div>
            <label for="q" class="mb-1 block text-xs font-medium uppercase text-gray-500">Search SKU / name</label>
            <input type="search" name="q" id="q" value="{{ $filters['q'] ?? '' }}" class="w-full rounded-md border border-gray-300 px-3 py-2 text-sm" data-testid="omnichannel-item-link-failures-q">
        </div>
        <div class="flex items-center gap-2 pb-2">
            <input type="checkbox" name="stock_only" value="1" id="stock_only" class="rounded border-gray-300" @checked($filters['stock_only'] ?? false) data-testid="omnichannel-item-link-failures-stock-only">
            <label for="stock_only" class="text-sm text-gray-600">Stok &gt; 0 di gudang</label>
        </div>
        <div class="flex gap-2">
            <button type="submit" class="h-9 flex-1 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-item-link-failures-search">Filter</button>
            <a href="{{ route('omnichannel.item-link-failures.index') }}" class="flex h-9 items-center justify-center rounded-lg border border-gray-300 bg-white px-3 text-sm text-gray-600 hover:bg-gray-50">Clear</a>
        </div>
    </form>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm" data-testid="omnichannel-item-link-failures-table">
                <thead class="border-b border-gray-200 bg-gray-50 text-xs uppercase text-gray-500">
                    <tr>
                        <th class="px-4 py-3">Channel</th>
                        <th class="px-4 py-3">SKU</th>
                        <th class="px-4 py-3">Qty</th>
                        <th class="px-4 py-3">Attempts</th>
                        <th class="px-4 py-3">Last outcome</th>
                        <th class="px-4 py-3">Last error</th>
                        <th class="px-4 py-3">Listing push</th>
                        <th class="px-4 py-3">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($rows as $row)
                    <tr class="hover:bg-gray-50/50" data-testid="omnichannel-item-link-failure-row">
                        <td class="px-4 py-3">
                            @if($row['channel'] === MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE)
                            <span class="rounded-full bg-orange-100 px-2 py-0.5 text-xs font-semibold text-orange-800">Shopee</span>
                            @else
                            <span class="rounded-full bg-violet-100 px-2 py-0.5 text-xs font-semibold text-violet-800">TikTok</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <a href="{{ $row['show_url'] }}" class="font-mono font-medium text-blue-700 hover:underline">{{ $row['code'] }}</a>
                            <div class="text-xs text-gray-500">{{ \Illuminate\Support\Str::limit($row['name'], 48) }}</div>
                        </td>
                        <td class="px-4 py-3 text-gray-600">{{ $row['warehouse_qty'] !== null ? number_format($row['warehouse_qty']) : '—' }}</td>
                        <td class="px-4 py-3 font-mono text-xs">{{ $row['attempt_count'] }}/{{ $row['max_attempts'] }}</td>
                        <td class="px-4 py-3">
                            @php
                            $outcome = $row['last_outcome'] ?? '—';
                            $badge = match($outcome) {
                                ShopeeItemLinkAttempt::OUTCOME_AMBIGUOUS, TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS => 'bg-amber-100 text-amber-800',
                                ShopeeItemLinkAttempt::OUTCOME_API_ERROR, TikTokShopItemLinkAttempt::OUTCOME_API_ERROR => 'bg-red-100 text-red-800',
                                ShopeeItemLinkAttempt::OUTCOME_NO_MATCH, TikTokShopItemLinkAttempt::OUTCOME_NO_MATCH => 'bg-gray-100 text-gray-700',
                                default => 'bg-gray-50 text-gray-500',
                            };
                            @endphp
                            <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $badge }}">{{ $outcome }}</span>
                            @if($row['last_attempt_at'])
                            <div class="mt-0.5 text-[10px] text-gray-400">{{ $row['last_attempt_at'] }}</div>
                            @endif
                        </td>
                        <td class="max-w-xs px-4 py-3 text-xs text-gray-600">{{ $row['last_error'] ?: '—' }}</td>
                        <td class="max-w-xs px-4 py-3 text-xs text-gray-600">{{ $row['listing_push_error'] ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-2">
                                <a href="{{ $row['link_url'] }}" class="text-xs font-medium text-blue-700 hover:underline" data-testid="omnichannel-item-link-failures-manual-link">Manual link</a>
                                @if(($row['channel'] === 'shopee' && ($can['shopee'] ?? false)) || ($row['channel'] === 'tiktok' && ($can['tiktok'] ?? false)))
                                <form method="POST" action="{{ route($row['reset_route'], $row['item_id']) }}" class="inline" data-testid="omnichannel-item-link-failures-reset-form">@csrf
                                    <button type="submit" class="text-xs font-medium text-amber-800 hover:underline" data-testid="omnichannel-item-link-failures-reset">Reset attempts</button>
                                </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="8" class="px-6 py-12 text-center text-gray-500" data-testid="omnichannel-item-link-failures-empty">Tidak ada SKU dengan auto-link gagal ({{ \App\Services\Shopee\ShopeeItemAutoLinkService::MAX_ATTEMPTS }}+ percobaan) untuk filter ini.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->hasPages())
        <div class="border-t border-gray-100 px-4 py-3">
            {{ $rows->links() }}
        </div>
        @endif
    </div>
</div>
@endsection