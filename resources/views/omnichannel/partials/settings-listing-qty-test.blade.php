@if($canListingQtyTest ?? false)
<div class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-700 dark:border-gray-600 dark:bg-gray-900/40 dark:text-gray-200"
     data-testid="omnichannel-listing-qty-test-link">
    <a href="{{ route('omnichannel.listing-qty-push.index') }}" class="font-medium text-blue-700 hover:underline dark:text-blue-400">Listing qty push</a>
    — uji set / tambah / kurangi qty ke API marketplace untuk SKU ter-link (maintainer).
</div>
@endif