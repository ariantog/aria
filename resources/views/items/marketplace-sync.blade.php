@extends('layouts.app')

@section('title', 'Sync to MP: ' . $item->name)

@section('content')
@php
$base = $item->isAssetLancar() ? '/assetlancar' : '/items';
$breadcrumbs = [
    ['title' => $item->isAssetLancar() ? 'Assets' : 'Items', 'href' => $base],
    ['title' => $item->name, 'href' => $item->showUrl()],
    ['title' => 'Sync to MP', 'href' => '#'],
];
@endphp

<div class="p-4 sm:p-6" data-testid="item-marketplace-sync-page">
    <div class="mb-4">
        <h1 class="text-2xl font-bold text-gray-900">Sync to MP — {{ $item->code }}</h1>
        <p class="mt-1 text-sm text-gray-600">
            Stok fisik Aria vs listing marketplace (Shopee + TikTok) per gudang terpetakan.
            Listing sellable Aria = fisik − on_order − buffer ({{ $safetyBuffer ?? 0 }}).
        </p>
    </div>

    @include('items.partials.item-tabs', [
        'active' => 'Sync to MP',
        'item' => $item,
        'isAsset' => $item->isAssetLancar(),
    ])

    @if($flash['success'] ?? null)
        <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" data-testid="item-marketplace-sync-flash-success">
            {{ $flash['success'] }}
        </div>
    @endif
    @if($flash['error'] ?? null)
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900" data-testid="item-marketplace-sync-flash-error">
            {{ $flash['error'] }}
        </div>
    @endif

    @if(! ($shopeeApiReady ?? false))
        <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            Kolom stok Shopee live membutuhkan OAuth <strong>STOCK CHECKER</strong> (sama dengan tab Shopee).
        </div>
    @endif

    @if(! ($hasAnyMapping ?? false))
        <div class="rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 shadow-sm">
            Belum ada mapping gudang marketplace. Atur di
            <a href="{{ route('marketplace.warehouse-sync.index') }}" class="font-medium text-blue-700 underline">Marketplace gudang matrix</a>.
        </div>
    @else
        <div class="mb-4 flex flex-wrap items-center gap-3">
            @if($canPush && ($hasAnyPushable ?? false))
                <form method="POST" action="{{ $pushRoute }}" data-testid="item-marketplace-sync-push-all-form">
                    @csrf
                    <input type="hidden" name="warehouse_id" value="0">
                    <button type="submit"
                            class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                            data-testid="item-marketplace-sync-push-all">
                        Push current qty to MP (semua gudang)
                    </button>
                </form>
            @elseif(! $canPush)
                <p class="text-xs text-gray-500">Push membutuhkan permission <span class="font-mono">item-marketplace-stock-sync-push</span>.</p>
            @endif
        </div>

        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm" data-testid="item-marketplace-sync-table">
                    <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-3">Gudang</th>
                            <th class="px-4 py-3 text-right">Aria fisik</th>
                            <th class="px-4 py-3 text-right">On order</th>
                            <th class="px-4 py-3 text-right">Sellable (push)</th>
                            <th class="px-4 py-3">Marketplace listing</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($rows as $row)
                            <tr data-testid="item-marketplace-sync-row-{{ $row['warehouse_id'] }}">
                                <td class="px-4 py-3 font-medium text-gray-900">{{ $row['warehouse_name'] }}</td>
                                <td class="px-4 py-3 text-right font-mono">{{ format_amount($row['aria_qty'], 0) }}</td>
                                <td class="px-4 py-3 text-right font-mono">{{ format_amount($row['aria_on_order'], 0) }}</td>
                                <td class="px-4 py-3 text-right font-mono font-semibold text-blue-700">{{ format_amount($row['listing_sellable'], 0) }}</td>
                                <td class="px-4 py-3 text-xs text-gray-700">
                                    @if(! ($row['has_mapping'] ?? false))
                                        <span class="text-gray-400">Tanpa mapping MP</span>
                                    @elseif($row['not_linked_reason'] ?? null)
                                        <span class="text-amber-800">{{ $row['not_linked_reason'] }}</span>
                                    @else
                                        <ul class="space-y-1">
                                            @foreach($row['marketplace'] as $mp)
                                                <li>
                                                    <span class="font-medium">{{ $mp['label'] }}</span>:
                                                    @if($mp['listing_qty'] !== null)
                                                        <span class="font-mono">{{ format_amount($mp['listing_qty'], 0) }}</span>
                                                    @elseif($mp['fetch_failed'] ?? false)
                                                        <span class="text-red-700">fetch gagal</span>
                                                    @else
                                                        <span class="text-gray-500">—</span>
                                                    @endif
                                                    @if($mp['fetch_note'] ?? null)
                                                        <span class="text-gray-400">({{ $mp['fetch_note'] }})</span>
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-right">
                                    @if($canPush && ($row['can_push'] ?? false))
                                        <form method="POST" action="{{ $pushRoute }}" class="inline"
                                              data-testid="item-marketplace-sync-push-row-{{ $row['warehouse_id'] }}">
                                            @csrf
                                            <input type="hidden" name="warehouse_id" value="{{ $row['warehouse_id'] }}">
                                            <button type="submit"
                                                    class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-800 hover:bg-gray-50">
                                                Push current qty to MP
                                            </button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-8 text-center text-gray-500">Tidak ada baris gudang.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endsection