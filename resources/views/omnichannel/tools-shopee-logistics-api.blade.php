@extends('layouts.app')

@section('title', 'Omnichannel — Shopee logistics API')

@section('content')
@php
require resource_path('views/partials/form-control-class-vars.php');
$breadcrumbs = [
    ['title' => 'Omnichannel', 'href' => route('omnichannel.orders.index', ['view' => 'orders'])],
    ['title' => 'Tools', 'href' => route('omnichannel.tools.index')],
    ['title' => 'Shopee logistics API', 'href' => route('omnichannel.tools.shopee-logistics-api.index')],
];
$form = $form ?? [];
$presetLabels = $presetLabels ?? [];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-shopee-logistics-api-page">
    <div class="max-w-3xl">
        <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-100">Shopee logistics API (v2)</h1>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            Maintainer: panggil preset logistics Shopee yang dipakai Aria untuk AWB dan lihat JSON mentah.
            Tidak menulis database Aria — hanya HTTP ke Shopee Open API.
        </p>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
            <a href="{{ route('omnichannel.tools.index') }}" class="text-blue-700 hover:underline dark:text-blue-400">← Tools</a>
            ·
            Permission <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">omnichannel-tools</code> atau superadmin
        </p>
        <p class="mt-2 text-[10px] text-gray-500 dark:text-gray-400">
            <strong>package_number:</strong> kosongkan untuk order tidak split; isi hanya untuk paket split (jangan kirim string kosong).
        </p>
    </div>

    @include('omnichannel.partials.shopee-logistics-api-result', ['result' => $result ?? null])

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="shopee-logistics-api-form-card">
        <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
            <span class="text-sm font-medium text-gray-700 dark:text-gray-200">Parameter panggilan</span>
        </div>
        <form method="post"
              action="{{ route('omnichannel.tools.shopee-logistics-api.invoke') }}"
              class="flex flex-wrap items-end gap-2 p-3"
              data-testid="shopee-logistics-api-form">
            @csrf
            <div class="flex min-w-[12rem] flex-col gap-1">
                <label for="shopee-logistics-order-sn" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">order_sn <span class="text-red-600">*</span></label>
                <input type="text"
                       name="order_sn"
                       id="shopee-logistics-order-sn"
                       value="{{ $form['order_sn'] ?? '' }}"
                       required
                       class="{{ $formControlClassSm }} w-48"
                       data-testid="shopee-logistics-api-order-sn" />
                @error('order_sn')<p class="text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>
            <div class="flex min-w-[8rem] flex-col gap-1">
                <label for="shopee-logistics-shop-id" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">shop_id (opsional)</label>
                <input type="number"
                       name="shop_id"
                       id="shopee-logistics-shop-id"
                       value="{{ $form['shop_id'] ?? '' }}"
                       min="1"
                       class="{{ $formControlClassSm }} w-32"
                       placeholder="auto"
                       data-testid="shopee-logistics-api-shop-id" />
                @error('shop_id')<p class="text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>
            <div class="flex min-w-[10rem] flex-col gap-1">
                <label for="shopee-logistics-package-number" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">package_number (split)</label>
                <input type="text"
                       name="package_number"
                       id="shopee-logistics-package-number"
                       value="{{ $form['package_number'] ?? '' }}"
                       class="{{ $formControlClassSm }} w-40"
                       data-testid="shopee-logistics-api-package-number" />
                @error('package_number')<p class="text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>
            <div class="flex min-w-[16rem] flex-col gap-1">
                <label for="shopee-logistics-preset" class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Endpoint preset</label>
                <select name="preset"
                        id="shopee-logistics-preset"
                        class="{{ $formControlClassSm }} min-w-[16rem]"
                        data-testid="shopee-logistics-api-preset">
                    @foreach($presetLabels as $value => $label)
                    <option value="{{ $value }}" @selected(($form['preset'] ?? '') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('preset')<p class="text-[10px] text-red-600">{{ $message }}</p>@enderror
            </div>
            <button type="submit"
                    class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                    data-testid="shopee-logistics-api-submit">
                Panggil API
            </button>
        </form>
        <p class="px-3 pb-3 text-[10px] text-gray-500 dark:text-gray-400">
            Tanpa <code class="text-[10px]">shop_id</code>, Aria mencoba <code class="text-[10px]">marketplace_order_shadows</code> / <code class="text-[10px]">marketplace_channel_orders</code>, lalu OAuth shop utama.
            <code class="text-[10px]">ship_order</code> / <code class="text-[10px]">update_shipping_order</code> sengaja tidak ada di v1.
        </p>
    </div>
</div>
@endsection