<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

/**
 * Extract SKU + qty lines from TikTok Shop webhook payloads and Get Order Detail JSON.
 */
class TikTokOrderLineSummary
{
    /** @var array<string, string|null> */
    private array $ariaSkuByTikTokLink = [];

    public function __construct(
        private TikTokShopOpenApiService $openApi,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Full webhook or API response
     * @return list<array{sku: string, qty: float, amount?: float|null, ...}>
     */
    public function fromWebhookPayload(array $payload): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $candidates = [];
        foreach (['return_line_items', 'line_items', 'sku_list', 'order_line_list', 'item_list'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $candidates = $data[$key];
                break;
            }
        }

        if ($candidates === []) {
            $order = $this->openApi->extractFirstOrder($payload);
            if (is_array($order)) {
                $candidates = $this->collectRawLineRowsFromOrder($order);
            }
        }

        if ($candidates === []) {
            return [];
        }

        return $this->aggregateOrderDetailLines(
            $this->normalizeRows($candidates, applyUnitLineQtyDefault: false),
        );
    }

    /**
     * TikTok Get Order Detail only: default qty 1 when line row has no quantity (202507 unit rows).
     * Set OMNICHANNEL_POST_SELL_TIKTOK_UNIT_LINE_QTY=false for strict debug / validate CLI comparison only.
     */
    public function tiktokUnitLineQtyDefaultEnabled(): bool
    {
        return (bool) config('marketplace.post_sell.tiktok_unit_line_qty_default', true);
    }

    /**
     * @param  array<string, mixed>|null  $apiResponse  TikTok getOrderDetail body
     * @return list<array{sku: string, qty: float, amount?: float|null, ...}>
     */
    public function fromOrderDetailResponse(?array $apiResponse, ?bool $applyUnitLineQtyDefault = null): array
    {
        $rawRows = $this->collectRawLineRowsFromDetailResponse($apiResponse);
        if ($rawRows === []) {
            return [];
        }

        $applyUnit = $applyUnitLineQtyDefault ?? $this->tiktokUnitLineQtyDefaultEnabled();

        return $this->aggregateOrderDetailLines($this->normalizeRows($rawRows, $applyUnit));
    }

    /**
     * Bucket persisted or shadow rows by TikTok catalog id + seller SKU (sums qty like getOrderDetail).
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public function aggregateNormalizedLines(array $lines): array
    {
        return $this->aggregateOrderDetailLines($lines);
    }

    /**
     * @param  list<array<string, mixed>>  $rawRows
     */
    public function countRawRowsWithExplicitPositiveQty(array $rawRows): int
    {
        $count = 0;
        foreach ($rawRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            if ($this->readQuantityFromLineRow($row) > 0) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Qty shown in diagnose preview — mirrors {@see normalizeRows()} per raw API row (pre-aggregation).
     */
    public function previewResolvedQtyForRawRow(array $row, ?bool $applyUnitLineQtyDefault = null): string
    {
        if (! is_array($row)) {
            return '—';
        }

        $applyUnit = $applyUnitLineQtyDefault ?? $this->tiktokUnitLineQtyDefaultEnabled();

        $rawQty = $this->readQuantityFromLineRow($row);
        $normalized = $this->normalizeRows([$row], $applyUnit);
        if ($normalized === []) {
            return $rawQty > 0 ? (string) $rawQty : '—';
        }

        $qty = (float) ($normalized[0]['qty'] ?? 0);
        if ($qty <= 0) {
            return '—';
        }

        if ($rawQty <= 0 && $applyUnit) {
            return (string) ((int) $qty === $qty ? (int) $qty : $qty).' (default/unit)';
        }

        return (string) ((int) $qty === $qty ? (int) $qty : $qty);
    }

    /**
     * Raw line rows before SKU/qty normalization (for prefetch diagnostics).
     *
     * @param  array<string, mixed>|null  $apiResponse
     * @return list<array<string, mixed>>
     */
    public function collectRawLineRowsFromDetailResponse(?array $apiResponse): array
    {
        if ($apiResponse === null) {
            return [];
        }

        $first = $this->openApi->extractFirstOrder($apiResponse);
        if (is_array($first)) {
            $fromOrder = $this->collectRawLineRowsFromOrder($first);
            if ($fromOrder !== []) {
                return $fromOrder;
            }
        }

        $data = $apiResponse['data'] ?? null;

        return is_array($data) ? $this->collectRawLineRowsFromDetailData($data) : [];
    }

    /**
     * Some Tokopedia / cross-platform responses put SKU rows on data.line_items while orders[] omits them.
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    protected function collectRawLineRowsFromDetailData(array $data): array
    {
        foreach (['line_items', 'sku_list', 'order_line_list', 'item_list'] as $key) {
            $items = $data[$key] ?? null;
            if (is_array($items) && $items !== []) {
                return $this->flattenLineRowList($items);
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $order
     * @return list<array<string, mixed>>
     */
    public function collectRawLineRowsFromOrder(array $order): array
    {
        foreach (['line_items', 'sku_list', 'order_line_list', 'item_list'] as $key) {
            $items = $order[$key] ?? null;
            if (is_array($items) && $items !== []) {
                return $this->flattenLineRowList($items);
            }
        }

        $packages = $order['packages'] ?? $order['package_list'] ?? [];
        if (is_array($packages)) {
            $merged = [];
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                foreach (['line_items', 'sku_list', 'item_list'] as $key) {
                    $items = $package[$key] ?? null;
                    if (is_array($items) && $items !== []) {
                        $merged = array_merge($merged, $this->flattenLineRowList($items));
                    }
                }
            }
            if ($merged !== []) {
                return $merged;
            }
        }

        return [];
    }

    /**
     * @param  list<mixed>  $items
     * @return list<array<string, mixed>>
     */
    protected function flattenLineRowList(array $items): array
    {
        $out = [];
        foreach ($items as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{sku: string, qty: float, amount?: float|null, product_name?: ?string, variant_sku?: ?string, tiktok_shop_product_id?: ?string, tiktok_shop_sku_id?: ?string}>
     */
    protected function normalizeRows(array $rows, bool $applyUnitLineQtyDefault = false): array
    {
        $lines = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $qty = $this->readQuantityFromLineRow($row);

            $productId = trim((string) ($row['product_id'] ?? $row['tiktok_product_id'] ?? ''));
            $skuId = trim((string) ($row['sku_id'] ?? $row['tiktok_sku_id'] ?? ''));

            $sku = $row['seller_sku']
                ?? $row['sku']
                ?? $row['sku_code']
                ?? $row['product_sku']
                ?? $row['seller_sku_code']
                ?? '';

            $sku = strtoupper(trim((string) $sku));

            if ($sku === '' && $productId !== '' && $skuId !== '') {
                $resolved = $this->resolveAriaSkuFromTikTokLink($productId, $skuId);
                if ($resolved !== null && $resolved !== '') {
                    $sku = strtoupper($resolved);
                }
            }

            if ($qty <= 0) {
                if (! $applyUnitLineQtyDefault) {
                    continue;
                }

                $hasSellerSku = trim((string) ($row['seller_sku'] ?? $row['sku'] ?? $row['sku_code'] ?? $row['product_sku'] ?? $row['seller_sku_code'] ?? '')) !== '';
                $hasProductSkuIds = $productId !== '' && $skuId !== '';
                if ($hasSellerSku || $hasProductSkuIds || $sku !== '') {
                    // TikTok 202507 Get Order Detail: each line_items[] row = one purchased unit when quantity is absent.
                    $qty = 1.0;
                } else {
                    continue;
                }
            }

            if ($sku === '' && ($productId === '' || $skuId === '')) {
                continue;
            }

            $productName = trim((string) ($row['product_name'] ?? $row['product_name_local'] ?? $row['product_name_en'] ?? ''));
            $variantSku = trim((string) ($row['sku_name'] ?? $row['sale_attr'] ?? $row['sku_sale_attr'] ?? ''));

            $line = [
                'sku' => $sku,
                'qty' => $qty,
                'product_name' => $productName !== '' ? $productName : null,
                'variant_sku' => $variantSku !== '' ? $variantSku : null,
                'tiktok_shop_product_id' => $productId !== '' ? $productId : null,
                'tiktok_shop_sku_id' => $skuId !== '' ? $skuId : null,
            ];

            $amount = $this->readLineAmountFromRow($row, $qty);
            if ($amount !== null) {
                $line['amount'] = $amount;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param  list<array{sku: string, qty: float, amount?: float|null, product_name?: ?string, variant_sku?: ?string, tiktok_shop_product_id?: ?string, tiktok_shop_sku_id?: ?string}>  $lines
     * @return list<array{sku: string, qty: float, amount?: float|null, product_name?: ?string, variant_sku?: ?string, tiktok_shop_product_id?: ?string, tiktok_shop_sku_id?: ?string}>
     */
    private function aggregateOrderDetailLines(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $buckets = [];
        foreach ($lines as $line) {
            $productId = (string) ($line['tiktok_shop_product_id'] ?? '');
            $skuId = (string) ($line['tiktok_shop_sku_id'] ?? '');
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            $key = $productId.'|'.$skuId.'|'.$sku;

            if (! isset($buckets[$key])) {
                $buckets[$key] = $line;

                continue;
            }

            $buckets[$key]['qty'] = (float) $buckets[$key]['qty'] + (float) $line['qty'];

            if (array_key_exists('amount', $line) && $line['amount'] !== null) {
                $buckets[$key]['amount'] = (float) ($buckets[$key]['amount'] ?? 0) + (float) $line['amount'];
            }

            foreach (['product_name', 'variant_sku', 'tiktok_shop_product_id', 'tiktok_shop_sku_id'] as $field) {
                if (($buckets[$key][$field] ?? null) === null && ($line[$field] ?? null) !== null) {
                    $buckets[$key][$field] = $line[$field];
                }
            }
        }

        return array_values($buckets);
    }

    private function readQuantityFromLineRow(array $row): float
    {
        $qty = $row['return_quantity']
            ?? $row['quantity']
            ?? $row['sku_quantity']
            ?? $row['product_quantity']
            ?? $row['qty']
            ?? $row['sku_count']
            ?? $row['item_count']
            ?? 0;

        return (float) $qty;
    }

    /**
     * Buyer-facing line subtotal from TikTok line row (sale_price unit × qty).
     * Does not fall back to original_price — use marketplace sale_price, not list price.
     */
    private function readLineAmountFromRow(array $row, float $qty): ?float
    {
        if ($qty <= 0) {
            return null;
        }

        foreach (['sale_price', 'sku_sale_price', 'actual_sale_price'] as $key) {
            if (! isset($row[$key]) || ! is_numeric($row[$key])) {
                continue;
            }
            $unit = (float) $row[$key];
            if ($unit > 0) {
                return round($unit * $qty, 2);
            }
        }

        foreach (['sub_total', 'subtotal', 'item_total', 'line_total'] as $key) {
            if (! isset($row[$key]) || ! is_numeric($row[$key])) {
                continue;
            }
            $total = (float) $row[$key];
            if ($total > 0) {
                return round($total, 2);
            }
        }

        return null;
    }

    private function resolveAriaSkuFromTikTokLink(string $productId, string $skuId): ?string
    {
        $cacheKey = $productId.'|'.$skuId;
        if (array_key_exists($cacheKey, $this->ariaSkuByTikTokLink)) {
            return $this->ariaSkuByTikTokLink[$cacheKey];
        }

        if (! Schema::hasTable('items')
            || ! Schema::hasColumn('items', 'tiktok_shop_product_id')
            || ! Schema::hasColumn('items', 'tiktok_shop_sku_id')) {
            $this->ariaSkuByTikTokLink[$cacheKey] = null;

            return null;
        }

        $code = Item::query()
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->orderBy('id')
            ->value('code');

        $resolved = filled($code) ? trim((string) $code) : null;
        $this->ariaSkuByTikTokLink[$cacheKey] = $resolved;

        return $resolved;
    }
}
