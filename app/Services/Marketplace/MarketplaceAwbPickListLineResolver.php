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
     * @return list<array{sku: string, name: string, qty: float}>
     */
    public function pickLinesForTikTokOrder(string $orderId, ?array $orderDetailApi = null): array
    {
        $orderId = trim($orderId);
        if ($orderId === '') {
            return [];
        }

        $raw = [];
        if (Schema::hasTable('marketplace_channel_orders')) {
            $channelOrder = MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderId)
                ->first();

            if ($channelOrder !== null) {
                $raw = $this->lineResolver->linesForOrder($channelOrder);
            }
        }

        if ($raw === [] && $orderDetailApi !== null) {
            $raw = array_map(static fn (array $row) => [
                'sku' => $row['sku'],
                'qty' => $row['qty'],
                'amount' => null,
                'tiktok_shop_product_id' => $row['tiktok_shop_product_id'] ?? null,
                'tiktok_shop_sku_id' => $row['tiktok_shop_sku_id'] ?? null,
            ], $this->tikTokLineSummary->fromOrderDetailResponse($orderDetailApi));
        }

        $out = [];
        foreach ($raw as $line) {
            if (! is_array($line)) {
                continue;
            }
            $enriched = $this->enrichLineWithAriaItem($line);
            if ($enriched['sku'] === '' || $enriched['qty'] <= 0) {
                continue;
            }
            $out[] = $enriched;
        }

        return $out;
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
     * @return array{sku: string, name: string, qty: float}
     */
    private function enrichLineWithAriaItem(array $line): array
    {
        $marketSku = strtoupper(trim((string) ($line['sku'] ?? '')));
        $qty = (float) ($line['qty'] ?? 0);
        $item = $this->findItemForLine($line);

        $sku = $marketSku;
        $name = '';
        if ($item !== null) {
            $code = strtoupper(trim((string) $item->code));
            if ($code !== '') {
                $sku = $code;
            }
            $name = trim((string) $item->name);
        }

        return [
            'sku' => $sku,
            'name' => $name,
            'qty' => $qty,
        ];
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