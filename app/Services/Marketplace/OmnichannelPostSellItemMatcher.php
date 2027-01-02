<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Support\PageLookupMemo;

/**
 * Fail-closed SKU resolution for native marketplace SELL/RETURN posting.
 * Items must be linked on the channel (Shopee item/model or TikTok product/sku ids).
 */
class OmnichannelPostSellItemMatcher
{
    public function __construct(
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rawLines
     * @return array{error: ?string, items: list<array<string, mixed>>, adjustment: float}
     */
    public function match(string $channel, array $rawLines, ?string $shopRef = null): array
    {
        $channel = strtolower(trim($channel));
        $shopRef = trim((string) ($shopRef ?? ''));
        $items = [];

        foreach ($rawLines as $line) {
            // The same line is matched again for each button of a list row: look it up once per page.
            $resolved = PageLookupMemo::remember(
                'sell_line_item:'.$channel.':'.$shopRef.':'.md5(serialize($line)),
                fn (): array => $this->resolveOne($channel, $line, $shopRef),
            );
            if ($resolved['error'] !== null) {
                return ['error' => $resolved['error'], 'items' => [], 'adjustment' => 0.0];
            }

            $item = $resolved['item'];
            $qty = (float) ($line['qty'] ?? 0);
            $amount = array_key_exists('amount', $line) ? $line['amount'] : null;

            if ($amount !== null) {
                $lineSubtotal = (float) $amount;
                $unit = $qty > 0 ? $lineSubtotal / $qty : $lineSubtotal;
            } else {
                $unit = (float) ($item->price ?? 0);
                $lineSubtotal = $unit * $qty;
            }

            $items[] = [
                'itemId' => (int) $item->id,
                'code' => (string) $item->code,
                'quantity' => $qty,
                'price' => $unit,
                'subtotal' => $lineSubtotal,
            ];
        }

        return ['error' => null, 'items' => $items, 'adjustment' => 0.0];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{error: ?string, item: ?Item}
     */
    private function resolveOne(string $channel, array $line, string $shopRef): array
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return $this->resolveShopee($line, $shopRef);
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return $this->resolveTikTok($line, $shopRef);
        }

        $sku = strtoupper(trim((string) ($line['sku'] ?? '')));

        return ['error' => 'Channel tidak didukung untuk resolusi item: '.$channel, 'item' => null];
    }

    /**
     * Match for on_order reservation — marketplace IDs only (same fail-closed shape as native post).
     * Unlinked lines with IDs queue pending; SKU-only lines are skipped.
     *
     * @param  array<string, mixed>  $line
     */
    public function resolveItemForOnOrderReservation(string $channel, array $line): ?Item
    {
        $channel = strtolower(trim($channel));

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return $this->resolveItemForOnOrderReservationShopee($line);
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return $this->resolveItemForOnOrderReservationTikTok($line);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolveItemForOnOrderReservationShopee(array $line): ?Item
    {
        $itemId = isset($line['item_id']) ? (int) $line['item_id'] : 0;
        if ($itemId > 0) {
            return Item::query()->find($itemId);
        }

        $shopeeItemId = isset($line['shopee_item_id']) ? (int) $line['shopee_item_id'] : 0;
        $shopeeModelId = isset($line['shopee_model_id']) ? (int) $line['shopee_model_id'] : 0;
        if ($shopeeItemId > 0) {
            return $this->marketplaceLinkResolver->resolveItemForLine(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                [
                    'shopee_item_id' => $shopeeItemId,
                    'shopee_model_id' => $shopeeModelId,
                ],
            );
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolveItemForOnOrderReservationTikTok(array $line): ?Item
    {
        $itemId = isset($line['item_id']) ? (int) $line['item_id'] : 0;
        if ($itemId > 0) {
            return Item::query()->find($itemId);
        }

        $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
        $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));
        if ($productId !== '' && $skuId !== '') {
            return $this->marketplaceLinkResolver->resolveItemForLine(
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                [
                    'tiktok_shop_product_id' => $productId,
                    'tiktok_shop_sku_id' => $skuId,
                ],
            );
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{error: ?string, item: ?Item}
     */
    private function resolveShopee(array $line, string $shopRef): array
    {
        $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
        $itemId = isset($line['item_id']) ? (int) $line['item_id'] : 0;
        $shopeeItemId = isset($line['shopee_item_id']) ? (int) $line['shopee_item_id'] : 0;
        $shopeeModelId = isset($line['shopee_model_id']) ? (int) $line['shopee_model_id'] : 0;

        if ($this->flexiSellWarehouseResolver->isFlexiExportShopRef($shopRef)) {
            return $this->resolveShopeeFlexiBySku($line, $itemId);
        }

        if ($shopeeItemId > 0) {
            $item = $this->marketplaceLinkResolver->resolveItemForLine(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                [
                    'shopee_item_id' => $shopeeItemId,
                    'shopee_model_id' => $shopeeModelId,
                ],
                $shopRef !== '' ? $shopRef : null,
            );
            if ($item === null && $sku !== '') {
                $item = $this->marketplaceLinkResolver->resolveShopeeItemForSellerSku(
                    $shopeeItemId,
                    $shopeeModelId,
                    $sku,
                    $shopRef !== '' ? $shopRef : null,
                );
            }

            if ($item === null) {
                if ($shopeeModelId > 0) {
                    return ['error' => 'SKU belum terhubung Shopee: model_id '.$shopeeModelId.' (item_id '.$shopeeItemId.').', 'item' => null];
                }

                return ['error' => 'SKU belum terhubung Shopee: item_id '.$shopeeItemId.'.', 'item' => null];
            }

            if ($itemId > 0 && (int) $item->id !== $itemId) {
                return ['error' => 'Shopee item/model tidak cocok dengan reservasi item_id '.$itemId.'.', 'item' => null];
            }

            if ($sku !== '' && ! $this->sellerSkuMatchesItem($sku, $item)) {
                $disambiguated = $this->marketplaceLinkResolver->resolveShopeeItemForSellerSku(
                    $shopeeItemId,
                    $shopeeModelId,
                    $sku,
                    $shopRef !== '' ? $shopRef : null,
                );
                if ($disambiguated === null) {
                    return ['error' => 'SKU Shopee tidak cocok dengan item terhubung: '.$sku.' vs '.$item->code.'.', 'item' => null];
                }
                if ($itemId > 0 && (int) $disambiguated->id !== $itemId) {
                    return ['error' => 'Shopee item/model tidak cocok dengan reservasi item_id '.$itemId.'.', 'item' => null];
                }
                $item = $disambiguated;
            }

            return ['error' => null, 'item' => $item];
        }

        if ($itemId > 0) {
            $item = Item::query()->find($itemId);
            if ($item === null) {
                return ['error' => 'Item tidak ditemukan (reservasi item_id '.$itemId.').', 'item' => null];
            }
            if (! $this->marketplaceLinkResolver->itemHasShopeeCatalogLink($item)) {
                return ['error' => $this->shopeeUnlinkedMessage($sku, $shopeeModelId > 0 ? $shopeeModelId : (int) ($item->shopee_model_id ?? 0)), 'item' => null];
            }

            return ['error' => null, 'item' => $item];
        }

        if ($sku !== '') {
            $byCode = Item::query()
                ->where(function ($q) use ($sku) {
                    $q->where('code', $sku)->orWhere('legacy_code', $sku);
                })
                ->orderBy('id')
                ->first();

            if ($byCode !== null && MarketplaceUnlinkedItemsService::isShopeeUnlinked($byCode)) {
                return ['error' => $this->shopeeUnlinkedMessage($sku, (int) ($byCode->shopee_model_id ?? 0)), 'item' => null];
            }
        }

        if ($shopeeModelId > 0) {
            return ['error' => 'SKU belum terhubung Shopee: model_id '.$shopeeModelId.'.', 'item' => null];
        }

        return ['error' => 'Baris order Shopee tanpa item_id/model_id — tidak bisa diposting.', 'item' => null];
    }

    /**
     * FLEXI export shops: match seller SKU to Aria code/legacy_code (no Shopee catalog link required).
     *
     * @param  array<string, mixed>  $line
     * @return array{error: ?string, item: ?Item}
     */
    private function resolveShopeeFlexiBySku(array $line, int $reservationItemId): array
    {
        $sku = strtoupper(trim((string) ($line['sku'] ?? '')));

        if ($sku === '' && $reservationItemId > 0) {
            $item = Item::query()->find($reservationItemId);
            if ($item === null) {
                return ['error' => 'Item tidak ditemukan (reservasi item_id '.$reservationItemId.').', 'item' => null];
            }

            return ['error' => null, 'item' => $item];
        }

        if ($sku === '') {
            return ['error' => 'Baris order Shopee FLEXI tanpa seller SKU — tidak bisa diposting.', 'item' => null];
        }

        $item = Item::query()
            ->where(function ($q) use ($sku) {
                $q->whereRaw('UPPER(code) = ?', [$sku])
                    ->orWhereRaw('UPPER(legacy_code) = ?', [$sku]);
            })
            ->orderBy('id')
            ->first();

        if ($item === null) {
            return ['error' => 'SKU Shopee tidak ditemukan di Aria: '.$sku.' (belum ada di code/legacy_code).', 'item' => null];
        }

        if ($reservationItemId > 0 && (int) $item->id !== $reservationItemId) {
            return ['error' => 'SKU FLEXI '.$sku.' tidak cocok dengan reservasi item_id '.$reservationItemId.'.', 'item' => null];
        }

        return ['error' => null, 'item' => $item];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{error: ?string, item: ?Item}
     */
    private function resolveTikTok(array $line, string $shopRef): array
    {
        $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
        $itemId = isset($line['item_id']) ? (int) $line['item_id'] : 0;
        $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
        $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));

        if ($productId !== '' && $skuId !== '') {
            $item = $this->marketplaceLinkResolver->resolveItemForLine(
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                [
                    'tiktok_shop_product_id' => $productId,
                    'tiktok_shop_sku_id' => $skuId,
                ],
                $shopRef !== '' ? $shopRef : null,
            );
            if ($item === null) {
                return ['error' => 'Item tidak ditemukan untuk tiktok_shop_sku_id '.$skuId.' (product_id '.$productId.').', 'item' => null];
            }

            if ($itemId > 0 && (int) $item->id !== $itemId) {
                return ['error' => 'TikTok product/sku tidak cocok dengan reservasi item_id '.$itemId.'.', 'item' => null];
            }

            if ($sku !== '' && ! $this->sellerSkuMatchesItem($sku, $item)) {
                $disambiguated = $this->marketplaceLinkResolver->resolveTikTokItemForSellerSku(
                    $productId,
                    $skuId,
                    $sku,
                    $shopRef !== '' ? $shopRef : null,
                );
                if ($disambiguated === null) {
                    return ['error' => 'Seller SKU TikTok tidak cocok dengan item terhubung: '.$sku.' vs '.$item->code.'.', 'item' => null];
                }
                if ($itemId > 0 && (int) $disambiguated->id !== $itemId) {
                    return ['error' => 'TikTok product/sku tidak cocok dengan reservasi item_id '.$itemId.'.', 'item' => null];
                }
                $item = $disambiguated;
            }

            return ['error' => null, 'item' => $item];
        }

        if ($itemId > 0) {
            $item = Item::query()->find($itemId);
            if ($item === null) {
                return ['error' => 'Item tidak ditemukan (reservasi item_id '.$itemId.').', 'item' => null];
            }
            if (! $this->marketplaceLinkResolver->itemHasTikTokCatalogLink($item)) {
                return ['error' => $this->tikTokUnlinkedMessage($sku, $skuId !== '' ? $skuId : (string) $item->tiktok_shop_sku_id), 'item' => null];
            }

            return ['error' => null, 'item' => $item];
        }

        if ($sku !== '') {
            $byCode = Item::query()
                ->where(function ($q) use ($sku) {
                    $q->where('code', $sku)->orWhere('legacy_code', $sku);
                })
                ->orderBy('id')
                ->first();

            if ($byCode !== null && MarketplaceUnlinkedItemsService::isTikTokUnlinked($byCode)) {
                return ['error' => $this->tikTokUnlinkedMessage($sku, (string) ($byCode->tiktok_shop_sku_id ?? '')), 'item' => null];
            }
        }

        if ($skuId !== '') {
            return ['error' => 'Item tidak ditemukan untuk tiktok_shop_sku_id '.$skuId.'.', 'item' => null];
        }

        return ['error' => 'Baris order TikTok tanpa product_id/sku_id — tidak bisa diposting.', 'item' => null];
    }

    private function sellerSkuMatchesItem(string $sku, Item $item): bool
    {
        $code = strtoupper(trim((string) $item->code));
        $legacy = strtoupper(trim((string) ($item->legacy_code ?? '')));

        if ($sku === $code || ($legacy !== '' && $sku === $legacy)) {
            return true;
        }

        if ($this->sellerSkuHyphenSegmentsMatch($sku, $code)) {
            return true;
        }

        return $legacy !== '' && $this->sellerSkuHyphenSegmentsMatch($sku, $legacy);
    }

    /**
     * Marketplace seller SKU text sometimes differs only by hyphen-segment order (size/color).
     */
    private function sellerSkuHyphenSegmentsMatch(string $sellerSku, string $itemCode): bool
    {
        if ($sellerSku === '' || $itemCode === '' || ! str_contains($sellerSku, '-') || ! str_contains($itemCode, '-')) {
            return false;
        }

        $sellerSegments = explode('-', $sellerSku);
        $codeSegments = explode('-', $itemCode);
        if (count($sellerSegments) !== count($codeSegments) || count($sellerSegments) < 2) {
            return false;
        }

        sort($sellerSegments);
        sort($codeSegments);

        return $sellerSegments === $codeSegments;
    }

    private function shopeeUnlinkedMessage(string $sku, int $modelId): string
    {
        if ($modelId > 0) {
            return 'SKU belum terhubung Shopee: model_id '.$modelId.'.';
        }
        if ($sku !== '') {
            return 'SKU belum terhubung Shopee: '.$sku.'.';
        }

        return 'SKU belum terhubung Shopee.';
    }

    private function tikTokUnlinkedMessage(string $sku, string $skuId): string
    {
        if ($skuId !== '') {
            return 'Item tidak ditemukan untuk tiktok_shop_sku_id '.$skuId.' (belum terhubung).';
        }
        if ($sku !== '') {
            return 'SKU belum terhubung TikTok Shop: '.$sku.'.';
        }

        return 'SKU belum terhubung TikTok Shop.';
    }
}
