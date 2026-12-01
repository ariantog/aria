<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use Illuminate\Support\Collection;

class MarketplaceLinkDuplicateReportService
{
    /**
     * @return array{
     *     shopee: list<array{key: string, shopee_item_id: int, shopee_model_id: int, count: int, items: list<array<string, mixed>>}>,
     *     tiktok: list<array{key: string, tiktok_shop_product_id: string, tiktok_shop_sku_id: string, count: int, items: list<array<string, mixed>>}>,
     *     jubelio: list<array{key: string, jubelio_item_id: int, count: int, items: list<array<string, mixed>>}>,
     * }
     */
    public function groupedDuplicates(): array
    {
        return [
            'shopee' => $this->duplicateGroupsForShopee(),
            'tiktok' => $this->duplicateGroupsForTikTok(),
            'jubelio' => $this->duplicateGroupsForJubelio(),
        ];
    }

    /**
     * @return list<array{key: string, shopee_item_id: int, shopee_model_id: int, count: int, items: list<array<string, mixed>>}>
     */
    private function duplicateGroupsForShopee(): array
    {
        $groups = Item::query()
            ->where('shopee_item_id', '>', 0)
            ->where('shopee_model_id', '>', 0)
            ->selectRaw('shopee_item_id, shopee_model_id, COUNT(*) as duplicate_count')
            ->groupBy('shopee_item_id', 'shopee_model_id')
            ->having('duplicate_count', '>', 1)
            ->orderByDesc('duplicate_count')
            ->get();

        return $this->hydrateShopeeGroups($groups);
    }

    /**
     * @return list<array{key: string, tiktok_shop_product_id: string, tiktok_shop_sku_id: string, count: int, items: list<array<string, mixed>>}>
     */
    private function duplicateGroupsForTikTok(): array
    {
        $groups = Item::query()
            ->whereNotNull('tiktok_shop_product_id')
            ->where('tiktok_shop_product_id', '!=', '')
            ->whereNotNull('tiktok_shop_sku_id')
            ->where('tiktok_shop_sku_id', '!=', '')
            ->selectRaw('tiktok_shop_product_id, tiktok_shop_sku_id, COUNT(*) as duplicate_count')
            ->groupBy('tiktok_shop_product_id', 'tiktok_shop_sku_id')
            ->having('duplicate_count', '>', 1)
            ->orderByDesc('duplicate_count')
            ->get();

        return $this->hydrateTikTokGroups($groups);
    }

    /**
     * @return list<array{key: string, jubelio_item_id: int, count: int, items: list<array<string, mixed>>}>
     */
    private function duplicateGroupsForJubelio(): array
    {
        $groups = Item::query()
            ->where('jubelio_item_id', '>', 0)
            ->selectRaw('jubelio_item_id, COUNT(*) as duplicate_count')
            ->groupBy('jubelio_item_id')
            ->having('duplicate_count', '>', 1)
            ->orderByDesc('duplicate_count')
            ->get();

        return $this->hydrateJubelioGroups($groups);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function flatRowsForConsole(): array
    {
        $rows = [];
        $grouped = $this->groupedDuplicates();

        foreach ($grouped['shopee'] as $group) {
            foreach ($group['items'] as $item) {
                $rows[] = array_merge($item, [
                    'channel' => 'shopee',
                    'link_key' => $group['key'],
                    'group_count' => $group['count'],
                ]);
            }
        }

        foreach ($grouped['tiktok'] as $group) {
            foreach ($group['items'] as $item) {
                $rows[] = array_merge($item, [
                    'channel' => 'tiktok',
                    'link_key' => $group['key'],
                    'group_count' => $group['count'],
                ]);
            }
        }

        foreach ($grouped['jubelio'] as $group) {
            foreach ($group['items'] as $item) {
                $rows[] = array_merge($item, [
                    'channel' => 'jubelio',
                    'link_key' => $group['key'],
                    'group_count' => $group['count'],
                ]);
            }
        }

        return $rows;
    }

    /**
     * @param  Collection<int, object>  $groups
     * @return list<array{key: string, shopee_item_id: int, shopee_model_id: int, count: int, items: list<array<string, mixed>>}>
     */
    private function hydrateShopeeGroups(Collection $groups): array
    {
        $out = [];

        foreach ($groups as $row) {
            $itemId = (int) $row->shopee_item_id;
            $modelId = (int) $row->shopee_model_id;
            $items = $this->loadItems(fn ($q) => $q
                ->where('shopee_item_id', $itemId)
                ->where('shopee_model_id', $modelId));

            $out[] = [
                'key' => $itemId.'/'.$modelId,
                'shopee_item_id' => $itemId,
                'shopee_model_id' => $modelId,
                'count' => (int) $row->duplicate_count,
                'items' => $items,
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, object>  $groups
     * @return list<array{key: string, tiktok_shop_product_id: string, tiktok_shop_sku_id: string, count: int, items: list<array<string, mixed>>}>
     */
    private function hydrateTikTokGroups(Collection $groups): array
    {
        $out = [];

        foreach ($groups as $row) {
            $productId = (string) $row->tiktok_shop_product_id;
            $skuId = (string) $row->tiktok_shop_sku_id;
            $items = $this->loadItems(fn ($q) => $q
                ->where('tiktok_shop_product_id', $productId)
                ->where('tiktok_shop_sku_id', $skuId));

            $out[] = [
                'key' => $productId.' / '.$skuId,
                'tiktok_shop_product_id' => $productId,
                'tiktok_shop_sku_id' => $skuId,
                'count' => (int) $row->duplicate_count,
                'items' => $items,
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, object>  $groups
     * @return list<array{key: string, jubelio_item_id: int, count: int, items: list<array<string, mixed>>}>
     */
    private function hydrateJubelioGroups(Collection $groups): array
    {
        $out = [];

        foreach ($groups as $row) {
            $jubelioId = (int) $row->jubelio_item_id;
            $items = $this->loadItems(fn ($q) => $q->where('jubelio_item_id', $jubelioId));

            $out[] = [
                'key' => (string) $jubelioId,
                'jubelio_item_id' => $jubelioId,
                'count' => (int) $row->duplicate_count,
                'items' => $items,
            ];
        }

        return $out;
    }

    /**
     * @param  callable(\Illuminate\Database\Eloquent\Builder<Item>): void  $scope
     * @return list<array<string, mixed>>
     */
    private function loadItems(callable $scope): array
    {
        $query = Item::query()->withSum(['warehouseItems as warehouse_qty_sum'], 'quantity');
        $scope($query);

        return $query
            ->orderBy('id')
            ->get()
            ->map(fn (Item $item) => [
                'id' => $item->id,
                'code' => $item->code,
                'name' => $item->name,
                'warehouse_qty_sum' => (float) ($item->warehouse_qty_sum ?? 0),
                'show_url' => $item->showUrl(),
            ])
            ->all();
    }
}