<?php

namespace App\Services\Shopee;

use App\Models\Item;

class ShopeeItemSearchService
{
    public function __construct(
        private ShopeeStockApiService $stockApi,
    ) {}

    public function isReady(): bool
    {
        return $this->stockApi->isReady();
    }

    public function openApiClient(): ShopeeStockOpenApiService
    {
        return $this->stockApi->openApiClient();
    }

    /**
     * Item-tab manual link search — same shape as TikTok {@see TikTokShopItemSearchService::searchForItem()}.
     *
     * @return list<array<string, mixed>>
     */
    public function searchForItem(Item $item, string $query): array
    {
        $ariaSku = (string) $item->code;
        $query = trim($query);
        if ($query === '') {
            $query = $ariaSku;
        }

        $summaries = $this->stockApi->discoverCandidatesForSku($query);
        if ($summaries === [] && strcasecmp($query, $ariaSku) !== 0) {
            $summaries = $this->stockApi->discoverCandidatesForSku($ariaSku);
        }

        $summariesForExpand = $this->summariesAreExpandedRows($summaries)
            ? $this->itemSummariesFromExpandedRows($summaries)
            : $summaries;

        $exactSkuRows = [];
        if ($this->stockApi->looksLikeVariationCode($ariaSku)) {
            $exactSkuRows = $this->stockApi->searchRowsForExactModelSku($ariaSku);
        }
        if (strcasecmp($query, $ariaSku) !== 0 && $this->stockApi->looksLikeVariationCode($query)) {
            $exactSkuRows = array_merge($exactSkuRows, $this->stockApi->searchRowsForExactModelSku($query));
        }

        $expandMax = ($this->stockApi->looksLikeVariationCode($query) || $this->stockApi->looksLikeVariationCode($ariaSku)) ? 50 : 12;

        return $this->stockApi->mergeSearchResultRows(array_merge(
            $exactSkuRows,
            $this->stockApi->expandSearchResultsWithModels($summariesForExpand, $ariaSku, $expandMax, $query),
        ));
    }

    public function formatLastErrorForUser(): ?string
    {
        $openApi = $this->stockApi->openApiClient();

        return $openApi->formatOAuthErrorForUser($openApi->getLastOAuthError());
    }

    /**
     * @param  list<array<string, mixed>>  $summaries
     */
    private function summariesAreExpandedRows(array $summaries): bool
    {
        if ($summaries === []) {
            return false;
        }

        $first = $summaries[0] ?? null;

        return is_array($first) && array_key_exists('model_sku', $first);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function itemSummariesFromExpandedRows(array $rows): array
    {
        $byItem = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $itemId = (int) ($row['item_id'] ?? 0);
            if ($itemId <= 0 || isset($byItem[$itemId])) {
                continue;
            }

            $parentSku = (string) ($row['parent_item_sku'] ?? $row['item_sku'] ?? '');

            $byItem[$itemId] = [
                'item_id' => $itemId,
                'item_name' => (string) ($row['item_name'] ?? ''),
                'item_sku' => $parentSku,
            ];
        }

        return array_values($byItem);
    }
}