@php
$filters = $filters ?? [];
@endphp
<div class="flex w-full flex-wrap items-end gap-2 border-t border-dashed border-gray-200 pt-2 md:basis-full">
    <span class="w-full text-[10px] font-semibold uppercase tracking-wide text-gray-500">Marketplace IDs</span>
    <div class="flex flex-col gap-1">
        <label class="text-xs font-medium uppercase text-gray-500" for="filter-jubelio-item-id">Jubelio item</label>
        <input type="text"
               name="jubelio_item_id"
               id="filter-jubelio-item-id"
               value="{{ $filters['jubelio_item_id'] ?? '' }}"
               inputmode="numeric"
               placeholder="e.g. 12345"
               data-testid="items-filter-jubelio-item-id"
               class="w-28 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm">
    </div>
    <div class="flex flex-col gap-1">
        <label class="text-xs font-medium uppercase text-gray-500" for="filter-shopee-item-id">Shopee item</label>
        <input type="text"
               name="shopee_item_id"
               id="filter-shopee-item-id"
               value="{{ $filters['shopee_item_id'] ?? '' }}"
               inputmode="numeric"
               placeholder="item id"
               data-testid="items-filter-shopee-item-id"
               class="w-28 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm">
    </div>
    <div class="flex flex-col gap-1">
        <label class="text-xs font-medium uppercase text-gray-500" for="filter-shopee-model-id">Shopee model</label>
        <input type="text"
               name="shopee_model_id"
               id="filter-shopee-model-id"
               value="{{ $filters['shopee_model_id'] ?? '' }}"
               inputmode="numeric"
               placeholder="optional"
               data-testid="items-filter-shopee-model-id"
               class="w-28 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm">
    </div>
    <div class="flex flex-col gap-1">
        <label class="text-xs font-medium uppercase text-gray-500" for="filter-tiktok-product-id">TikTok product</label>
        <input type="text"
               name="tiktok_shop_product_id"
               id="filter-tiktok-product-id"
               value="{{ $filters['tiktok_shop_product_id'] ?? '' }}"
               placeholder="product id"
               data-testid="items-filter-tiktok-product-id"
               class="w-36 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm">
    </div>
    <div class="flex flex-col gap-1">
        <label class="text-xs font-medium uppercase text-gray-500" for="filter-tiktok-sku-id">TikTok SKU</label>
        <input type="text"
               name="tiktok_shop_sku_id"
               id="filter-tiktok-sku-id"
               value="{{ $filters['tiktok_shop_sku_id'] ?? '' }}"
               placeholder="optional"
               data-testid="items-filter-tiktok-sku-id"
               class="w-36 rounded-md border border-gray-300 px-2.5 py-1.5 text-sm">
    </div>
</div>