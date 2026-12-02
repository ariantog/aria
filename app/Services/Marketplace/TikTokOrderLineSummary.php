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
     * @return list<array{sku: string, qty: float}>
     */
    public function fromWebhookPayload(array $payload): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];

        $candidates = [];
        foreach (['line_items', 'sku_list', 'order_line_list', 'item_list'] as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                $candidates = $data[$key];
                break;
            }
        }

        if ($candidates === []) {
            return [];
        }

        return $this->normalizeRows($candidates);
    }

    /**
     * @param  array<string, mixed>|null  $apiResponse  TikTok getOrderDetail body
     * @return list<array{sku: string, qty: float}>
     */
    public function fromOrderDetailResponse(?array $apiResponse): array
    {
        $rawRows = $this->collectRawLineRowsFromDetailResponse($apiResponse);
        if ($rawRows === []) {
            return [];
        }

        return $this->normalizeRows($rawRows);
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
        if (! is_array($first)) {
            return [];
        }

        return $this->collectRawLineRowsFromOrder($first);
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
     * @return list<array{sku: string, qty: float}>
     */
    protected function normalizeRows(array $rows): array
    {
        $lines = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $qty = $this->resolveRowQuantity($row);
            if ($qty <= 0) {
                continue;
            }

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

            if ($sku === '' && ($productId === '' || $skuId === '')) {
                continue;
            }

            $productName = trim((string) ($row['product_name'] ?? $row['product_name_local'] ?? $row['product_name_en'] ?? ''));
            $variantSku = trim((string) ($row['sku_name'] ?? $row['sale_attr'] ?? $row['sku_sale_attr'] ?? ''));

            $lines[] = [
                'sku' => $sku,
                'qty' => $qty,
                'product_name' => $productName !== '' ? $productName : null,
                'variant_sku' => $variantSku !== '' ? $variantSku : null,
                'tiktok_shop_product_id' => $productId !== '' ? $productId : null,
                'tiktok_shop_sku_id' => $skuId !== '' ? $skuId : null,
            ];
        }

        return $this->aggregateDuplicateLines($lines);
    }

    /**
     * TikTok Order API 202507 often emits one line_items row per purchased unit with no qty field.
     */
    protected function resolveRowQuantity(array $row): float
    {
        foreach (['quantity', 'sku_quantity', 'product_quantity', 'qty', 'sku_count', 'item_count'] as $key) {
            if (! array_key_exists($key, $row)) {
                continue;
            }
            $val = $row[$key];
            if ($val === null || $val === '') {
                continue;
            }

            return (float) $val;
        }

        return 1.0;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    protected function aggregateDuplicateLines(array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $buckets = [];
        foreach ($lines as $line) {
            $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
            $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));
            $sku = trim((string) ($line['sku'] ?? ''));

            if ($productId !== '' && $skuId !== '') {
                $key = 'pid:'.$productId.'|'.$skuId;
            } elseif ($sku !== '') {
                $key = 'sku:'.$sku;
            } else {
                continue;
            }

            if (! isset($buckets[$key])) {
                $buckets[$key] = $line;

                continue;
            }

            $buckets[$key]['qty'] = (float) $buckets[$key]['qty'] + (float) $line['qty'];
        }

        return array_values($buckets);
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