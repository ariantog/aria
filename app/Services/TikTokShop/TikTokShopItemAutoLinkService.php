<?php

namespace App\Services\TikTokShop;

use App\Enums\ItemType;
use App\Models\Item;
use App\Models\TikTokShopItemLinkAttempt;
use App\Models\TikTokShopItemLinkRunner;
use App\Models\TiktokShopSync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TikTokShopItemAutoLinkService
{
    public const MAX_ATTEMPTS = 21;

    public const RETRY_SPACING_HOURS = 24;

    public const RETRY_CAMPAIGN_DAYS = 21;

    public const ROLLING_WINDOW_SIZE = 5000;

    public const HOURLY_CALL_CAP = 200;

    public const DEFAULT_BATCH_PER_RUN = 50;

    protected ?int $cachedRollingMinId = null;

    public function __construct(
        protected TikTokShopItemSearchService $search,
        protected TikTokShopItemLinkApplier $applier,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('marketplace.item_auto_link.tiktok', false);
    }

    public function runner(): TikTokShopItemLinkRunner
    {
        return TikTokShopItemLinkRunner::state();
    }

    public function pause(): void
    {
        $this->runner()->update(['paused' => true]);
    }

    public function resume(): void
    {
        $this->runner()->update(['paused' => false]);
    }

    /**
     * @return array{processed: int, linked: int, remaining_budget: int}
     */
    public function processBatch(int $maxItems): array
    {
        if (! $this->isEnabled()) {
            return ['processed' => 0, 'linked' => 0, 'remaining_budget' => $this->remainingHourlyBudget()];
        }

        $runner = $this->runner();
        if ($runner->paused) {
            return ['processed' => 0, 'linked' => 0, 'remaining_budget' => $this->remainingHourlyBudget()];
        }

        $linked = 0;
        $processed = 0;
        $budget = $this->remainingHourlyBudget();

        while ($processed < $maxItems && $budget > 0) {
            $item = $this->pickNextItem();
            if ($item === null) {
                break;
            }

            $result = $this->discoverForItem($item);
            $processed++;
            if ($result['outcome'] === TikTokShopItemLinkAttempt::OUTCOME_LINKED) {
                $linked++;
            }

            if ($result['counted_api_call'] > 0) {
                $budget = $this->remainingHourlyBudget();
            }
        }

        $runner->update(['last_run_at' => now()]);

        return [
            'processed' => $processed,
            'linked' => $linked,
            'remaining_budget' => $this->remainingHourlyBudget(),
        ];
    }

    /**
     * @return array{outcome: string, counted_api_call: int, message: string}
     */
    public function discoverForItem(Item $item): array
    {
        if (! MarketplaceUnlinkedItemsService::isTikTokUnlinked($item)) {
            return $this->skipped('Already linked');
        }

        if (! $this->search->isReady()) {
            return $this->skipped('TikTok Partner API not authorized');
        }

        if (! $this->itemIsEligible($item)) {
            return $this->skipped('Not eligible');
        }

        if ($this->isExhausted($item->id)) {
            return $this->skipped('Attempt cap reached');
        }

        if (! $this->dueForRetry($item->id)) {
            return $this->skipped('Retry spacing');
        }

        if ($this->remainingHourlyBudget() <= 0) {
            return $this->skipped('Hourly cap');
        }

        $searchQ = $this->resolveSearchQuery($item);
        $rows = $this->search->searchForItem($item, $searchQ);
        $apiCalls = $this->estimateSearchApiCalls($searchQ, $item);

        $this->incrementHourlyCalls($apiCalls);

        $exactRows = array_values(array_filter(
            $rows,
            fn (array $row) => ($row['exact_match'] ?? false) === true,
        ));
        $candidates = count($rows);

        if (count($exactRows) === 1) {
            $match = $exactRows[0];
            $productId = (string) ($match['product_id'] ?? '');
            $skuId = (string) ($match['sku_id'] ?? '');

            $applied = $this->applier->apply($item, $productId, $skuId, $rows);
            if ($applied['ok'] ?? false) {
                return $this->recordAttempt(
                    $item,
                    TikTokShopItemLinkAttempt::OUTCOME_LINKED,
                    $searchQ,
                    $productId,
                    $skuId,
                    $candidates,
                    null,
                    null,
                    $apiCalls,
                );
            }

            $message = (string) ($applied['message'] ?? 'Link apply failed');
            $outcome = str_contains(strtolower($message), 'tidak jelas')
                ? TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS
                : TikTokShopItemLinkAttempt::OUTCOME_NO_MATCH;

            return $this->recordAttempt(
                $item,
                $outcome,
                $searchQ,
                null,
                null,
                $candidates,
                null,
                $message,
                $apiCalls,
            );
        }

        if (count($exactRows) > 1) {
            return $this->recordAttempt(
                $item,
                TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS,
                $searchQ,
                null,
                null,
                count($exactRows),
                null,
                'Multiple exact seller_sku matches',
                $apiCalls,
            );
        }

        $apiError = $this->search->formatLastErrorForUser();
        if ($apiError !== null && $rows === []) {
            return $this->recordAttempt(
                $item,
                TikTokShopItemLinkAttempt::OUTCOME_API_ERROR,
                $searchQ,
                null,
                null,
                0,
                null,
                $apiError,
                $apiCalls,
            );
        }

        return $this->recordAttempt(
            $item,
            TikTokShopItemLinkAttempt::OUTCOME_NO_MATCH,
            $searchQ,
            null,
            null,
            $candidates,
            null,
            null,
            $apiCalls,
        );
    }

    protected function estimateSearchApiCalls(string $searchQ, Item $item): int
    {
        $ariaSku = strtoupper(trim((string) $item->code));
        $legacy = strtoupper(trim((string) ($item->legacy_code ?? '')));
        $query = trim($searchQ);

        $sellerSkus = array_values(array_unique(array_filter([
            $query !== '' ? $query : null,
            $ariaSku !== '' ? $ariaSku : null,
            $legacy !== '' && $legacy !== $ariaSku ? $legacy : null,
        ])));

        if ($sellerSkus === []) {
            return 0;
        }

        return max(1, (int) ceil(count($sellerSkus) / 10));
    }

    public function resolveSearchQuery(Item $item): string
    {
        $code = trim((string) $item->code);
        $legacy = trim((string) ($item->legacy_code ?? ''));
        $inRollingWindow = (int) $item->id >= $this->rollingWindowMinItemId();

        if ($inRollingWindow && $legacy !== '' && strcasecmp($legacy, $code) !== 0) {
            $last = $this->lastAttempt($item->id);
            if ($last !== null
                && strcasecmp($last->search_q, $legacy) === 0
                && $last->outcome !== TikTokShopItemLinkAttempt::OUTCOME_LINKED) {
                return $code;
            }

            return $legacy;
        }

        return $code;
    }

    public function itemIsEligible(Item $item): bool
    {
        if ($item->deleted_at !== null) {
            return false;
        }

        $type = ItemType::coerce($item->type);
        if ($type !== ItemType::ITEM && $type !== ItemType::ASSET_LANCAR) {
            return false;
        }

        if (! $this->itemIdInAutoLinkScope((int) $item->id, $item->created_at)) {
            return false;
        }

        return $this->hasStockInMappedWarehouses((int) $item->id);
    }

    public function hasStockInMappedWarehouses(int $itemId): bool
    {
        $warehouseIds = $this->mappedWarehouseIds();
        if ($warehouseIds === []) {
            return false;
        }

        return WarehouseItem::query()
            ->where('item_id', $itemId)
            ->whereIn('warehouse_id', $warehouseIds)
            ->forAvailableStock()
            ->where('quantity', '>', 0)
            ->exists();
    }

    /**
     * @return list<int>
     */
    public function mappedWarehouseIds(): array
    {
        if (! Schema::hasTable('tiktok_shop_syncs')) {
            return [];
        }

        return TiktokShopSync::query()
            ->where('warehouse_id', '>', 0)
            ->distinct()
            ->pluck('warehouse_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function isExhausted(int $itemId): bool
    {
        return $this->failedAttemptCount($itemId) >= self::MAX_ATTEMPTS;
    }

    public function failedAttemptCount(int $itemId): int
    {
        return (int) TikTokShopItemLinkAttempt::query()
            ->where('item_id', $itemId)
            ->whereIn('outcome', [
                TikTokShopItemLinkAttempt::OUTCOME_NO_MATCH,
                TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS,
                TikTokShopItemLinkAttempt::OUTCOME_API_ERROR,
            ])
            ->count();
    }

    public function dueForRetry(int $itemId): bool
    {
        $last = $this->lastMeaningfulAttempt($itemId);
        if ($last === null) {
            return true;
        }

        return $last->created_at->lte(now()->subHours(self::RETRY_SPACING_HOURS));
    }

    public function itemIdInAutoLinkScope(int $itemId, mixed $createdAt): bool
    {
        $minId = $this->rollingWindowMinItemId();
        if ($minId > 0 && $itemId >= $minId) {
            return true;
        }

        if ($createdAt === null) {
            return false;
        }

        return \Illuminate\Support\Carbon::parse($createdAt)->gte(now()->subDays(self::RETRY_CAMPAIGN_DAYS));
    }

    public function lastAttempt(int $itemId): ?TikTokShopItemLinkAttempt
    {
        return TikTokShopItemLinkAttempt::query()
            ->where('item_id', $itemId)
            ->latest('id')
            ->first();
    }

    public function lastMeaningfulAttempt(int $itemId): ?TikTokShopItemLinkAttempt
    {
        return TikTokShopItemLinkAttempt::query()
            ->where('item_id', $itemId)
            ->where('outcome', '!=', TikTokShopItemLinkAttempt::OUTCOME_SKIPPED)
            ->latest('id')
            ->first();
    }

    public function pickNextItem(): ?Item
    {
        return $this->eligibleUnlinkedQuery()
            ->orderByDesc('id')
            ->first();
    }

    public function rollingWindowMinItemId(): int
    {
        if ($this->cachedRollingMinId !== null) {
            return $this->cachedRollingMinId;
        }

        $maxId = (int) Item::query()
            ->whereNull('deleted_at')
            ->whereIn('type', [ItemType::ITEM->value, ItemType::ASSET_LANCAR->value])
            ->max('id');

        if ($maxId <= 0) {
            $this->cachedRollingMinId = 0;

            return 0;
        }

        $this->cachedRollingMinId = max(1, $maxId - self::ROLLING_WINDOW_SIZE + 1);

        return $this->cachedRollingMinId;
    }

    protected function eligibleBaseQuery(): Builder
    {
        $warehouseIds = $this->mappedWarehouseIds();
        $minId = $this->rollingWindowMinItemId();
        $campaignStart = now()->subDays(self::RETRY_CAMPAIGN_DAYS);

        return Item::query()
            ->whereNull('deleted_at')
            ->whereIn('type', [ItemType::ITEM->value, ItemType::ASSET_LANCAR->value])
            ->where(function (Builder $query) use ($minId, $campaignStart) {
                if ($minId > 0) {
                    $query->where('items.id', '>=', $minId);
                }
                $query->orWhere('items.created_at', '>=', $campaignStart);
            })
            ->when($warehouseIds !== [], function (Builder $query) use ($warehouseIds) {
                $query->whereExists(function ($sub) use ($warehouseIds) {
                    $sub->select(DB::raw(1))
                        ->from('warehouse_item')
                        ->join('customers', 'customers.id', '=', 'warehouse_item.warehouse_id')
                        ->whereColumn('warehouse_item.item_id', 'items.id')
                        ->whereIn('warehouse_item.warehouse_id', $warehouseIds)
                        ->where('warehouse_item.quantity', '>', 0)
                        ->where('customers.type', 2)
                        ->whereNull('customers.deleted_at');
                });
            }, fn (Builder $query) => $query->whereRaw('0 = 1'));
    }

    protected function eligibleUnlinkedQuery(): Builder
    {
        return $this->eligibleBaseQuery()
            ->where(function (Builder $query) {
                $query->whereNull('tiktok_shop_product_id')
                    ->orWhere('tiktok_shop_product_id', '=', '')
                    ->orWhereNull('tiktok_shop_sku_id')
                    ->orWhere('tiktok_shop_sku_id', '=', '');
            })
            ->where(function (Builder $query) {
                $query->whereRaw(
                    '(select count(*) from tiktok_shop_item_link_attempts where tiktok_shop_item_link_attempts.item_id = items.id and outcome in (?, ?, ?)) < ?',
                    [
                        TikTokShopItemLinkAttempt::OUTCOME_NO_MATCH,
                        TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS,
                        TikTokShopItemLinkAttempt::OUTCOME_API_ERROR,
                        self::MAX_ATTEMPTS,
                    ],
                );
            })
            ->where(function (Builder $query) {
                $query->whereDoesntHave('tiktokShopLinkAttempts', function (Builder $inner) {
                    $inner->where('outcome', '!=', TikTokShopItemLinkAttempt::OUTCOME_SKIPPED)
                        ->where('created_at', '>', now()->subHours(self::RETRY_SPACING_HOURS));
                });
            });
    }

    public function remainingHourlyBudget(): int
    {
        return max(0, self::HOURLY_CALL_CAP - $this->hourlyCallsUsed());
    }

    public function hourlyCallsUsed(): int
    {
        $runner = $this->runner();
        $bucket = $this->hourlyBucket();

        if ($runner->calls_hour_bucket !== $bucket) {
            return 0;
        }

        return (int) $runner->calls_hour_count;
    }

    protected function incrementHourlyCalls(int $count = 1): void
    {
        if ($count <= 0) {
            return;
        }

        $runner = $this->runner();
        $bucket = $this->hourlyBucket();

        if ($runner->calls_hour_bucket !== $bucket) {
            $runner->update([
                'calls_hour_bucket' => $bucket,
                'calls_hour_count' => $count,
            ]);

            return;
        }

        $runner->increment('calls_hour_count', $count);
    }

    protected function hourlyBucket(): string
    {
        return now()->format('Y-m-d-H');
    }

    /**
     * @return array{outcome: string, counted_api_call: int, message: string}
     */
    protected function skipped(string $message): array
    {
        return [
            'outcome' => TikTokShopItemLinkAttempt::OUTCOME_SKIPPED,
            'counted_api_call' => 0,
            'message' => $message,
        ];
    }

    protected function recordAttempt(
        Item $item,
        string $outcome,
        string $searchQ,
        ?string $matchedProductId,
        ?string $matchedSkuId,
        int $candidates,
        ?int $httpStatus,
        ?string $error,
        int $apiCalls,
    ): array {
        TikTokShopItemLinkAttempt::query()->create([
            'item_id' => $item->id,
            'outcome' => $outcome,
            'search_q' => $searchQ,
            'matched_tiktok_product_id' => $matchedProductId,
            'matched_tiktok_sku_id' => $matchedSkuId,
            'candidates_count' => $candidates,
            'http_status' => $httpStatus,
            'error_message' => $error,
        ]);

        return [
            'outcome' => $outcome,
            'counted_api_call' => $apiCalls,
            'message' => $error ?? $outcome,
        ];
    }

    /**
     * @return array<string, int|string>
     */
    public function dashboardStats(): array
    {
        $today = now()->startOfDay();

        return [
            'calls_this_hour' => $this->hourlyCallsUsed(),
            'calls_cap' => self::HOURLY_CALL_CAP,
            'linked_today' => TikTokShopItemLinkAttempt::query()->where('outcome', TikTokShopItemLinkAttempt::OUTCOME_LINKED)->where('created_at', '>=', $today)->count(),
            'no_match_today' => TikTokShopItemLinkAttempt::query()->where('outcome', TikTokShopItemLinkAttempt::OUTCOME_NO_MATCH)->where('created_at', '>=', $today)->count(),
            'ambiguous_today' => TikTokShopItemLinkAttempt::query()->where('outcome', TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS)->where('created_at', '>=', $today)->count(),
            'api_error_today' => TikTokShopItemLinkAttempt::query()->where('outcome', TikTokShopItemLinkAttempt::OUTCOME_API_ERROR)->where('created_at', '>=', $today)->count(),
            'rolling_window_size' => self::ROLLING_WINDOW_SIZE,
            'rolling_window_min_id' => $this->rollingWindowMinItemId(),
            'max_attempts' => self::MAX_ATTEMPTS,
            'retry_spacing_hours' => self::RETRY_SPACING_HOURS,
            'retry_campaign_days' => self::RETRY_CAMPAIGN_DAYS,
            'eligible_in_window' => $this->eligibleUnlinkedQuery()->count(),
        ];
    }

    /**
     * Recent non-linked attempts for failures / debug.
     *
     * @return Collection<int, TikTokShopItemLinkAttempt>
     */
    public function recentDebugAttempts(int $limit = 30): Collection
    {
        return TikTokShopItemLinkAttempt::query()
            ->with(['item:id,code,name'])
            ->where('outcome', '!=', TikTokShopItemLinkAttempt::OUTCOME_LINKED)
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @return Collection<int, TikTokShopItemLinkAttempt>
     */
    public function recentAttempts(int $limit = 50): Collection
    {
        return TikTokShopItemLinkAttempt::query()
            ->with(['item:id,code,name'])
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    public function resetAttemptsForItem(int $itemId): void
    {
        TikTokShopItemLinkAttempt::query()->where('item_id', $itemId)->delete();
    }
}