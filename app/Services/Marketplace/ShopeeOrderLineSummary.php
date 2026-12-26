<?php

namespace App\Services\Marketplace;

/**
 * Normalize Shopee get_order_detail item_list rows for shadow storage/compare.
 */
class ShopeeOrderLineSummary
{
    /**
     * @param  array<string, mixed>|null  $orderRow  order_list[0] from Shopee API
     * @return array{lines: list<array{sku: string, qty: float, amount: float|null}>, line_count: int, total_amount: float|null}
     */
    public function fromOrderRow(?array $orderRow): array
    {
        if (! is_array($orderRow)) {
            return [
                'lines' => [],
                'line_count' => 0,
                'total_amount' => null,
            ];
        }

        $itemList = $orderRow['item_list'] ?? [];
        if (! is_array($itemList)) {
            $itemList = [];
        }

        $lines = [];
        foreach ($itemList as $row) {
            if (! is_array($row)) {
                continue;
            }

            $sku = $this->resolveSkuFromItemListRow($row);
            if ($sku === '') {
                continue;
            }

            $qty = (float) ($row['model_quantity_purchased'] ?? $row['quantity'] ?? 0);
            if ($qty <= 0) {
                $qty = 1.0;
            }

            $lineAmount = null;
            if (isset($row['model_discounted_price']) && is_numeric($row['model_discounted_price'])) {
                $lineAmount = round((float) $row['model_discounted_price'] * $qty, 2);
            } elseif (isset($row['model_original_price']) && is_numeric($row['model_original_price'])) {
                $lineAmount = round((float) $row['model_original_price'] * $qty, 2);
            } elseif (isset($row['item_price']) && is_numeric($row['item_price'])) {
                // Legacy item_list rows without model_discounted_price (pre-discount field snapshots).
                $lineAmount = (float) $row['item_price'];
            }

            $shopeeItemId = (int) ($row['item_id'] ?? 0);
            $shopeeModelId = (int) ($row['model_id'] ?? 0);

            $lines[] = [
                'sku' => $sku,
                'qty' => $qty,
                'amount' => $lineAmount,
                'shopee_item_id' => $shopeeItemId > 0 ? $shopeeItemId : null,
                'shopee_model_id' => $shopeeModelId > 0 ? $shopeeModelId : null,
            ];
        }

        $headerTotal = isset($orderRow['total_amount']) ? (float) $orderRow['total_amount'] : null;

        return [
            'lines' => $lines,
            'line_count' => count($lines),
            'total_amount' => $headerTotal,
        ];
    }

    /**
     * Shopee often sends {@code model_sku} as an empty string while {@code item_sku} holds the seller SKU.
     *
     * @param  array<string, mixed>  $row
     */
    private function resolveSkuFromItemListRow(array $row): string
    {
        foreach (['model_sku', 'item_sku'] as $key) {
            $candidate = strtoupper(trim((string) ($row[$key] ?? '')));
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return strtoupper(trim((string) ($row['model_id'] ?? '')));
    }
}