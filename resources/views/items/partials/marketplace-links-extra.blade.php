@php
    use App\Support\ItemMarketplaceLinkListingLabels;
    use App\Support\ItemMarketplaceLinkUi;

    $channel = strtolower((string) ($channel ?? ''));
    $allowed = ['shopee', 'tiktok'];
    if (! in_array($channel, $allowed, true)) {
        return;
    }

    $shopeePerms = \App\Models\ShopeeStock::getPermissions();
    $tiktokPerms = \App\Models\TikTokShop::getPermissions();

    $canManageMultiLinks = \Illuminate\Support\Facades\Gate::check(\App\Models\Item::getPermissions()['edit'])
        && \Illuminate\Support\Facades\Gate::any([
            \App\Models\Omnichannel::getPermissions()['view'],
            $shopeePerms['sync'],
            $shopeePerms['view'],
            $tiktokPerms['item_link'],
            $tiktokPerms['view'],
        ]);

    $allLinks = $item->relationLoaded('marketplaceLinks')
        ? $item->marketplaceLinks
        : collect();
    $linkListingLabels = $linkListingLabels ?? [];

    require resource_path('views/partials/form-control-class-vars.php');
@endphp

@if($channel === 'shopee')
    @php
        $shopeeLinks = ItemMarketplaceLinkUi::shopeeRows($allLinks);
        $shopeeLinkCount = $shopeeLinks->count();
        $primaryShopeeLinkId = $shopeeLinks->first()?->id;
    @endphp
    <div class="mt-6 overflow-hidden rounded-2xl border border-orange-200 bg-white shadow-sm" data-testid="item-marketplace-shopee-extra-panel">
        <div class="border-b border-orange-100 bg-orange-50/60 px-6 py-4">
            <h3 class="text-sm font-semibold text-gray-900">
                Etalase Shopee lain
                <span class="font-normal text-gray-600" data-testid="item-marketplace-shopee-extra-link-count">({{ $shopeeLinkCount }})</span>
            </h3>
            <p class="mt-0.5 text-xs text-gray-600">
                Etalase lain untuk SKU yang sama. Pasangan di atas tetap link utama; baris tambahan tidak menimpa yang lain.
            </p>
        </div>
        <div class="px-6 py-4">
            @if($shopeeLinks->isNotEmpty())
                <div class="overflow-x-auto" data-testid="item-marketplace-shopee-links-table">
                    <table class="min-w-full text-left text-xs text-gray-700">
                        <thead class="border-b border-gray-100 text-[10px] uppercase tracking-wide text-gray-500">
                            <tr>
                                <th class="py-2 pr-3 font-medium">IDs</th>
                                <th class="py-2 pr-3 font-medium">SKU marketplace</th>
                                <th class="py-2 pr-3 font-medium">Nama produk</th>
                                <th class="py-2 pr-3 font-medium">Label</th>
                                <th class="py-2 pr-3 font-medium"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-50">
                            @foreach($shopeeLinks as $link)
                                <tr data-testid="item-marketplace-shopee-link-row-{{ $link->id }}">
                                    <td class="py-2 pr-3 font-mono">
                                        {{ $link->shopee_item_id }}/{{ $link->shopee_model_id }}
                                        @if((int) $link->id === (int) $primaryShopeeLinkId)
                                            <span class="ml-1 rounded bg-orange-50 px-1.5 py-0.5 text-[10px] text-orange-800">utama</span>
                                        @endif
                                    </td>
                                    @include('items.partials.marketplace-link-listing-cells', ['link' => $link, 'linkListingLabels' => $linkListingLabels])
                                    <td class="py-2 pr-3">{{ $link->label ?: '—' }}</td>
                                    <td class="py-2 pr-3 text-right">
                                        @if($canManageMultiLinks)
                                            @php
                                                $isPrimaryShopeeLink = (int) $link->id === (int) $primaryShopeeLinkId;
                                                if ($isPrimaryShopeeLink && $shopeeLinks->count() > 1) {
                                                    $shopeeDeleteConfirm = 'Hapus link utama Shopee? Baris berikutnya (ID terkecil) menjadi utama.';
                                                } elseif ($isPrimaryShopeeLink) {
                                                    $shopeeDeleteConfirm = 'Hapus link Shopee '.$link->shopee_item_id.'/'.$link->shopee_model_id.'? Kolom SKU akan dikosongkan.';
                                                } else {
                                                    $shopeeDeleteConfirm = 'Hapus baris link Shopee '.$link->shopee_item_id.'/'.$link->shopee_model_id.'?';
                                                }
                                            @endphp
                                            <form method="POST" action="{{ route('items.marketplace-links.destroy', [$item, $link->id]) }}" class="inline" data-testid="item-marketplace-shopee-link-delete-{{ $link->id }}" onsubmit="return confirm(@js($shopeeDeleteConfirm));">
                                                @csrf
                                                <button type="submit" class="text-xs font-medium text-red-700 hover:text-red-900">Hapus</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-500" data-testid="item-marketplace-shopee-extra-empty">Belum ada baris di tabel link. Link utama lewat <strong>Link SKU</strong>; tambah etalase lain di bawah.</p>
            @endif

            @if($canManageMultiLinks)
                <form method="POST" action="{{ route('items.marketplace-links.store', $item) }}" class="mt-4 rounded-lg border border-dashed border-orange-300 bg-orange-50/50 p-3" data-testid="item-marketplace-shopee-add-form">
                    @csrf
                    <input type="hidden" name="channel" value="shopee">
                    <p class="text-[10px] font-semibold uppercase tracking-wide text-orange-800">Tambah link Shopee</p>
                    <div class="mt-2 flex flex-wrap items-end gap-2">
                        <div>
                            <label class="text-[10px] font-medium uppercase text-gray-500" for="shopee_add_item_id">item_id</label>
                            <input type="number" name="shopee_item_id" id="shopee_add_item_id" min="1" required class="{{ $formControlClassSm }} w-36" data-testid="item-marketplace-shopee-add-item-id">
                        </div>
                        <div>
                            <label class="text-[10px] font-medium uppercase text-gray-500" for="shopee_add_model_id">model_id</label>
                            <input type="number" name="shopee_model_id" id="shopee_add_model_id" min="1" required class="{{ $formControlClassSm }} w-36" data-testid="item-marketplace-shopee-add-model-id">
                        </div>
                        <div>
                            <label class="text-[10px] font-medium uppercase text-gray-500" for="shopee_add_label">Label</label>
                            <input type="text" name="label" id="shopee_add_label" maxlength="128" placeholder="etalase lain, utama…" class="{{ $formControlClassSm }} w-40" data-testid="item-marketplace-shopee-add-label">
                        </div>
                        <button type="submit" class="h-9 rounded-lg bg-orange-700 px-4 text-sm font-medium text-white hover:bg-orange-800" data-testid="item-marketplace-shopee-add-submit">Tambah</button>
                    </div>
                    @error('marketplace_link')
                        <p class="mt-2 text-[10px] text-red-600">{{ $message }}</p>
                    @enderror
                </form>
            @else
                <p class="mt-3 text-xs text-amber-800">Untuk menambah link: izin <span class="font-mono">items-edit</span> dan salah satu dari omnichannel / Shopee / TikTok link.</p>
            @endif
        </div>
    </div>
@endif

@if($channel === 'tiktok')
    @php
        $tiktokLinks = ItemMarketplaceLinkUi::tiktokRows($allLinks);
        $tiktokLinkCount = $tiktokLinks->count();
        $primaryTiktokLinkId = $tiktokLinks->first()?->id;
    @endphp
    <div class="mt-6 overflow-hidden rounded-2xl border border-violet-200 bg-white shadow-sm" data-testid="item-marketplace-tiktok-extra-panel">
        <div class="border-b border-violet-100 bg-violet-50/60 px-6 py-4">
            <h3 class="text-sm font-semibold text-gray-900">
                Etalase TikTok / Tokopedia lain
                <span class="font-normal text-gray-600" data-testid="item-marketplace-tiktok-extra-link-count">({{ $tiktokLinkCount }})</span>
            </h3>
            <p class="mt-0.5 text-xs text-gray-600">
                Etalase lain atau kanal kedua dengan product/sku ID berbeda. Link utama tetap dari <strong>Link SKU</strong>.
            </p>
        </div>
        <div class="px-6 py-4">
            @if($tiktokLinks->isNotEmpty())
                <div class="overflow-x-auto" data-testid="item-marketplace-tiktok-links-table">
                    <table class="min-w-full text-left text-xs text-gray-700">
                        <thead class="border-b border-gray-100 text-[10px] uppercase tracking-wide text-gray-500">
                            <tr>
                                <th class="py-2 pr-3 font-medium">Product / SKU ID</th>
                                <th class="py-2 pr-3 font-medium">SKU marketplace</th>
                                <th class="py-2 pr-3 font-medium">Nama produk</th>
                                <th class="py-2 pr-3 font-medium">Label</th>
                                <th class="py-2 pr-3 font-medium"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-50">
                            @foreach($tiktokLinks as $link)
                                <tr data-testid="item-marketplace-tiktok-link-row-{{ $link->id }}">
                                    <td class="py-2 pr-3 font-mono break-all">
                                        {{ $link->tiktok_shop_product_id }} / {{ $link->tiktok_shop_sku_id }}
                                        @if((int) $link->id === (int) $primaryTiktokLinkId)
                                            <span class="ml-1 rounded bg-violet-50 px-1.5 py-0.5 text-[10px] text-violet-800">utama</span>
                                        @endif
                                    </td>
                                    @include('items.partials.marketplace-link-listing-cells', ['link' => $link, 'linkListingLabels' => $linkListingLabels])
                                    <td class="py-2 pr-3">{{ $link->label ?: '—' }}</td>
                                    <td class="py-2 pr-3 text-right">
                                        @if($canManageMultiLinks)
                                            @php
                                                $isPrimaryTiktokLink = (int) $link->id === (int) $primaryTiktokLinkId;
                                                if ($isPrimaryTiktokLink && $tiktokLinks->count() > 1) {
                                                    $tiktokDeleteConfirm = 'Hapus link utama TikTok? Baris berikutnya (ID terkecil) menjadi utama.';
                                                } elseif ($isPrimaryTiktokLink) {
                                                    $tiktokDeleteConfirm = 'Hapus link TikTok ini? Kolom SKU akan dikosongkan.';
                                                } else {
                                                    $tiktokDeleteConfirm = 'Hapus baris link TikTok ini?';
                                                }
                                            @endphp
                                            <form method="POST" action="{{ route('items.marketplace-links.destroy', [$item, $link->id]) }}" class="inline" data-testid="item-marketplace-tiktok-link-delete-{{ $link->id }}" onsubmit="return confirm(@js($tiktokDeleteConfirm));">
                                                @csrf
                                                <button type="submit" class="text-xs font-medium text-red-700 hover:text-red-900">Hapus</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="text-sm text-gray-500" data-testid="item-marketplace-tiktok-extra-empty">Belum ada baris di tabel link.</p>
            @endif

            @if($canManageMultiLinks)
                <form method="POST" action="{{ route('items.marketplace-links.store', $item) }}" class="mt-4 rounded-lg border border-dashed border-violet-300 bg-violet-50/50 p-3" data-testid="item-marketplace-tiktok-add-form">
                    @csrf
                    <input type="hidden" name="channel" value="tiktok">
                    <p class="text-[10px] font-semibold uppercase tracking-wide text-violet-800">Tambah link TikTok / Tokopedia</p>
                    <div class="mt-2 flex flex-wrap items-end gap-2">
                        <div>
                            <label class="text-[10px] font-medium uppercase text-gray-500" for="tiktok_add_product_id">product_id</label>
                            <input type="text" name="tiktok_shop_product_id" id="tiktok_add_product_id" maxlength="64" required class="{{ $formControlClassSm }} w-44" data-testid="item-marketplace-tiktok-add-product-id">
                        </div>
                        <div>
                            <label class="text-[10px] font-medium uppercase text-gray-500" for="tiktok_add_sku_id">sku_id</label>
                            <input type="text" name="tiktok_shop_sku_id" id="tiktok_add_sku_id" maxlength="64" required class="{{ $formControlClassSm }} w-44" data-testid="item-marketplace-tiktok-add-sku-id">
                        </div>
                        <div>
                            <label class="text-[10px] font-medium uppercase text-gray-500" for="tiktok_add_label">Label</label>
                            <input type="text" name="label" id="tiktok_add_label" maxlength="128" placeholder="etalase lain, utama…" class="{{ $formControlClassSm }} w-40" data-testid="item-marketplace-tiktok-add-label">
                        </div>
                        <button type="submit" class="h-9 rounded-lg bg-violet-700 px-4 text-sm font-medium text-white hover:bg-violet-800" data-testid="item-marketplace-tiktok-add-submit">Tambah</button>
                    </div>
                    @error('marketplace_link')
                        <p class="mt-2 text-[10px] text-red-600">{{ $message }}</p>
                    @enderror
                </form>
            @else
                <p class="mt-3 text-xs text-amber-800">Untuk menambah link: izin <span class="font-mono">items-edit</span> dan salah satu dari omnichannel / Shopee / TikTok link.</p>
            @endif
        </div>
    </div>
@endif