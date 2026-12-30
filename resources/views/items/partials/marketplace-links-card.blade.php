@php
    use App\Support\ItemMarketplaceLinkListingLabels;
    use App\Support\ItemMarketplaceLinkUi;

    $shopeePerms = \App\Models\ShopeeStock::getPermissions();
    $tiktokPerms = \App\Models\TikTokShop::getPermissions();

    $showJubelio = true;
    $showShopee = \Illuminate\Support\Facades\Gate::check($shopeePerms['view']);
    $showTikTok = \Illuminate\Support\Facades\Gate::any([
        $tiktokPerms['item_link'],
        $tiktokPerms['view'],
    ]);

    $jubelioLinked = (int) ($item->jubelio_item_id ?? 0) > 0;
    $shopeeLinked = (int) ($item->shopee_item_id ?? 0) > 0;
    $tiktokLinked = filled($item->tiktok_shop_product_id);

    $jubelioHref = route('items.jubelio', $item);
    $shopeeHref = route('items.shopee', $item);
    $tiktokHref = route('items.tiktok-shop', $item);

    $canClearLinks = \Illuminate\Support\Facades\Gate::check(\App\Models\Item::getPermissions()['edit'])
        && \Illuminate\Support\Facades\Gate::any([
            \App\Models\Omnichannel::getPermissions()['view'],
            $shopeePerms['sync'],
            $tiktokPerms['item_link'],
        ]);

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

    $shopeeLinks = ItemMarketplaceLinkUi::shopeeRows($allLinks);

    $tiktokLinks = ItemMarketplaceLinkUi::tiktokRows($allLinks);

    $primaryShopeeLinkId = $shopeeLinks->first()?->id;
    $primaryTiktokLinkId = $tiktokLinks->first()?->id;
    $linkListingLabels = $linkListingLabels ?? [];

    $primaryShopeeListing = $shopeeLinks->isNotEmpty()
        ? ItemMarketplaceLinkListingLabels::forLink($shopeeLinks->first(), $linkListingLabels)
        : ['sku' => null, 'name' => null];
    $primaryTiktokListing = $tiktokLinks->isNotEmpty()
        ? ItemMarketplaceLinkListingLabels::forLink($tiktokLinks->first(), $linkListingLabels)
        : ['sku' => null, 'name' => null];

    require resource_path('views/partials/form-control-class-vars.php');
@endphp
@if($showJubelio || $showShopee || $showTikTok)
<div class="mt-6 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm" data-testid="item-marketplace-links-card">
    <div class="border-b border-gray-100 bg-gray-50 px-6 py-4">
        <h3 class="text-sm font-semibold uppercase tracking-wider text-gray-900">Marketplace links</h3>
        <p class="mt-0.5 text-xs text-gray-500">
            Kolom SKU menampilkan link utama (baris ID terkecil). Tambah etalase lain di bawah, atau buka tab <strong>Shopee</strong> / <strong>TikTok Shop</strong> pada item yang sama.
        </p>
    </div>
    <div class="divide-y divide-gray-100">
        @if($showJubelio)
        <div class="flex flex-col gap-3 px-6 py-4 sm:flex-row sm:items-center sm:justify-between" data-testid="item-marketplace-jubelio-row">
            <div class="min-w-0">
                <p class="text-[10px] font-bold uppercase tracking-widest text-blue-700">Jubelio</p>
                <p class="mt-1 text-sm text-gray-900">
                    @if($jubelioLinked)
                        <span class="inline-flex rounded-full border border-blue-200 bg-blue-100 px-2.5 py-0.5 font-mono text-xs text-blue-800" data-testid="item-marketplace-jubelio-id">{{ $item->jubelio_item_id }}</span>
                    @else
                        <span class="text-gray-500" data-testid="item-marketplace-jubelio-unlinked">Not linked</span>
                    @endif
                </p>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <a href="{{ $jubelioHref }}"
                   data-testid="item-marketplace-jubelio-link"
                   class="inline-flex items-center justify-center rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-blue-700">
                    {{ $jubelioLinked ? 'Kelola' : 'Link' }}
                </a>
                @if($canClearLinks && $jubelioLinked)
                    <form method="POST" action="{{ route('items.marketplace-link.clear', $item) }}" class="inline" data-testid="item-marketplace-jubelio-clear-form" onsubmit="return confirm('Hapus link Jubelio untuk SKU {{ $item->code }}?');">
                        @csrf
                        <input type="hidden" name="channel" value="jubelio">
                        <button type="submit" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-medium text-red-800 hover:bg-red-100" data-testid="item-marketplace-jubelio-clear">Clear Jubelio link</button>
                    </form>
                @endif
            </div>
        </div>
        @endif
        @if($showShopee)
        <div class="px-6 py-4" data-testid="item-marketplace-shopee-row">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <p class="text-[10px] font-bold uppercase tracking-widest text-orange-700">Shopee</p>
                    <p class="mt-1 text-sm text-gray-900">
                        @if($shopeeLinked)
                            <span class="inline-flex rounded-full border border-orange-200 bg-orange-100 px-2.5 py-0.5 font-mono text-xs text-orange-900" data-testid="item-marketplace-shopee-id">
                                {{ $item->shopee_item_id }}@if((int) ($item->shopee_model_id ?? 0) > 0)/{{ $item->shopee_model_id }}@endif
                            </span>
                            <span class="ml-1 text-[10px] uppercase text-gray-500">utama</span>
                            <span class="mt-1 block text-xs text-gray-700" data-testid="item-marketplace-shopee-primary-listing">
                                <span class="text-gray-500">SKU marketplace:</span>
                                <span class="font-mono">{{ $primaryShopeeListing['sku'] ?: '—' }}</span>
                                <span class="mx-1 text-gray-300">·</span>
                                <span class="text-gray-500">Nama:</span>
                                {{ $primaryShopeeListing['name'] ?: '—' }}
                            </span>
                        @else
                            <span class="text-gray-500" data-testid="item-marketplace-shopee-unlinked">Not linked</span>
                        @endif
                    </p>
                </div>
                <div class="flex shrink-0 flex-wrap items-center gap-2">
                    <a href="{{ $shopeeHref }}"
                       data-testid="item-marketplace-shopee-link"
                       class="inline-flex items-center justify-center rounded-lg bg-orange-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-orange-700">
                        {{ $shopeeLinked ? 'Kelola' : 'Link' }}
                    </a>
                    @if($canClearLinks && ($shopeeLinked || $shopeeLinks->isNotEmpty()))
                        <form method="POST" action="{{ route('items.marketplace-link.clear', $item) }}" class="inline" data-testid="item-marketplace-shopee-clear-form" onsubmit="return confirm('Hapus semua link Shopee untuk SKU {{ $item->code }}? Kolom dan semua baris link akan dikosongkan.');">
                            @csrf
                            <input type="hidden" name="channel" value="shopee">
                            <button type="submit" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-medium text-red-800 hover:bg-red-100" data-testid="item-marketplace-shopee-clear">Clear semua Shopee</button>
                        </form>
                    @endif
                </div>
            </div>

            @if($shopeeLinks->isNotEmpty())
                <div class="mt-4 overflow-x-auto" data-testid="item-marketplace-shopee-links-table">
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
            @endif

            @if($canManageMultiLinks)
                <form method="POST" action="{{ route('items.marketplace-links.store', $item) }}" class="mt-4 rounded-lg border border-dashed border-orange-200 bg-orange-50/40 p-3" data-testid="item-marketplace-shopee-add-form">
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
            @endif
        </div>
        @endif
        @if($showTikTok)
        <div class="px-6 py-4" data-testid="item-marketplace-tiktok-row">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                    <p class="text-[10px] font-bold uppercase tracking-widest text-violet-700">TikTok / Tokopedia</p>
                    <p class="mt-1 text-sm text-gray-900">
                        @if($tiktokLinked)
                            <span class="font-mono text-xs text-violet-900 break-all" data-testid="item-marketplace-tiktok-id" title="{{ $item->tiktok_shop_product_id }}/{{ $item->tiktok_shop_sku_id }}">
                                {{ $item->tiktok_shop_product_id }}@if(filled($item->tiktok_shop_sku_id))<span class="text-gray-500"> / </span>{{ $item->tiktok_shop_sku_id }}@endif
                            </span>
                            <span class="ml-1 text-[10px] uppercase text-gray-500">utama</span>
                            <span class="mt-1 block text-xs text-gray-700" data-testid="item-marketplace-tiktok-primary-listing">
                                <span class="text-gray-500">SKU marketplace:</span>
                                <span class="font-mono">{{ $primaryTiktokListing['sku'] ?: '—' }}</span>
                                <span class="mx-1 text-gray-300">·</span>
                                <span class="text-gray-500">Nama:</span>
                                {{ $primaryTiktokListing['name'] ?: '—' }}
                            </span>
                        @else
                            <span class="text-gray-500" data-testid="item-marketplace-tiktok-unlinked">Not linked</span>
                        @endif
                    </p>
                </div>
                <div class="flex shrink-0 flex-wrap items-center gap-2">
                    <a href="{{ $tiktokHref }}"
                       data-testid="item-marketplace-tiktok-link"
                       class="inline-flex items-center justify-center rounded-lg bg-violet-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-violet-700">
                        {{ $tiktokLinked ? 'Kelola' : 'Link' }}
                    </a>
                    @if($canClearLinks && ($tiktokLinked || $tiktokLinks->isNotEmpty()))
                        <form method="POST" action="{{ route('items.marketplace-link.clear', $item) }}" class="inline" data-testid="item-marketplace-tiktok-clear-form" onsubmit="return confirm('Hapus semua link TikTok untuk SKU {{ $item->code }}? Kolom dan semua baris link akan dikosongkan.');">
                            @csrf
                            <input type="hidden" name="channel" value="tiktok">
                            <button type="submit" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-medium text-red-800 hover:bg-red-100" data-testid="item-marketplace-tiktok-clear">Clear semua TikTok</button>
                        </form>
                    @endif
                </div>
            </div>

            @if($tiktokLinks->isNotEmpty())
                <div class="mt-4 overflow-x-auto" data-testid="item-marketplace-tiktok-links-table">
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
            @endif

            @if($canManageMultiLinks)
                <form method="POST" action="{{ route('items.marketplace-links.store', $item) }}" class="mt-4 rounded-lg border border-dashed border-violet-200 bg-violet-50/40 p-3" data-testid="item-marketplace-tiktok-add-form">
                    @csrf
                    <input type="hidden" name="channel" value="tiktok">
                    <p class="text-[10px] font-semibold uppercase tracking-wide text-violet-800">Tambah link TikTok</p>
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
                </form>
            @endif
        </div>
        @endif
    </div>
</div>
@endif