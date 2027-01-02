@extends('layouts.app')

@section('title', 'Item: ' . $item->name)

@section('content')
@php
$base = $isAsset ? '/assetlancar' : '/items';
$breadcrumbs = [
    ['title' => $isAsset ? 'Assets' : 'Items', 'href' => $base],
    ['title' => 'Detail', 'href' => '#'],
];
$warehouseItems = $activeWarehouseItems ?? collect();
$virtualWarehouseItems = $virtualWarehouseItems ?? collect();
$deletedWarehouseItems = $deletedWarehouseItems ?? collect();
$activeStock = (float) ($activeStock ?? $warehouseItems->sum('quantity'));
$virtualStock = (float) ($virtualStock ?? $virtualWarehouseItems->sum('quantity'));
$deletedStock = (float) ($deletedStock ?? $deletedWarehouseItems->sum('quantity'));
$canRecalculateQty = $canRecalculateQty ?? false;
$recalculateQtyRoute = $isAsset ? route('assetlancar.recalculate-qty', $item) : route('items.recalculate-qty', $item);
$storedQty = (float) $item->qty;
$qtyOutOfSync = abs($storedQty - $activeStock) > 0.0001;
$groupProductName = optional($item->group)->name ?? '-';
$desc = $item->catalogDescription() !== '' ? $item->catalogDescription() : '-';
$nb = $item->catalogDescription2() !== '' ? $item->catalogDescription2() : '-';
$legacyCode = $item->distinctLegacyCode();
$createPermission = $isAsset
    ? \App\Models\Item::getPermissions()['asset-lancar-create']
    : \App\Models\Item::getPermissions()['create'];
$canDuplicate = \Illuminate\Support\Facades\Gate::check($createPermission);
$canDelete = $canDelete ?? false;
$canEditLegacyCode = $canEditLegacyCode ?? false;
$destroyRoute = $isAsset ? route('assetlancar.destroy', $item) : route('items.destroy', $item);
$legacyCodeUpdateRoute = $isAsset
    ? route('assetlancar.update-legacy-code', $item)
    : route('items.update-legacy-code', $item);
$jubelioTotal = $jubelioTotal ?? ['linked' => false, 'on_hand' => null, 'on_order' => null, 'reserved' => null, 'available' => null, 'fetch_failed' => false];
$jubelioByWarehouse = $jubelioByWarehouse ?? [];
$jubelioLinked = (bool) ($jubelioTotal['linked'] ?? false);
$fmtQty = fn ($v) => $v === null ? '—' : format_amount($v, 0);
$hasShopeeStock = $hasShopeeStock ?? false;
$shopeeWarehouseStockUrl = $shopeeWarehouseStockUrl ?? null;
$showDualChannelStockMismatch = $hasShopeeStock && ! empty($jubelioByWarehouse);
@endphp

<div class="p-4 sm:p-6" x-data="itemDetailPage(@js([
    'shopeeWarehouseStockUrl' => $shopeeWarehouseStockUrl,
    'hasShopeeStock' => $hasShopeeStock,
    'legacyModalOpen' => $errors->has('legacy_code'),
]))">
    {{-- Header --}}
    <div class="mb-6 flex flex-col justify-between gap-4 md:flex-row md:items-end">
        <div>
            <h1 class="mb-1 text-2xl font-bold text-gray-900">Detail Item #{{ $item->code }}</h1>
            <p class="text-sm text-gray-500">Last updated {{ optional($item->updated_at)->format('d/m/Y H:i') ?? 'recently' }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 sm:gap-3">
            <a href="{{ $base }}/{{ $item->id }}/edit"
               data-testid="item-detail-edit-details-link"
               class="inline-flex items-center gap-2 rounded-lg bg-green-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm ring-2 ring-green-600/20 hover:bg-green-700">
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                Edit SKU details
            </a>
            @if(!empty($colorwayEditUrl))
            <a href="{{ $colorwayEditUrl }}"
               data-testid="item-detail-colorway-edit-link"
               class="inline-flex items-center gap-2 rounded-lg border-2 border-indigo-300 bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700">
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"/></svg>
                Edit colorway
            </a>
            @endif
            @if(!empty($parentGroupUrl))
            <a href="{{ $parentGroupUrl }}"
               data-testid="item-detail-parent-group-link"
               class="inline-flex items-center gap-2 rounded-lg border-2 border-blue-300 bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-blue-700">
                <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/></svg>
                Parent group
            </a>
            @endif
            @if($canRecalculateQty)
            <form method="POST" action="{{ $recalculateQtyRoute }}" class="inline">
                @csrf
                <button type="submit"
                        id="recalculate-qty"
                        data-testid="recalculate-qty"
                        class="inline-flex items-center gap-2 rounded-lg border border-amber-300 bg-amber-50 px-4 py-2 text-sm font-medium text-amber-900 hover:bg-amber-100">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                    Recalculate qty
                </button>
            </form>
            @endif
            <button type="button" onclick="window.print()" class="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                Print Label
            </button>
            @if($canDuplicate)
            <a href="{{ route($isAsset ? 'assetlancar.duplicate' : 'items.duplicate', $item) }}"
               data-testid="duplicate-sku"
               class="inline-flex items-center gap-2 rounded-lg border border-blue-300 bg-blue-50 px-4 py-2 text-sm font-medium text-blue-900 hover:bg-blue-100">
                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                Duplicate SKU
            </a>
            @endif
            @if($canDelete)
            <form method="POST" action="{{ $destroyRoute }}" class="inline"
                  onsubmit="return confirm('Archive this SKU? It will be hidden from lists and autocomplete, but past transactions and reports stay unchanged.');">
                @csrf
                @method('DELETE')
                <button type="submit"
                        data-testid="archive-item"
                        class="inline-flex items-center gap-2 rounded-lg border border-rose-300 bg-rose-50 px-4 py-2 text-sm font-medium text-rose-900 hover:bg-rose-100">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    Archive SKU
                </button>
            </form>
            @endif
        </div>
    </div>

    @include('items.partials.item-tabs', ['active' => 'Detail'])

    @if(session('success'))
        <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>
    @endif

    @include('items.partials.identity-convert', ['identityConvert' => $identityConvert ?? null])

    @php
        $editActionCount = 1 + (! empty($colorwayEditUrl) ? 1 : 0) + (! empty($parentGroupUrl) ? 1 : 0);
        $editActionGridClass = $editActionCount >= 3 ? 'sm:grid-cols-3' : ($editActionCount === 2 ? 'sm:grid-cols-2' : 'sm:grid-cols-1');
    @endphp
    <div class="mb-6 rounded-xl border border-gray-200 bg-white p-4 shadow-sm sm:p-5" data-testid="item-detail-edit-actions">
        <p class="text-sm font-semibold text-gray-900">Where to edit</p>
        <p class="mt-0.5 text-sm text-gray-600">SKU fields stay on this item; shared catalog and pricing live on group pages.</p>
        <div class="mt-4 grid gap-3 {{ $editActionGridClass }}">
            <a href="{{ $base }}/{{ $item->id }}/edit"
               data-testid="item-detail-edit-actions-sku"
               class="flex flex-col rounded-lg border-2 border-green-200 bg-green-50 p-4 transition hover:border-green-400 hover:bg-green-100/90 hover:shadow-md">
                <span class="flex items-center gap-2 text-base font-semibold text-green-900">
                    <svg class="h-5 w-5 shrink-0 text-green-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    Edit SKU details
                </span>
                <span class="mt-2 text-sm leading-snug text-green-900/80">This size only: price, cost, restock threshold, legacy code.</span>
            </a>
            @if(!empty($colorwayEditUrl))
            <a href="{{ $colorwayEditUrl }}"
               data-testid="item-detail-catalog-colorway-link"
               class="flex flex-col rounded-lg border-2 border-indigo-200 bg-indigo-50 p-4 transition hover:border-indigo-400 hover:bg-indigo-100/90 hover:shadow-md">
                <span class="flex items-center gap-2 text-base font-semibold text-indigo-900">
                    <svg class="h-5 w-5 shrink-0 text-indigo-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"/></svg>
                    Edit colorway
                </span>
                <span class="mt-2 text-sm leading-snug text-indigo-900/80">Pcode, colorway title, descriptions, image, size matrix pricing.</span>
            </a>
            @endif
            @if(!empty($parentGroupUrl))
            <a href="{{ $parentGroupUrl }}"
               data-testid="item-detail-catalog-parent-link"
               class="flex flex-col rounded-lg border-2 border-blue-200 bg-blue-50 p-4 transition hover:border-blue-400 hover:bg-blue-100/90 hover:shadow-md">
                <span class="flex items-center gap-2 text-base font-semibold text-blue-900">
                    <svg class="h-5 w-5 shrink-0 text-blue-700" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/></svg>
                    Parent group
                </span>
                <span class="mt-2 text-sm leading-snug text-blue-900/80">{{ $isAsset ? 'Defaults for all colorways.' : 'Defaults for all colorways (brand, type).' }}</span>
            </a>
            @endif
        </div>
    </div>

    @if($canEditLegacyCode)
    <div x-show="legacyModalOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
         @keydown.window.escape="legacyModalOpen = false">
        <div @click.away="legacyModalOpen = false" class="w-full max-w-md rounded-lg bg-white p-6 shadow-xl">
            <h3 class="text-lg font-semibold text-gray-900">Edit Legacy Code</h3>
            <p class="mt-1 text-sm text-gray-500">Preserved pre-conversion SKU used by Jubelio order matching. Leave blank to clear.</p>
            <form method="POST" action="{{ $legacyCodeUpdateRoute }}" class="mt-4 space-y-4">
                @csrf
                @method('PATCH')
                <div>
                    <label for="item-legacy-code-input" class="mb-1 block text-sm font-medium text-gray-700">Legacy code</label>
                    <input type="text" id="item-legacy-code-input" name="legacy_code" maxlength="255"
                           value="{{ old('legacy_code', $item->legacy_code) }}"
                           data-testid="item-legacy-code-input"
                           placeholder="Previous SKU before identity conversion"
                           class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm focus:border-blue-500 focus:ring-1 focus:ring-blue-500">
                    @error('legacy_code')
                        <p class="mt-2 text-sm text-rose-600">{{ $message }}</p>
                    @enderror
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" @click="legacyModalOpen = false"
                            class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="submit" data-testid="item-legacy-code-save"
                            class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Save</button>
                </div>
            </form>
        </div>
    </div>
    @endif

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-12">
        {{-- Image --}}
        <div class="xl:col-span-5">
            <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white p-4 shadow-sm">
                @if($item->image_url)
                    <img src="{{ $item->image_url }}" alt="{{ $item->name }}" class="aspect-[4/3] w-full rounded-xl object-cover">
                @else
                    <div class="flex aspect-[4/3] w-full items-center justify-center rounded-xl bg-gray-50 text-gray-300">
                        <svg class="h-24 w-24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                @endif
            </div>
        </div>

        {{-- Specs --}}
        <div class="xl:col-span-7">
            <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                <div class="flex items-center gap-3 border-b border-gray-100 bg-gray-50 px-6 py-4">
                    <div class="h-6 w-2 rounded-full bg-blue-500"></div>
                    <h3 class="text-sm font-semibold uppercase tracking-widest text-gray-900">Item Specifications</h3>
                </div>
                <div class="space-y-6 p-6">
                    <div class="grid grid-cols-1 gap-6 rounded-xl border border-gray-100 bg-gray-50 p-4 md:grid-cols-2">
                        <div>
                            <p class="mb-1 text-[10px] font-bold uppercase tracking-widest text-gray-500">Product Name</p>
                            <p class="text-lg font-semibold text-gray-900">{{ $item->name }}</p>
                        </div>
                        <div>
                            <p class="mb-1 text-[10px] font-bold uppercase tracking-widest text-gray-500">SKU Reference</p>
                            <span class="inline-block rounded border border-blue-200 bg-blue-50 px-2 py-1 font-mono text-sm text-blue-600">{{ $item->code }}</span>
                            @if($legacyCode || $canEditLegacyCode)
                                <div class="mt-3">
                                    <p class="mb-1 flex items-center gap-2 text-[10px] font-bold uppercase tracking-widest text-gray-500">
                                        Legacy Code
                                        @if($canEditLegacyCode)
                                        <button type="button" @click="legacyModalOpen = true" data-testid="edit-item-legacy-code"
                                                class="inline-flex items-center rounded border border-gray-300 bg-white px-1.5 py-0.5 text-[10px] font-medium normal-case tracking-normal text-gray-600 hover:bg-gray-50">
                                            Edit
                                        </button>
                                        @endif
                                    </p>
                                    @if($legacyCode)
                                        <span data-testid="item-legacy-code" class="inline-block rounded border border-amber-200 bg-amber-50 px-2 py-1 font-mono text-sm text-amber-800">{{ $legacyCode }}</span>
                                    @elseif($canEditLegacyCode)
                                        <span class="text-sm text-gray-400">—</span>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>

                    <div>
                        <p class="mb-2 text-[10px] font-bold uppercase tracking-widest text-gray-500">Barcode / Alias</p>
                        <div class="flex items-center gap-3">
                            <span class="min-w-[80px] font-medium text-gray-900">{{ $item->id }}</span>
                            <span class="h-4 w-px bg-gray-200"></span>
                            <div class="flex-1 rounded-md border border-gray-100 bg-gray-50 px-3 py-1.5">
                                <span class="italic text-gray-500">{{ $groupProductName }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-4 border-t border-gray-100 pt-4">
                        <div>
                            <p class="mb-1 text-[10px] font-bold uppercase tracking-tight text-gray-500">Description</p>
                            <p class="text-xs leading-relaxed text-gray-600" data-testid="item-catalog-description">{{ $desc }}</p>
                        </div>
                        <div>
                            <p class="mb-1 text-[10px] font-bold uppercase tracking-tight text-gray-500">NB</p>
                            <p class="text-xs leading-relaxed text-gray-600">{{ $nb }}</p>
                        </div>
                        @if($item->catalogUrl() !== '')
                        <div>
                            <p class="mb-1 text-[10px] font-bold uppercase tracking-tight text-gray-500">Product URL</p>
                            <a href="{{ $item->catalogUrl() }}" target="_blank" rel="noopener noreferrer" class="text-xs text-blue-600 hover:underline">{{ $item->catalogUrl() }}</a>
                        </div>
                        @endif
                        @if($item->restock_urgent_threshold)
                        <div>
                            <p class="mb-1 text-[10px] font-bold uppercase tracking-tight text-gray-500">Restock urgent threshold</p>
                            <p class="text-xs text-gray-600">{{ number_format($item->restock_urgent_threshold, 0, ',', '.') }} units</p>
                        </div>
                        @endif
                    </div>

                    <div class="grid grid-cols-1 gap-6 border-t border-gray-100 pt-4 md:grid-cols-2">
                        <div>
                            <p class="mb-2 text-[10px] font-bold uppercase tracking-widest text-gray-500">Pricing</p>
                            <p class="text-2xl font-black tracking-tight text-gray-900">Rp {{ format_amount($item->effectivePrice(), 0) }}</p>
                            <div class="mt-2 space-y-1 text-sm text-gray-600">
                            @if($canViewCost ?? false)
                            <p data-testid="item-show-base-cost">Base Cost: <span class="font-medium text-gray-800">Rp {{ format_amount($item->effectiveCost(), 0) }}</span></p>
                            @if($item->isAssetLancar() && (float) $item->effectiveCostCnh() > 0)
                            <p data-testid="item-show-cost-cny">Cost (CNY): <span class="font-medium text-gray-800">{{ format_amount($item->effectiveCostCnh(), 2) }}</span></p>
                            @endif
                            @endif
                            @if((float) $item->catalogResellerPrice() > 0)
                            <p data-testid="item-show-reseller-price">Reseller: <span class="font-medium text-gray-800">Rp {{ format_amount($item->catalogResellerPrice(), 0) }}</span></p>
                            @endif
                            </div>
                        </div>
                        <div>
                            <p class="mb-2 text-[10px] font-bold uppercase tracking-widest text-gray-500">Group &amp; Tags</p>
                            <div class="flex flex-wrap items-center gap-2">
                                @if($item->group)
                                <span class="text-xs font-medium text-gray-700">{{ $item->group->name }}</span>
                                @endif
                                @if(!empty($parentGroupUrl))
                                <a href="{{ $parentGroupUrl }}" class="rounded-md border-2 border-blue-200 bg-blue-50 px-2.5 py-1 text-xs font-semibold text-blue-800 hover:bg-blue-100">Parent group</a>
                                @endif
                                @if(!empty($colorwayEditUrl))
                                <a href="{{ $colorwayEditUrl }}" class="rounded-md border-2 border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-800 hover:bg-indigo-100">Edit colorway</a>
                                @endif
                                @forelse($item->tags as $tag)
                                <a href="{{ $tag->itemsIndexFilterUrl($item->type) }}" class="rounded border border-blue-200 bg-blue-50 px-2 py-1 text-[9px] font-bold uppercase tracking-tighter text-blue-600 hover:bg-blue-100 hover:underline">{{ $tag->name }}</a>
                                @empty
                                    @unless($item->group)<span class="text-[10px] text-gray-400">No tags</span>@endunless
                                @endforelse
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if((int) $item->jubelio_item_id > 0)
    <div class="mt-6 overflow-hidden rounded-2xl border border-blue-100 bg-white shadow-sm">
        <div class="flex flex-col gap-2 border-b border-blue-100 bg-blue-50 px-6 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 class="text-sm font-semibold uppercase tracking-wider text-blue-900">Jubelio Inventory</h3>
                <p class="mt-0.5 text-xs text-blue-800">All channels combined (not per warehouse). Per-gudang: mismatch uses Jubelio on hand; available is reference only.</p>
            </div>
            <a href="{{ route('items.jubelio', $item) }}" class="text-xs font-medium text-blue-700 hover:underline">Open Jubelio tab</a>
        </div>
        <div class="p-6">
            @if(! $jubelioLinked)
                <p class="text-sm text-gray-500">This SKU is not linked to Jubelio yet.</p>
            @elseif($jubelioTotal['fetch_failed'] ?? false)
                <p class="text-sm text-red-700">Could not fetch Jubelio stock right now.</p>
            @else
                <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
                    <div class="rounded-xl border border-gray-100 bg-gray-50 p-4">
                        <p class="text-[10px] font-bold uppercase tracking-widest text-gray-500">On hand</p>
                        <p class="mt-1 font-mono text-2xl font-bold text-blue-600" data-testid="jubelio-total-on-hand">{{ $fmtQty($jubelioTotal['on_hand']) }}</p>
                    </div>
                    <div class="rounded-xl border border-gray-100 bg-gray-50 p-4">
                        <p class="text-[10px] font-bold uppercase tracking-widest text-gray-500">On order</p>
                        <p class="mt-1 font-mono text-2xl font-bold text-orange-500" data-testid="jubelio-total-on-order">{{ $fmtQty($jubelioTotal['on_order']) }}</p>
                    </div>
                    <div class="rounded-xl border border-gray-100 bg-gray-50 p-4">
                        <p class="text-[10px] font-bold uppercase tracking-widest text-gray-500">Reserved</p>
                        <p class="mt-1 font-mono text-2xl font-bold text-gray-700" data-testid="jubelio-total-reserved">{{ $fmtQty($jubelioTotal['reserved']) }}</p>
                    </div>
                    <div class="rounded-xl border border-gray-100 bg-gray-50 p-4">
                        <p class="text-[10px] font-bold uppercase tracking-widest text-gray-500">Available</p>
                        <p class="mt-1 font-mono text-2xl font-bold text-green-600" data-testid="jubelio-total-available">{{ $fmtQty($jubelioTotal['available']) }}</p>
                    </div>
                </div>
            @endif
        </div>
    </div>
    @endif

    @include('items.partials.marketplace-links-card', ['item' => $item])

    {{-- Warehouse --}}
    <div class="mt-6">
        <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
            <div class="flex flex-col items-start justify-between gap-3 border-b border-gray-100 px-6 py-4 md:flex-row md:items-center">
                <div class="flex w-full flex-wrap items-center justify-between gap-3 md:w-auto md:flex-1 md:justify-start">
                    <h3 class="text-sm font-semibold uppercase tracking-wider text-gray-900">Warehouse Availability</h3>
                    @if($showDualChannelStockMismatch)
                    <label class="flex items-center gap-2 text-[10px] font-bold uppercase tracking-widest text-amber-800"
                           x-show="loadShopeeStock"
                           data-testid="highlight-dual-stock-mismatch-toggle">
                        <input type="checkbox" x-model="highlightDualStockMismatch" class="rounded border-amber-300 text-amber-600 focus:ring-amber-500">
                        Highlight Aria ≠ Jubelio &amp; Shopee
                    </label>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-4 sm:gap-6">
                    @if($hasShopeeStock)
                    <label class="flex items-center gap-2 text-[10px] font-bold uppercase tracking-widest text-gray-600"
                           data-testid="item-detail-load-shopee">
                        <input type="checkbox" x-model="loadShopeeStock" class="rounded border-gray-300 text-gray-800 focus:ring-gray-400">
                        Load Shopee qty
                        <span x-show="shopeeLoading" x-cloak class="font-normal normal-case text-gray-400">Loading…</span>
                    </label>
                    @endif
                    <label class="flex items-center gap-2 text-[10px] font-bold uppercase tracking-widest text-gray-500">
                        <input type="checkbox" x-model="showZero" class="rounded border-gray-300"> Show empty warehouses
                    </label>
                    <div class="text-xs font-medium text-gray-500">
                        Available:
                        <span class="text-gray-900" data-testid="available-stock">{{ format_amount($activeStock, 0) }} Units</span>
                        @if($qtyOutOfSync)
                            <span class="text-gray-400">·</span>
                            <span class="text-amber-700" data-testid="stored-qty">Stored qty {{ format_amount($storedQty, 0) }}</span>
                        @endif
                        @if($virtualStock != 0)
                            <span class="text-gray-400">·</span>
                            <span class="text-violet-700">{{ format_amount($virtualStock, 0) }} in virtual warehouses</span>
                        @endif
                        @if($deletedStock != 0)
                            <span class="text-gray-400">·</span>
                            <span class="text-rose-700">{{ format_amount($deletedStock, 0) }} in deleted warehouses</span>
                        @endif
                    </div>
                </div>
            </div>
            <div class="p-6">
                <div x-show="loadShopeeStock && shopeeFetchFailed" x-cloak class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800" data-testid="shopee-stock-fetch-failed">
                    Shopee stock could not be loaded. Check OAuth / connection in System Settings.
                </div>
                @include('items.partials.warehouse-stock-grid', [
                    'warehouseItems' => $warehouseItems,
                    'showZero' => 'showZero',
                    'variant' => 'physical',
                    'testId' => 'item-availability',
                    'jubelioByWarehouse' => $jubelioByWarehouse,
                    'hasShopeeStock' => $hasShopeeStock,
                ])

                @if($virtualWarehouseItems->isNotEmpty())
                <div class="mt-6 border-t border-gray-100 pt-4">
                    <button type="button"
                            @click="showVirtualWarehouses = !showVirtualWarehouses"
                            class="flex w-full items-center justify-between rounded-lg border border-violet-200 bg-violet-50 px-4 py-3 text-left text-sm font-semibold text-violet-800 hover:bg-violet-100">
                        <span>Virtual Warehouses ({{ format_amount($virtualStock, 0) }} units, excluded from available)</span>
                        <svg class="h-4 w-4 transition-transform" :class="showVirtualWarehouses ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                    </button>
                    <div x-show="showVirtualWarehouses" x-cloak class="mt-4">
                        @include('items.partials.warehouse-stock-grid', [
                            'warehouseItems' => $virtualWarehouseItems,
                            'showZero' => 'showZero',
                            'variant' => 'virtual',
                            'testId' => 'item-availability-virtual',
                        ])
                    </div>
                </div>
                @endif

                @if($deletedWarehouseItems->isNotEmpty())
                <div class="mt-6 border-t border-gray-100 pt-4">
                    <button type="button"
                            @click="showDeletedWarehouses = !showDeletedWarehouses"
                            class="flex w-full items-center justify-between rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-left text-sm font-semibold text-rose-800 hover:bg-rose-100">
                        <span>Deleted Warehouses ({{ format_amount($deletedStock, 0) }} units)</span>
                        <svg class="h-4 w-4 transition-transform" :class="showDeletedWarehouses ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                    </button>
                    <div x-show="showDeletedWarehouses" x-cloak class="mt-4">
                        @include('items.partials.warehouse-stock-grid', [
                            'warehouseItems' => $deletedWarehouseItems,
                            'showZero' => 'showZero',
                            'variant' => 'deleted',
                            'testId' => 'item-availability-deleted',
                        ])
                    </div>
                </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Shown for items that are sold on a marketplace (or were: they have history). --}}
    @if(($onOrderHistory ?? null) !== null && ($onOrderHistory->total() > 0 || $item->marketplaceLinks->isNotEmpty()))
        @include('items.partials.on-order-history', ['history' => $onOrderHistory])
    @endif
</div>
@endsection

@push('scripts')
<script>
function itemDetailPage(options) {
    return {
        showZero: false,
        showVirtualWarehouses: false,
        showDeletedWarehouses: false,
        highlightDualStockMismatch: true,
        legacyModalOpen: !! options.legacyModalOpen,
        hasShopeeStock: !! options.hasShopeeStock,
        shopeeWarehouseStockUrl: options.shopeeWarehouseStockUrl ?? '',
        loadShopeeStock: false,
        shopeeLoading: false,
        shopeeFetchToken: 0,
        shopeeStocksByWarehouse: {},
        shopeeFetchFailed: false,
        init() {
            if (this.hasShopeeStock) {
                this.$watch('loadShopeeStock', (value) => {
                    if (value) {
                        this.fetchShopeeWarehouseStock();
                    } else {
                        this.shopeeFetchToken++;
                        this.shopeeStocksByWarehouse = {};
                        this.shopeeLoading = false;
                        this.shopeeFetchFailed = false;
                        window.dispatchEvent(new CustomEvent('shopee-stock-updated'));
                    }
                });
            }
        },
        async fetchShopeeWarehouseStock() {
            if (! this.hasShopeeStock || ! this.shopeeWarehouseStockUrl) {
                return;
            }

            const token = ++this.shopeeFetchToken;
            this.shopeeLoading = true;
            this.shopeeFetchFailed = false;

            try {
                const response = await fetch(this.shopeeWarehouseStockUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                if (! response.ok) {
                    throw new Error('Shopee stock request failed');
                }

                const data = await response.json();
                if (token !== this.shopeeFetchToken) {
                    return;
                }

                this.shopeeStocksByWarehouse = data.by_warehouse ?? {};
                this.shopeeFetchFailed = !! data.fetch_failed;
            } catch (e) {
                if (token !== this.shopeeFetchToken) {
                    return;
                }
                this.shopeeFetchFailed = true;
                this.shopeeStocksByWarehouse = {};
            } finally {
                if (token === this.shopeeFetchToken) {
                    this.shopeeLoading = false;
                    window.dispatchEvent(new CustomEvent('shopee-stock-updated'));
                }
            }
        },
        formatMarketplaceQty(value) {
            if (value === null || value === undefined) {
                return '—';
            }

            return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(value);
        },
        shopeeQtyCell(warehouseId, field, highlightMismatch = false) {
            if (! this.loadShopeeStock) {
                return '';
            }
            if (this.shopeeLoading && ! this.shopeeStocksByWarehouse[warehouseId]) {
                return '<span class="text-gray-400">…</span>';
            }

            const shopee = this.shopeeStocksByWarehouse[warehouseId];
            if (! shopee?.has_sync) {
                return '<span class="text-gray-300">—</span>';
            }

            const value = shopee[field];
            if (value === null || value === undefined) {
                return '<span class="text-gray-300">—</span>';
            }

            let classes = 'font-mono tabular-nums';
            if (highlightMismatch && shopee.mismatch) {
                classes += ' font-semibold text-red-600';
            } else {
                classes += ' text-gray-700';
            }

            return '<span class="' + classes + '">' + this.formatMarketplaceQty(value) + '</span>';
        },
        shopeeSumValue(warehouseId, field) {
            const shopee = this.shopeeStocksByWarehouse[warehouseId];
            const value = shopee?.[field];

            return value !== null && value !== undefined ? String(value) : '';
        },
        shopeeCopyValue(warehouseId, field) {
            const shopee = this.shopeeStocksByWarehouse[warehouseId];
            const value = shopee?.[field];

            return value !== null && value !== undefined
                ? this.formatMarketplaceQty(value)
                : '';
        },
        qtyDiffers(a, b) {
            if (b === null || b === undefined) {
                return false;
            }

            return Math.abs(Number(a) - Number(b)) > 0.0001;
        },
        dualStockRowClass(warehouseId, ariaQty, jubelioOnHand, jubelioLinked) {
            if (! this.highlightDualStockMismatch || ! this.loadShopeeStock || ! jubelioLinked) {
                return '';
            }

            const shopee = this.shopeeStocksByWarehouse[warehouseId];
            if (! shopee?.has_sync || shopee.sellable === null) {
                return '';
            }

            if (this.qtyDiffers(ariaQty, jubelioOnHand) && this.qtyDiffers(ariaQty, shopee.sellable)) {
                return 'bg-amber-50 ring-1 ring-inset ring-amber-200';
            }

            return '';
        },
    };
}
</script>
@endpush
