@extends('layouts.app')

@section('title', 'Auto-link linked history')

@section('content')
@php
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;

$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.index')],
    ['title' => 'Item links', 'href' => route('omnichannel.item-links.index')],
    ['title' => 'Linked history', 'href' => route('omnichannel.auto-link-linked-history.index')],
];
$channelQuery = fn (?string $ch) => array_filter(['channel' => $ch]);
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-auto-link-linked-history-page">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900" data-testid="omnichannel-auto-link-linked-history-title">Marketplace auto-link — linked history</h1>
            <p class="mt-1 text-sm text-gray-600">
                Successful auto-links only (<span class="font-mono">outcome=linked</span>), newest first.
                Manual/bulk links are not listed unless recorded as a linked attempt.
            </p>
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
            <a href="{{ route('omnichannel.item-links.index') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 font-medium text-gray-700 hover:bg-gray-50" data-testid="omnichannel-auto-link-linked-history-back-hub">Back to item links</a>
            <a href="{{ route('shopee.auto-link.index') }}" class="rounded-lg border border-orange-200 bg-orange-50 px-3 py-2 font-medium text-orange-900 hover:bg-orange-100">Shopee auto-link</a>
            <a href="{{ route('tiktok-shop.auto-link.index') }}" class="rounded-lg border border-violet-200 bg-violet-50 px-3 py-2 font-medium text-violet-900 hover:bg-violet-100">TikTok auto-link</a>
        </div>
    </div>

    <div class="flex flex-wrap gap-2" data-testid="omnichannel-auto-link-linked-history-channel-tabs">
        <a href="{{ route('omnichannel.auto-link-linked-history.index', $channelQuery(MarketplaceUnlinkedItemsService::CHANNEL_BOTH)) }}"
           class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $channel === MarketplaceUnlinkedItemsService::CHANNEL_BOTH ? 'bg-gray-900 text-white' : 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50' }}"
           data-testid="omnichannel-auto-link-linked-history-channel-both">All channels</a>
        @if($can['shopee'] ?? false)
        <a href="{{ route('omnichannel.auto-link-linked-history.index', $channelQuery(MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE)) }}"
           class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $channel === MarketplaceUnlinkedItemsService::CHANNEL_SHOPEE ? 'bg-orange-600 text-white' : 'border border-orange-200 bg-orange-50 text-orange-900 hover:bg-orange-100' }}"
           data-testid="omnichannel-auto-link-linked-history-channel-shopee">Shopee</a>
        @endif
        @if($can['tiktok'] ?? false)
        <a href="{{ route('omnichannel.auto-link-linked-history.index', $channelQuery(MarketplaceUnlinkedItemsService::CHANNEL_TIKTOK)) }}"
           class="rounded-lg px-3 py-1.5 text-sm font-medium {{ $channel === MarketplaceUnlinkedItemsService::CHANNEL_TIKTOK ? 'bg-violet-600 text-white' : 'border border-violet-200 bg-violet-50 text-violet-900 hover:bg-violet-100' }}"
           data-testid="omnichannel-auto-link-linked-history-channel-tiktok">TikTok Shop</a>
        @endif
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm" data-testid="omnichannel-auto-link-linked-history-table">
        <div class="border-b border-gray-100 bg-gray-50 px-4 py-3 sm:px-6">
            <p class="text-xs text-gray-500">{{ number_format($rows->total()) }} linked attempt(s)</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-gray-200 bg-gray-50 text-xs uppercase text-gray-500">
                    <tr>
                        <th class="px-4 py-2">Channel</th>
                        <th class="px-4 py-2">When</th>
                        <th class="px-4 py-2">Aria item</th>
                        <th class="px-4 py-2">The link</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($rows as $row)
                    <tr class="hover:bg-gray-50/50" data-testid="omnichannel-auto-link-linked-history-row">
                        <td class="px-4 py-2">
                            @if($row->channel === 'shopee')
                                <span class="rounded-full bg-orange-100 px-2 py-0.5 text-xs font-semibold text-orange-800">Shopee</span>
                            @else
                                <span class="rounded-full bg-violet-100 px-2 py-0.5 text-xs font-semibold text-violet-800">TikTok Shop</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 text-gray-500 whitespace-nowrap">
                            {{ \Illuminate\Support\Carbon::parse($row->created_at)->format('Y-m-d H:i') }}
                        </td>
                        <td class="px-4 py-2 font-mono">
                            @if($row->item)
                                <a href="{{ $row->item->showUrl() }}" class="font-medium text-blue-700 hover:underline" data-testid="omnichannel-auto-link-linked-history-item-link">{{ $row->item->code }}</a>
                            @else
                                <span class="text-gray-500">#{{ $row->item_id }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2 font-mono text-xs text-gray-800">
                            @if($row->channel === 'shopee')
                                <div>{{ $row->link_primary ?? '—' }}@if(! empty($row->link_secondary))/{{ $row->link_secondary }}@endif</div>
                                @if(! empty($row->search_q))
                                <div class="mt-0.5 font-sans text-[10px] text-gray-500">Kode Variasi: {{ $row->search_q }}</div>
                                @endif
                            @else
                                <div>{{ $row->link_primary ?? '—' }}@if(! empty($row->link_secondary))/{{ $row->link_secondary }}@endif</div>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="4" class="px-6 py-10 text-center text-gray-500">No linked attempts yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->hasPages())
        <div class="border-t border-gray-100 px-4 py-3">
            {{ $rows->withQueryString()->links() }}
        </div>
        @endif
    </div>
</div>
@endsection