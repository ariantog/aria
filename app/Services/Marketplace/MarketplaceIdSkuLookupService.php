<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use Illuminate\Support\Facades\Schema;

/**
 * Reverse lookup: Shopee / TikTok marketplace ids → Aria SKU (link table + legacy item columns).
 */
class MarketplaceIdSkuLookupService
{
    public function __construct(
        private ItemMarketplaceLinkResolver $linkResolver,
    ) {}

    /**
     * @return array{
     *     query: string,
     *     mode: 'empty'|'pair'|'single',
     *     rows: list<array{
     *         item_id: int,
     *         item_code: string,
     *         item_name: string,
     *         item_show_url: string,
     *         channel: string,
     *         channel_label: string,
     *         marketplace_label: string,
     *         matched_on: string,
     *         source: string,
     *         shop_ref: string,
     *         link_id: int|null,
     *     }>,
     *     hints: list<string>,
     * }
     */
    public function lookup(string $rawQuery): array
    {
        $query = trim($rawQuery);
        if ($query === '') {
            return [
                'query' => '',
                'mode' => 'empty',
                'rows' => [],
                'hints' => [],
            ];
        }

        if (str_contains($query, '/')) {
            return $this->lookupPair($query);
        }

        return $this->lookupSingle($query);
    }

    /**
     * @return array{query: string, mode: 'pair', rows: list<array<string, mixed>>, hints: list<string>}
     */
    private function lookupPair(string $query): array
    {
        $parts = array_values(array_filter(array_map('trim', explode('/', $query)), fn (string $p) => $p !== ''));
        if (count($parts) < 2) {
            return [
                'query' => $query,
                'mode' => 'pair',
                'rows' => [],
                'hints' => ['Format pasangan: item_id/model_id (Shopee) atau product_id/sku_id (TikTok), dipisah /.'],
            ];
        }

        [$left, $right] = [$parts[0], $parts[1]];
        $rows = [];

        if (ctype_digit($left) && ctype_digit($right)) {
            $rows = array_merge(
                $rows,
                $this->rowsForShopeePair((int) $left, (int) $right),
            );
        }

        $rows = array_merge(
            $rows,
            $this->rowsForTikTokPair($left, $right),
        );

        $rows = $this->finalizeRows($rows);

        return [
            'query' => $query,
            'mode' => 'pair',
            'rows' => $rows,
            'hints' => $this->buildHints($rows, pairMode: true),
        ];
    }

    /**
     * @return array{query: string, mode: 'single', rows: list<array<string, mixed>>, hints: list<string>}
     */
    private function lookupSingle(string $token): array
    {
        $rows = [];
        $isNumeric = ctype_digit($token);

        if ($isNumeric) {
            $intVal = (int) $token;
            if ($intVal > 0) {
                $rows = array_merge(
                    $rows,
                    $this->rowsForShopeeScalar('shopee_item_id', $intVal),
                    $this->rowsForShopeeScalar('shopee_model_id', $intVal),
                );
            }
        }

        $rows = array_merge(
            $rows,
            $this->rowsForTikTokScalar('tiktok_shop_product_id', $token),
            $this->rowsForTikTokScalar('tiktok_shop_sku_id', $token),
        );

        $rows = $this->finalizeRows($rows);

        return [
            'query' => $token,
            'mode' => 'single',
            'rows' => $rows,
            'hints' => $this->buildHints($rows, pairMode: false),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsForShopeePair(int $itemId, int $modelId): array
    {
        if ($itemId <= 0 || $modelId <= 0) {
            return [];
        }

        $rows = [];

        if ($this->linkResolver->tableReady()) {
            $links = ItemMarketplaceLink::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('shopee_item_id', $itemId)
                ->where('shopee_model_id', $modelId)
                ->orderBy('id')
                ->get();

            foreach ($links as $link) {
                $rows[] = $this->rowFromShopeeLink($link, 'shopee_item_id + shopee_model_id (pasangan)');
            }
        }

        $legacy = Item::query()
            ->where('shopee_item_id', $itemId)
            ->where('shopee_model_id', $modelId)
            ->orderBy('id')
            ->get();

        foreach ($legacy as $item) {
            $rows[] = $this->rowFromShopeeLegacy($item, $itemId, $modelId, 'shopee_item_id + shopee_model_id (pasangan)');
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsForTikTokPair(string $productId, string $skuId): array
    {
        $productId = trim($productId);
        $skuId = trim($skuId);
        if ($productId === '' || $skuId === '') {
            return [];
        }

        $rows = [];

        if ($this->linkResolver->tableReady()) {
            $links = ItemMarketplaceLink::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('tiktok_shop_product_id', $productId)
                ->where('tiktok_shop_sku_id', $skuId)
                ->orderBy('id')
                ->get();

            foreach ($links as $link) {
                $rows[] = $this->rowFromTikTokLink($link, 'tiktok_shop_product_id + tiktok_shop_sku_id (pasangan)');
            }
        }

        $legacy = Item::query()
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->orderBy('id')
            ->get();

        foreach ($legacy as $item) {
            $rows[] = $this->rowFromTikTokLegacy($item, $productId, $skuId, 'tiktok_shop_product_id + tiktok_shop_sku_id (pasangan)');
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsForShopeeScalar(string $field, int $value): array
    {
        $rows = [];
        $matchedOn = $field;

        if ($this->linkResolver->tableReady()) {
            $links = ItemMarketplaceLink::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where($field, $value)
                ->orderBy('id')
                ->get();

            foreach ($links as $link) {
                $rows[] = $this->rowFromShopeeLink($link, $matchedOn);
            }
        }

        $legacyQuery = Item::query()->where($field, $value)->orderBy('id');
        foreach ($legacyQuery->get() as $item) {
            $rows[] = $this->rowFromShopeeLegacy(
                $item,
                (int) $item->shopee_item_id,
                (int) $item->shopee_model_id,
                $matchedOn,
            );
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rowsForTikTokScalar(string $field, string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }

        $rows = [];
        $matchedOn = $field;

        if ($this->linkResolver->tableReady()) {
            $links = ItemMarketplaceLink::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where($field, $value)
                ->orderBy('id')
                ->get();

            foreach ($links as $link) {
                $rows[] = $this->rowFromTikTokLink($link, $matchedOn);
            }
        }

        foreach (Item::query()->where($field, $value)->orderBy('id')->get() as $item) {
            $rows[] = $this->rowFromTikTokLegacy(
                $item,
                (string) $item->tiktok_shop_product_id,
                (string) $item->tiktok_shop_sku_id,
                $matchedOn,
            );
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFromShopeeLink(ItemMarketplaceLink $link, string $matchedOn): array
    {
        return [
            'dedupe_key' => 'link-shopee-'.$link->id,
            'item_id' => (int) $link->item_id,
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'channel_label' => 'Shopee',
            'marketplace_label' => (int) $link->shopee_item_id.'/'.(int) $link->shopee_model_id,
            'matched_on' => $matchedOn,
            'source' => 'item_marketplace_links',
            'shop_ref' => trim((string) $link->shop_ref),
            'link_id' => (int) $link->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFromShopeeLegacy(Item $item, int $itemId, int $modelId, string $matchedOn): array
    {
        return [
            'dedupe_key' => 'legacy-shopee-'.$item->id.'-'.$itemId.'-'.$modelId,
            'item_id' => (int) $item->id,
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'channel_label' => 'Shopee',
            'marketplace_label' => $itemId.'/'.$modelId,
            'matched_on' => $matchedOn,
            'source' => 'items (kolom legacy)',
            'shop_ref' => '',
            'link_id' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFromTikTokLink(ItemMarketplaceLink $link, string $matchedOn): array
    {
        $productId = trim((string) $link->tiktok_shop_product_id);
        $skuId = trim((string) $link->tiktok_shop_sku_id);

        return [
            'dedupe_key' => 'link-tiktok-'.$link->id,
            'item_id' => (int) $link->item_id,
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'channel_label' => 'TikTok Shop',
            'marketplace_label' => $productId.'/'.$skuId,
            'matched_on' => $matchedOn,
            'source' => 'item_marketplace_links',
            'shop_ref' => trim((string) $link->shop_ref),
            'link_id' => (int) $link->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rowFromTikTokLegacy(Item $item, string $productId, string $skuId, string $matchedOn): array
    {
        return [
            'dedupe_key' => 'legacy-tiktok-'.$item->id.'-'.$productId.'-'.$skuId,
            'item_id' => (int) $item->id,
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'channel_label' => 'TikTok Shop',
            'marketplace_label' => $productId.'/'.$skuId,
            'matched_on' => $matchedOn,
            'source' => 'items (kolom legacy)',
            'shop_ref' => '',
            'link_id' => null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function finalizeRows(array $rows): array
    {
        $unique = [];
        foreach ($rows as $row) {
            $key = (string) ($row['dedupe_key'] ?? '');
            if ($key === '' || isset($unique[$key])) {
                continue;
            }
            $unique[$key] = $row;
        }

        $itemIds = collect($unique)->pluck('item_id')->unique()->filter()->all();
        $items = Item::query()->whereIn('id', $itemIds)->get()->keyBy('id');

        $final = [];
        foreach ($unique as $row) {
            $item = $items->get((int) $row['item_id']);
            if ($item === null) {
                continue;
            }
            unset($row['dedupe_key']);
            $row['item_code'] = (string) $item->code;
            $row['item_name'] = (string) $item->name;
            $row['item_show_url'] = $item->showUrl();
            $final[] = $row;
        }

        usort($final, function (array $a, array $b): int {
            $cmp = strcmp((string) $a['channel'], (string) $b['channel']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) $a['item_code'], (string) $b['item_code']);
        });

        return $final;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function buildHints(array $rows, bool $pairMode): array
    {
        $hints = [];
        if ($rows === []) {
            return $hints;
        }

        $distinctItems = collect($rows)->pluck('item_id')->unique();
        if ($distinctItems->count() > 1) {
            $hints[] = 'Beberapa SKU Aria berbeda cocok dengan ID ini — periksa baris dan tautan item.';
        }

        $byItem = collect($rows)->groupBy('item_id');
        foreach ($byItem as $itemId => $group) {
            if ($group->count() > 1) {
                $hints[] = 'Satu SKU Aria (#'.$itemId.') punya lebih dari satu baris link marketplace untuk pencarian ini.';
                break;
            }
        }

        if (! $pairMode) {
            $matchedFields = collect($rows)->pluck('matched_on')->unique();
            if ($matchedFields->contains('shopee_model_id') && ! $matchedFields->contains('shopee_item_id')) {
                $hints[] = 'Hanya model_id Shopee — banyak variasi bisa berbagi model; gunakan item_id/model_id untuk hasil tepat.';
            }
        }

        return $hints;
    }

    public function tableReady(): bool
    {
        return Schema::hasTable('item_marketplace_links');
    }
}