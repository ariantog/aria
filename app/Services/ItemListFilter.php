<?php

namespace App\Services;

use App\Models\Item;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;

class ItemListFilter
{
    /**
     * @param  Builder<Item>|Relation<Item, Item, *>  $query
     */
    public function apply(Builder|Relation $query, Request $request): void
    {
        $code = trim((string) $request->query('code', ''));
        $name = trim((string) $request->query('name', ''));
        $desc = trim((string) $request->query('desc', ''));

        $query->when($code !== '', fn ($q) => $q->filterIndexLookup($code))
            ->when($name !== '', fn ($q) => $q->filterDisplayName($name))
            ->when($desc !== '', fn ($q) => $q->filterDescription($desc));

        $this->applyTagFilters($query, $request);
        $this->applyMarketplaceIdFilters($query, $request);
    }

    /**
     * @return array<int, string>
     */
    public function filterKeys(): array
    {
        return [
            'code',
            'name',
            'desc',
            'jahit',
            'size',
            'warna',
            'item_type',
            'jubelio_item_id',
            'shopee_item_id',
            'shopee_model_id',
            'tiktok_shop_product_id',
            'tiktok_shop_sku_id',
        ];
    }

    /**
     * @param  Builder<Item>|Relation<Item, Item, *>  $query
     */
    public function applyMarketplaceIdFilters(Builder|Relation $query, Request $request): void
    {
        $jubelio = trim((string) $request->query('jubelio_item_id', ''));
        if ($jubelio !== '' && ctype_digit($jubelio) && (int) $jubelio > 0) {
            $query->where('items.jubelio_item_id', (int) $jubelio);
        }

        $shopeeItem = trim((string) $request->query('shopee_item_id', ''));
        if ($shopeeItem !== '' && ctype_digit($shopeeItem) && (int) $shopeeItem > 0) {
            $query->where('items.shopee_item_id', (int) $shopeeItem);
        }

        $shopeeModel = trim((string) $request->query('shopee_model_id', ''));
        if ($shopeeModel !== '' && ctype_digit($shopeeModel) && (int) $shopeeModel > 0) {
            $query->where('items.shopee_model_id', (int) $shopeeModel);
        }

        $ttsProduct = trim((string) $request->query('tiktok_shop_product_id', ''));
        if ($ttsProduct !== '') {
            $query->where('items.tiktok_shop_product_id', $ttsProduct);
        }

        $ttsSku = trim((string) $request->query('tiktok_shop_sku_id', ''));
        if ($ttsSku !== '') {
            $query->where('items.tiktok_shop_sku_id', $ttsSku);
        }
    }

    /**
     * @param  Builder<Item>|Relation<Item, Item, *>  $query
     */
    private function applyTagFilters(Builder|Relation $query, Request $request): void
    {
        $tags = collect([
            $request->input('jahit'),
            $request->input('size'),
            $request->input('warna'),
            $request->input('item_type'),
        ])->flatten()->filter()->toArray();

        $explicit = $request->input('tag_ids', []);
        if (is_array($explicit)) {
            $tags = array_unique(array_merge($tags, $explicit));
        }

        if (! empty($tags)) {
            $query->filterByTags($tags);
        }
    }
}