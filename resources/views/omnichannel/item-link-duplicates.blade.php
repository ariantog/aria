@extends('layouts.app')

@section('title', 'Duplicate marketplace item links')

@section('content')
@php
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.index')],
    ['title' => 'Item links', 'href' => route('omnichannel.item-links.index')],
    ['title' => 'Duplicate links', 'href' => route('omnichannel.item-link-duplicates.index')],
];
$sections = [
    'shopee' => ['title' => 'Shopee (item + model)', 'empty' => 'Tidak ada duplikat Shopee dengan item id dan model id > 0.'],
    'tiktok' => ['title' => 'TikTok Shop (product + SKU)', 'empty' => 'Tidak ada duplikat TikTok dengan product id dan SKU terisi.'],
    'jubelio' => ['title' => 'Jubelio item id', 'empty' => 'Tidak ada duplikat jubelio_item_id.'],
];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-item-link-duplicates-page">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900" data-testid="omnichannel-item-link-duplicates-title">Duplicate marketplace links</h1>
            <p class="mt-1 text-sm text-gray-600">
                SKU Aria yang berbagi ID marketplace sama — perbaiki manual sebelum menambah indeks UNIQUE.
                {{ $totalGroups }} grup duplikat ditemukan.
            </p>
        </div>
        <a href="{{ route('omnichannel.item-links.index') }}"
           class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50"
           data-testid="omnichannel-item-link-duplicates-back">
            ← Item links
        </a>
    </div>

    @foreach($sections as $channel => $meta)
        @php $groups = $grouped[$channel] ?? []; @endphp
        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm" data-testid="omnichannel-item-link-duplicates-{{ $channel }}">
            <div class="border-b border-gray-100 px-4 py-3">
                <h2 class="text-sm font-semibold text-gray-900">{{ $meta['title'] }}</h2>
                <p class="text-xs text-gray-500">{{ count($groups) }} grup</p>
            </div>
            @if($groups === [])
                <p class="px-4 py-6 text-sm text-gray-500">{{ $meta['empty'] }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[720px] text-sm" data-testid="omnichannel-item-link-duplicates-table-{{ $channel }}">
                        <thead class="border-b border-gray-200 bg-gray-50 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-3 py-2 text-left font-medium">Link key</th>
                                <th class="px-3 py-2 text-left font-medium"># SKU</th>
                                <th class="px-3 py-2 text-left font-medium">Aria items</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($groups as $group)
                                <tr class="align-top hover:bg-gray-50/80">
                                    <td class="px-3 py-3 font-mono text-xs text-gray-800">{{ $group['key'] }}</td>
                                    <td class="px-3 py-3 text-gray-700">{{ $group['count'] }}</td>
                                    <td class="px-3 py-3">
                                        <ul class="space-y-2">
                                            @foreach($group['items'] as $item)
                                                <li class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                                                    <a href="{{ $item['show_url'] }}" class="font-medium text-blue-700 hover:underline">#{{ $item['id'] }}</a>
                                                    <span class="font-mono text-gray-800">{{ $item['code'] }}</span>
                                                    <span class="text-gray-600">{{ $item['name'] }}</span>
                                                    <span class="text-gray-400">stok Σ {{ rtrim(rtrim(number_format((float) $item['warehouse_qty_sum'], 2, '.', ''), '0'), '.') }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endforeach
</div>
@endsection