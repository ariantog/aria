<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Log;

class TikTokListingStockWriter
{
    public function __construct(
        private TikTokShopOpenApiService $openApi,
    ) {}

    /**
     * @return array{ok: bool, skipped: bool, http_status: int, snippet: ?string, error: ?string}
     */
    public function pushSellable(
        Item $item,
        string $shopRef,
        string $shopCipher,
        string $platformWarehouseId,
        int $qty,
        ?string $commercePlatform = null,
    ): array {
        unset($shopRef, $commercePlatform);

        $productId = trim((string) ($item->tiktok_shop_product_id ?? ''));
        $skuId = trim((string) ($item->tiktok_shop_sku_id ?? ''));
        $shopCipher = trim($shopCipher);
        $platformWarehouseId = trim($platformWarehouseId);

        if ($productId === '' || $skuId === '') {
            return [
                'ok' => false,
                'skipped' => false,
                'http_status' => 0,
                'snippet' => null,
                'error' => 'SKU belum link TikTok product/sku.',
            ];
        }

        if ($shopCipher === '') {
            return [
                'ok' => false,
                'skipped' => false,
                'http_status' => 0,
                'snippet' => null,
                'error' => 'shop_cipher kosong pada mapping gudang TikTok.',
            ];
        }

        if ($platformWarehouseId === '') {
            return [
                'ok' => false,
                'skipped' => false,
                'http_status' => 0,
                'snippet' => null,
                'error' => 'platform_warehouse_id kosong pada mapping gudang TikTok.',
            ];
        }

        $result = $this->openApi->updateProductInventory(
            $shopCipher,
            $productId,
            $skuId,
            $platformWarehouseId,
            $qty,
        );

        if (! ($result['ok'] ?? false)) {
            Log::warning('TikTok listing stock update failed', [
                'item_id' => $item->id,
                'product_id' => $productId,
                'sku_id' => $skuId,
                'warehouse_id' => $platformWarehouseId,
                'qty' => $qty,
                'http' => $result['http_status'] ?? 0,
                'error' => $result['error'] ?? null,
            ]);

            return [
                'ok' => false,
                'skipped' => false,
                'http_status' => (int) ($result['http_status'] ?? 0),
                'snippet' => $result['snippet'] ?? null,
                'error' => $result['error'] ?? 'TikTok update inventory rejected.',
            ];
        }

        return [
            'ok' => true,
            'skipped' => false,
            'http_status' => (int) ($result['http_status'] ?? 0),
            'snippet' => $result['snippet'] ?? null,
            'error' => null,
        ];
    }
}