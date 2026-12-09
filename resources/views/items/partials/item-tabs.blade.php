@php
    $base = ($isAsset ?? false) ? '/assetlancar' : '/items';
    $active = $active ?? 'Detail';
    $tabs = [
        ['Detail', $base.'/'.$item->id],
        ['Transaction', $base.'/'.$item->id.'/transactions'],
        ['Stats', $base.'/'.$item->id.'/stats'],
        ['Jubelio', route('items.jubelio', $item->id)],
    ];
    if (\Illuminate\Support\Facades\Gate::check(\App\Models\ShopeeStock::getPermissions()['view'])) {
        $tabs[] = ['Shopee', route('items.shopee', $item->id)];
    }
    $mpSyncPerms = \App\Models\ItemMarketplaceStockSync::getPermissions();
    if (\Illuminate\Support\Facades\Gate::check($mpSyncPerms['view'])) {
        $mpSyncRoute = ($isAsset ?? false)
            ? route('assetlancar.marketplace-sync', $item->id)
            : route('items.marketplace-sync', $item->id);
        $tabs[] = ['Sync to MP', $mpSyncRoute];
    }
    $tiktokPerms = \App\Models\TikTokShop::getPermissions();
    if (\Illuminate\Support\Facades\Gate::any([$tiktokPerms['item_link'], $tiktokPerms['view']])) {
        $tabs[] = ['TikTok Shop', route('items.tiktok-shop', $item->id)];
    }
@endphp
<div class="mb-6 flex overflow-x-auto border-b border-gray-200">
    @foreach($tabs as [$label, $href])
    <a href="{{ $href }}"
       class="border-b-2 px-6 py-3 text-sm font-medium transition-all {{ $active === $label ? 'border-blue-600 text-blue-600' : 'border-transparent text-gray-500 hover:border-gray-300 hover:text-gray-900' }}">
        {{ $label }}
    </a>
    @endforeach
</div>
