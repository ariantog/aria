<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use Illuminate\Support\Facades\Schema;

/**
 * SKU + qty rows for warehouse pick list pages appended to TikTok AWB PDFs.
 */
class MarketplaceAwbPickListLineResolver
{
    public function __construct(
        private OmnichannelPostSellLineResolver $lineResolver,
        private TikTokOrderLineSummary $tikTokLineSummary,
    ) {}

    public function displayInvoiceRef(string $orderId): string
    {
        $orderId = trim($orderId);
        $prefix = $this->invoicePrefixForOrder($orderId);

        return $prefix.'-'.$orderId;
    }

    /**
     * @param  array<string, mixed>|null  $orderDetailApi  TikTok getOrderDetail response body
     * @return list<array{sku: string, name: string, qty: float, product_name?: string, variant_sku?: string, seller_sku?: string}>
     */
    public function pickLinesForTikTokOrder(string $orderId, ?array $orderDetailApi = null): array
    {
        $orderId = trim($orderId);
        if ($orderId === '') {
            return [];
        }

        $raw = [];
        if ($orderDetailApi !== null) {
            $raw = array_map(static fn (array $row) => [
                'sku' => $row['sku'],
                'qty' => $row['qty'],
                'amount' => $row['amount'] ?? null,
                'product_name' => $row['product_name'] ?? null,
                'variant_sku' => $row['variant_sku'] ?? null,
                'tiktok_shop_product_id' => $row['tiktok_shop_product_id'] ?? null,
                'tiktok_shop_sku_id' => $row['tiktok_shop_sku_id'] ?? null,
            ], $this->tikTokLineSummary->fromOrderDetailResponse($orderDetailApi));
        }

        if ($raw === [] && Schema::hasTable('marketplace_channel_orders')) {
            $channelOrder = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderId)
                ->first();

            if ($channelOrder !== null) {
                $raw = $this->lineResolver->linesForOrder($channelOrder);
            }
        }

        $detailBySku = $this->indexDetailLineItems($orderDetailApi);

        $out = [];
        foreach ($raw as $line) {
            if (! is_array($line)) {
                continue;
            }
            $marketSku = strtoupper(trim((string) ($line['sku'] ?? '')));
            if ($marketSku !== '' && isset($detailBySku[$marketSku])) {
                $line = array_merge($detailBySku[$marketSku], $line);
            }
            $enriched = $this->enrichLineWithAriaItem($line);
            if (! $this->lineIsRenderableOnAwb($enriched)) {
                continue;
            }
            $out[] = $enriched;
        }

        if ($out === [] && $orderDetailApi !== null) {
            foreach ($this->tikTokLineSummary->fromOrderDetailResponse($orderDetailApi) as $row) {
                $enriched = $this->enrichLineWithAriaItem($row);
                if (! $this->lineIsRenderableOnAwb($enriched)) {
                    continue;
                }
                $out[] = $enriched;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>|null  $orderDetailApi
     * @return array<string, array{product_name?: string, variant_sku?: string, sku: string, qty: float}>
     */
    private function indexDetailLineItems(?array $orderDetailApi): array
    {
        if ($orderDetailApi === null) {
            return [];
        }

        $index = [];
        foreach ($this->tikTokLineSummary->fromOrderDetailResponse($orderDetailApi) as $row) {
            $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
            if ($sku === '') {
                continue;
            }
            $index[$sku] = $row;
        }

        return $index;
    }

    private function invoicePrefixForOrder(string $orderId): string
    {
        if (Schema::hasTable('marketplace_channel_orders')) {
            $row = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderId)
                ->first();

            if ($row !== null && strtoupper((string) ($row->commerce_platform ?? '')) === 'TOKOPEDIA') {
                return 'TP';
            }
        }

        return 'TT';
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{sku: string, name: string, qty: float, product_name: string, variant_sku: string, seller_sku: string}
     */
    private function enrichLineWithAriaItem(array $line): array
    {
        $marketSku = strtoupper(trim((string) ($line['sku'] ?? '')));
        $qty = (float) ($line['qty'] ?? 0);
        $item = $this->findItemForLine($line);

        $sellerSku = $marketSku;
        $ariaName = '';
        if ($item !== null) {
            $code = strtoupper(trim((string) $item->code));
            if ($code !== '') {
                $sellerSku = $code;
            }
            $ariaName = trim((string) $item->name);
        }

        $variantSku = trim((string) ($line['variant_sku'] ?? ''));
        $productName = trim((string) ($line['product_name'] ?? ''));
        if ($productName === '' && $ariaName !== '') {
            $productName = $ariaName;
        }

        if ($sellerSku === '') {
            $sellerSku = $marketSku !== ''
                ? $marketSku
                : ($variantSku !== '' ? strtoupper($variantSku) : $this->fallbackSellerSkuFromTikTokIds($line));
        }

        return [
            'sku' => $sellerSku,
            'name' => $ariaName !== '' ? $ariaName : $productName,
            'qty' => $qty,
            'product_name' => $productName,
            'variant_sku' => $variantSku,
            'seller_sku' => $sellerSku,
        ];
    }

    /**
     * @param  array{sku: string, name: string, qty: float, product_name: string, variant_sku: string, seller_sku: string}  $line
     */
    private function lineIsRenderableOnAwb(array $line): bool
    {
        if ((float) ($line['qty'] ?? 0) <= 0) {
            return false;
        }

        return trim((string) ($line['seller_sku'] ?? '')) !== ''
            || trim((string) ($line['product_name'] ?? '')) !== ''
            || trim((string) ($line['variant_sku'] ?? '')) !== '';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function fallbackSellerSkuFromTikTokIds(array $line): string
    {
        $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));
        if ($skuId !== '') {
            return 'SKU:'.$skuId;
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function findItemForLine(array $line): ?Item
    {
        $itemId = isset($line['item_id']) ? (int) $line['item_id'] : 0;
        if ($itemId > 0) {
            return Item::query()->find($itemId);
        }

        $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
        $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));
        if ($productId !== '' && $skuId !== '') {
            $byTikTok = Item::query()
                ->where('tiktok_shop_product_id', $productId)
                ->where('tiktok_shop_sku_id', $skuId)
                ->orderBy('id')
                ->first();
            if ($byTikTok !== null) {
                return $byTikTok;
            }
        }

        $marketSku = strtoupper(trim((string) ($line['sku'] ?? '')));
        if ($marketSku === '') {
            return null;
        }

        return Item::query()
            ->where(function ($query) use ($marketSku) {
                $query->where('code', $marketSku)
                    ->orWhere('legacy_code', $marketSku);
            })
            ->orderBy('id')
            ->first();
    }
}