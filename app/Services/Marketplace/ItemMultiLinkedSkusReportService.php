<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ItemMultiLinkedSkusReportService
{
    public const CHANNEL_ALL = 'all';

    public const CHANNEL_SHOPEE = 'shopee';

    public const CHANNEL_TIKTOK = 'tiktok';

    public function tableReady(): bool
    {
        return Schema::hasTable('item_marketplace_links');
    }

    /**
     * @param  array{channel?: string, min_links?: int, q?: string}  $filters
     * @return array{channel: string, min_links: int, q: string}
     */
    public function normalizeFilters(array $filters): array
    {
        $channel = strtolower(trim((string) ($filters['channel'] ?? self::CHANNEL_ALL)));
        if (! in_array($channel, [self::CHANNEL_ALL, self::CHANNEL_SHOPEE, self::CHANNEL_TIKTOK], true)) {
            $channel = self::CHANNEL_ALL;
        }

        $minLinks = (int) ($filters['min_links'] ?? 2);
        if ($minLinks < 2) {
            $minLinks = 2;
        }

        return [
            'channel' => $channel,
            'min_links' => $minLinks,
            'q' => trim((string) ($filters['q'] ?? '')),
        ];
    }

    /**
     * @param  array{channel?: string, min_links?: int, q?: string}  $filters
     */
    public function paginate(array $filters, int $perPage = 50): LengthAwarePaginator
    {
        $filters = $this->normalizeFilters($filters);

        if (! $this->tableReady()) {
            return Item::query()->whereRaw('1 = 0')->paginate($perPage);
        }

        $statsSub = ItemMarketplaceLink::query()
            ->select('item_id')
            ->selectRaw('COUNT(*) as link_total')
            ->selectRaw(
                "SUM(CASE WHEN channel = ? THEN 1 ELSE 0 END) as shopee_count",
                [MarketplaceWebhookRecorder::CHANNEL_SHOPEE],
            )
            ->selectRaw(
                "SUM(CASE WHEN channel = ? THEN 1 ELSE 0 END) as tiktok_count",
                [MarketplaceWebhookRecorder::CHANNEL_TIKTOK],
            )
            ->groupBy('item_id');

        $min = $filters['min_links'];
        if ($filters['channel'] === self::CHANNEL_SHOPEE) {
            $statsSub->having('shopee_count', '>=', $min);
        } elseif ($filters['channel'] === self::CHANNEL_TIKTOK) {
            $statsSub->having('tiktok_count', '>=', $min);
        } else {
            $statsSub->havingRaw(
                '(link_total >= ? OR shopee_count >= ? OR tiktok_count >= ?)',
                [$min, $min, $min],
            );
        }

        /** @var Builder<Item> $query */
        $query = Item::query()
            ->joinSub($statsSub, 'iml_stats', 'iml_stats.item_id', '=', 'items.id')
            ->select('items.*')
            ->addSelect([
                'iml_stats.link_total',
                'iml_stats.shopee_count',
                'iml_stats.tiktok_count',
            ])
            ->with(['marketplaceLinks' => fn ($q) => $q->orderBy('channel')->orderBy('id')])
            ->orderByDesc('iml_stats.link_total')
            ->orderBy('items.code');

        $q = $filters['q'];
        if ($q !== '') {
            $like = '%'.$q.'%';
            $query->where(function (Builder $outer) use ($like, $q) {
                $outer->where('items.code', 'like', $like)
                    ->orWhere('items.name', 'like', $like)
                    ->orWhere('items.legacy_code', 'like', $like);

                if (ctype_digit($q)) {
                    $outer->orWhereExists(function ($sub) use ($q) {
                        $sub->select(DB::raw(1))
                            ->from('item_marketplace_links as iml_search')
                            ->whereColumn('iml_search.item_id', 'items.id')
                            ->where(function ($w) use ($q) {
                                $w->where('iml_search.shopee_item_id', (int) $q)
                                    ->orWhere('iml_search.shopee_model_id', (int) $q);
                            });
                    });
                }

                $outer->orWhereExists(function ($sub) use ($like) {
                    $sub->select(DB::raw(1))
                        ->from('item_marketplace_links as iml_search')
                        ->whereColumn('iml_search.item_id', 'items.id')
                        ->where(function ($w) use ($like) {
                            $w->where('iml_search.tiktok_shop_product_id', 'like', $like)
                                ->orWhere('iml_search.tiktok_shop_sku_id', 'like', $like)
                                ->orWhere('iml_search.label', 'like', $like)
                                ->orWhere('iml_search.shop_ref', 'like', $like);
                        });
                });
            });
        }

        return $query->paginate($perPage)->withQueryString();
    }
}