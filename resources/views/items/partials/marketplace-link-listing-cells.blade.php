@php
    use App\Support\ItemMarketplaceLinkListingLabels;

    $labels = ItemMarketplaceLinkListingLabels::forLink($link, $linkListingLabels ?? []);
    $listingSku = $labels['sku'] ?? null;
    $listingName = $labels['name'] ?? null;
@endphp
<td class="py-2 pr-3 font-mono text-xs" data-testid="item-marketplace-link-sku-{{ $link->id }}">{{ $listingSku ?: '—' }}</td>
<td class="py-2 pr-3 text-gray-800" data-testid="item-marketplace-link-name-{{ $link->id }}">{{ $listingName ?: '—' }}</td>