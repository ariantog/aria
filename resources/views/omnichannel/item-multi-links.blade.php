@extends('layouts.app')

@section('title', 'Multi-linked SKUs')

@section('content')
@php
use App\Services\Marketplace\MarketplaceWebhookRecorder;
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.index')],
    ['title' => 'Item links', 'href' => route('omnichannel.item-links.index')],
    ['title' => 'Multi-linked SKUs', 'href' => route('omnichannel.item-multi-links.index')],
];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-item-multi-links-page">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900" data-testid="omnichannel-item-multi-links-title">Multi-linked SKUs</h1>
            <p class="mt-1 text-sm text-gray-600">
                Aria SKUs with more than one row in <code class="text-xs">item_marketplace_links</code>
                (e.g. main + promo Shopee listings, or TikTok/Tokopedia shop variants on the same SKU).
            </p>
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
            <a href="{{ route('omnichannel.item-links.index') }}"
               class="rounded-lg border border-gray-300 bg-white px-3 py-2 font-medium text-gray-700 hover:bg-gray-50"
               data-testid="omnichannel-item-multi-links-back-unlinked">
                Unlinked items
            </a>
            <a href="{{ route('omnichannel.item-link-duplicates.index') }}"
               class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 font-medium text-amber-950 hover:bg-amber-100"
               data-testid="omnichannel-item-multi-links-duplicate-links">
                Duplicate links
            </a>
        </div>
    </div>

    @if(! $tableReady)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            Table <code class="text-xs">item_marketplace_links</code> is not installed on this database.
        </div>
    @endif

    <form method="GET" action="{{ route('omnichannel.item-multi-links.index') }}"
          class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
          data-testid="omnichannel-item-multi-links-filters">
        <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
            <p class="text-sm font-medium text-gray-700 dark:text-gray-200">Filters</p>
        </div>
        <div class="flex flex-wrap items-end gap-2 p-3">
            <div class="min-w-[12rem] flex-1 space-y-1">
                <label class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400" for="q">Search</label>
                <input type="search" name="q" id="q" value="{{ $filters['q'] ?? '' }}"
                       placeholder="SKU code, name, marketplace IDs…"
                       class="h-9 w-full rounded-lg border border-gray-300 px-3 text-sm dark:border-gray-600 dark:bg-gray-900"
                       data-testid="omnichannel-item-multi-links-q" />
            </div>
            <div class="space-y-1">
                <label class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400" for="channel">Channel</label>
                <select name="channel" id="channel"
                        class="h-9 rounded-lg border border-gray-300 px-3 text-sm dark:border-gray-600 dark:bg-gray-900"
                        data-testid="omnichannel-item-multi-links-channel">
                    <option value="all" @selected(($filters['channel'] ?? 'all') === 'all')>All channels</option>
                    <option value="shopee" @selected(($filters['channel'] ?? '') === 'shopee')>Shopee (≥ min rows)</option>
                    <option value="tiktok" @selected(($filters['channel'] ?? '') === 'tiktok')>TikTok / Tokopedia (≥ min rows)</option>
                </select>
            </div>
            <div class="space-y-1">
                <label class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400" for="min_links">Min links</label>
                <input type="number" name="min_links" id="min_links" min="2" max="99"
                       value="{{ (int) ($filters['min_links'] ?? 2) }}"
                       class="h-9 w-20 rounded-lg border border-gray-300 px-3 text-sm dark:border-gray-600 dark:bg-gray-900"
                       data-testid="omnichannel-item-multi-links-min-links" />
            </div>
            <button type="submit"
                    class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                    data-testid="omnichannel-item-multi-links-submit">
                Apply
            </button>
            <a href="{{ route('omnichannel.item-multi-links.index') }}"
               class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800">
                Reset
            </a>
        </div>
        <p class="border-t border-gray-100 px-3 py-2 text-[10px] text-gray-500 dark:border-gray-700">
            Default: SKUs with at least {{ (int) ($filters['min_links'] ?? 2) }} total link rows, or that many Shopee/TikTok rows on one channel.
            Tokopedia shares TikTok link rows (<code class="text-[10px]">shop_ref</code> distinguishes shops).
        </p>
    </form>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm" data-testid="omnichannel-item-multi-links-table-wrap">
        @if($items->isEmpty())
            <div class="px-4 py-10 text-sm text-gray-600" data-testid="omnichannel-item-multi-links-empty">
                <p class="font-medium text-gray-900">No multi-linked SKUs match these filters.</p>
                <ul class="mt-3 list-disc space-y-1 pl-5 text-gray-600">
                    <li><strong>Unlinked items</strong> — stock SKUs missing marketplace IDs on the primary columns.</li>
                    <li><strong>Multi-linked SKUs</strong> — one Aria SKU with several rows in the link table (this page).</li>
                    <li><strong>Duplicate links</strong> — different Aria SKUs sharing the same marketplace ID (collision).</li>
                </ul>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full min-w-[960px] text-sm" data-testid="omnichannel-item-multi-links-table">
                    <thead class="border-b border-gray-200 bg-gray-50 text-xs uppercase text-gray-500">
                        <tr>
                            <th class="px-3 py-2 text-left">Aria SKU</th>
                            <th class="px-3 py-2 text-left">Name</th>
                            <th class="px-3 py-2 text-left">Shopee links</th>
                            <th class="px-3 py-2 text-left">TikTok / Tokopedia</th>
                            <th class="px-3 py-2 text-left">Total</th>
                            <th class="px-3 py-2 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($items as $item)
                            @php
                                $links = $item->marketplaceLinks;
                                $shopeeLinks = $links->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE);
                                $tiktokLinks = $links->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK);
                                $shopeeCount = (int) ($item->shopee_count ?? $shopeeLinks->count());
                                $tiktokCount = (int) ($item->tiktok_count ?? $tiktokLinks->count());
                                $totalCount = (int) ($item->link_total ?? $links->count());
                            @endphp
                            <tr data-testid="omnichannel-item-multi-links-row-{{ $item->id }}">
                                <td class="px-3 py-2 align-top font-mono text-xs">
                                    <a href="{{ $item->showUrl() }}" class="font-medium text-blue-700 hover:underline">{{ $item->code }}</a>
                                    @if($item->legacy_code)
                                        <span class="block text-[10px] text-gray-500">legacy: {{ $item->legacy_code }}</span>
                                    @endif
                                </td>
                                <td class="max-w-[14rem] px-3 py-2 align-top text-gray-800">{{ $item->name }}</td>
                                <td class="px-3 py-2 align-top">
                                    <span class="font-semibold text-gray-900">{{ $shopeeCount }}</span>
                                    @if($shopeeLinks->isNotEmpty())
                                        <ul class="mt-1 space-y-0.5 text-[11px] text-gray-600">
                                            @foreach($shopeeLinks as $link)
                                                <li>
                                                    {{ (int) $link->shopee_item_id }}/{{ (int) $link->shopee_model_id }}
                                                    @if($link->label)
                                                        <span class="text-gray-500">({{ $link->label }})</span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 align-top">
                                    <span class="font-semibold text-gray-900">{{ $tiktokCount }}</span>
                                    @if($tiktokLinks->isNotEmpty())
                                        <ul class="mt-1 space-y-0.5 text-[11px] text-gray-600">
                                            @foreach($tiktokLinks as $link)
                                                <li class="break-all">
                                                    {{ $link->tiktok_shop_product_id ?: '—' }}
                                                    / {{ $link->tiktok_shop_sku_id ?: '—' }}
                                                    @if($link->shop_ref !== '' && $link->shop_ref !== '0')
                                                        <span class="text-indigo-700">[{{ $link->shop_ref }}]</span>
                                                    @endif
                                                    @if($link->label)
                                                        <span class="text-gray-500">({{ $link->label }})</span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 align-top font-medium text-gray-900">{{ $totalCount }}</td>
                                <td class="px-3 py-2 align-top text-right">
                                    <div class="flex flex-col items-end gap-1 text-xs">
                                        <a href="{{ route('items.shopee', $item) }}" class="text-blue-700 hover:underline">Shopee links</a>
                                        <a href="{{ route('items.tiktok-shop', $item) }}" class="text-blue-700 hover:underline">TikTok Shop links</a>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="border-t border-gray-100 px-3 py-3">
                {{ $items->links() }}
            </div>
        @endif
    </div>
</div>
@endsection