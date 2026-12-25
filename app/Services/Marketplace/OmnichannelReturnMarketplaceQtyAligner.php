<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use Illuminate\Support\Facades\Schema;

/**
 * Align native RETURN matched rows with explicit marketplace return quantities (same-SKU & multi-SKU partial returns).
 *
 * Uses dedicated return-signal payloads (TikTok return_line_items / cancelled line_items rows, Shopee returned_qty /
 * return_requested_qty) rather than OmnichannelPostSellLineResolver so original 2pc order shadows never overwrite
 * a 1pc partial return via max().
 */
class OmnichannelReturnMarketplaceQtyAligner
{
    public function __construct(
        private TikTokOrderLineSummary $tikTokLineSummary,
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
    ) {}

    /**
     * @return array<string, float> uppercase SKU => explicit returned qty
     */
    public function quantityOverlayBySku(MarketplaceChannelOrder $order): array
    {
        $explicit = $this->explicitReturnOverlay($order);

        return $explicit !== null ? $explicit['by_sku'] : [];
    }

    /**
     * @return array{by_item_id: array<int, float>, by_sku: array<string, float>}|null
     */
    public function explicitReturnOverlay(MarketplaceChannelOrder $order): ?array
    {
        $channel = strtolower(trim((string) $order->channel));
        $rawReturnLines = match ($channel) {
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK => $this->extractTikTokExplicitReturnLines($order),
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE => $this->extractShopeeExplicitReturnLines($order),
            default => [],
        };

        if ($rawReturnLines === []) {
            return null;
        }

        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
        $byItemId = [];
        $bySku = [];

        foreach ($rawReturnLines as $line) {
            $qty = (float) ($line['qty'] ?? 0);
            if ($qty <= 0) {
                continue;
            }

            $linkedItem = $this->marketplaceLinkResolver->resolveItemForLine($channel, $line, $shopRef);
            $rawSku = strtoupper(trim((string) ($line['sku'] ?? '')));

            if ($linkedItem === null && $rawSku !== '') {
                $linkedItem = Item::findBySku($rawSku);
            }

            if ($linkedItem !== null) {
                $itemId = (int) $linkedItem->id;
                if ($itemId > 0) {
                    $byItemId[$itemId] = ($byItemId[$itemId] ?? 0.0) + $qty;
                }
                $ariaCode = strtoupper(trim((string) $linkedItem->code));
                if ($ariaCode !== '') {
                    $bySku[$ariaCode] = ($bySku[$ariaCode] ?? 0.0) + $qty;
                }
                if ($rawSku !== '' && $rawSku !== $ariaCode) {
                    $bySku[$rawSku] = ($bySku[$rawSku] ?? 0.0) + $qty;
                }

                continue;
            }

            if ($rawSku !== '') {
                $bySku[$rawSku] = ($bySku[$rawSku] ?? 0.0) + $qty;
            }
        }

        if ($byItemId === [] && $bySku === []) {
            return null;
        }

        return [
            'by_item_id' => $byItemId,
            'by_sku' => $bySku,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function alignMatchedItems(MarketplaceChannelOrder $order, array $items): array
    {
        if ($items === []) {
            return [];
        }

        $explicit = $this->explicitReturnOverlay($order);
        if ($explicit === null) {
            return $items;
        }

        $aligned = [];
        foreach ($items as $row) {
            $itemId = (int) ($row['itemId'] ?? 0);
            $code = strtoupper(trim((string) ($row['code'] ?? '')));

            $qty = null;
            if ($itemId > 0 && isset($explicit['by_item_id'][$itemId])) {
                $qty = (float) $explicit['by_item_id'][$itemId];
            } elseif ($code !== '' && isset($explicit['by_sku'][$code])) {
                $qty = (float) $explicit['by_sku'][$code];
            }

            if ($qty === null || $qty <= 0) {
                continue;
            }

            $unit = (float) ($row['price'] ?? 0);
            $row['quantity'] = $qty;
            $row['subtotal'] = round($unit * $qty, 2);
            $aligned[] = $row;
        }

        return $aligned;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractTikTokExplicitReturnLines(MarketplaceChannelOrder $order): array
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return [];
        }

        if (Schema::hasTable('marketplace_webhook_events')) {
            $events = MarketplaceWebhookEvent::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderRef)
                ->orderByDesc('received_at')
                ->orderByDesc('id')
                ->limit(30)
                ->get();

            foreach ($events as $event) {
                if (! is_array($event->payload)) {
                    continue;
                }
                $lines = $this->tikTokLineSummary->extractExplicitReturnLinesFromWebhookPayload($event->payload);
                if ($lines !== []) {
                    return $lines;
                }
            }
        }

        if (Schema::hasTable('marketplace_order_shadows')) {
            $shadow = MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('external_order_sn', $orderRef)
                ->first();

            if ($shadow !== null && is_array($shadow->channel_payload)) {
                $lines = $this->tikTokLineSummary->extractExplicitReturnLinesFromOrderDetail($shadow->channel_payload);
                if ($lines !== []) {
                    return $lines;
                }
            }
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractShopeeExplicitReturnLines(MarketplaceChannelOrder $order): array
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return [];
        }

        if (Schema::hasTable('marketplace_order_shadows')) {
            $shadow = MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', $orderRef)
                ->first();

            if ($shadow !== null && is_array($shadow->channel_payload)) {
                $orderRow = $shadow->channel_payload['response']['order_list'][0] ?? null;
                $fromShadow = $this->extractShopeeReturnedItemsFromOrderRow(is_array($orderRow) ? $orderRow : null);
                if ($fromShadow !== []) {
                    return $fromShadow;
                }
            }
        }

        if (Schema::hasTable('marketplace_webhook_events')) {
            $events = MarketplaceWebhookEvent::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $orderRef)
                ->orderByDesc('received_at')
                ->orderByDesc('id')
                ->limit(30)
                ->get();

            foreach ($events as $event) {
                if (! is_array($event->payload)) {
                    continue;
                }
                $data = is_array($event->payload['data'] ?? null) ? $event->payload['data'] : $event->payload;
                $fromEvent = $this->extractShopeeReturnedItemsFromOrderRow(is_array($data) ? $data : null);
                if ($fromEvent !== []) {
                    return $fromEvent;
                }
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>|null  $orderRow
     * @return list<array<string, mixed>>
     */
    private function extractShopeeReturnedItemsFromOrderRow(?array $orderRow): array
    {
        if (! is_array($orderRow)) {
            return [];
        }

        $returnLines = $orderRow['return_line_items'] ?? $orderRow['return_items'] ?? null;
        if (is_array($returnLines) && $returnLines !== []) {
            return $this->aggregateShopeeReturnRows($returnLines, preferPurchaseQtyFallback: true);
        }

        $itemList = $orderRow['item_list'] ?? null;
        if (! is_array($itemList) || $itemList === []) {
            return [];
        }

        return $this->aggregateShopeeReturnRows($itemList, preferPurchaseQtyFallback: false);
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private function aggregateShopeeReturnRows(array $rows, bool $preferPurchaseQtyFallback): array
    {
        $buckets = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $returnedQty = (float) ($row['returned_qty'] ?? 0);
            $requestedQty = (float) ($row['return_requested_qty'] ?? 0);
            $explicitReturnQty = (float) ($row['return_quantity'] ?? $row['return_qty'] ?? 0);

            $qty = 0.0;
            if ($returnedQty > 0) {
                $qty = $returnedQty;
            } elseif ($requestedQty > 0) {
                $qty = $requestedQty;
            } elseif ($explicitReturnQty > 0) {
                $qty = $explicitReturnQty;
            } elseif ($preferPurchaseQtyFallback) {
                $qty = (float) ($row['amount'] ?? $row['quantity'] ?? $row['model_quantity_purchased'] ?? 0);
            }

            if ($qty <= 0) {
                continue;
            }

            $shopeeItemId = (int) ($row['shopee_item_id'] ?? $row['item_id'] ?? 0);
            $shopeeModelId = (int) ($row['shopee_model_id'] ?? $row['model_id'] ?? 0);
            $sku = '';
            foreach (['model_sku', 'item_sku', 'sku'] as $skuKey) {
                $candidate = strtoupper(trim((string) ($row[$skuKey] ?? '')));
                if ($candidate !== '') {
                    $sku = $candidate;
                    break;
                }
            }

            if ($sku === '' && ($shopeeItemId <= 0 || $shopeeModelId <= 0)) {
                continue;
            }

            $key = $shopeeItemId.'|'.$shopeeModelId.'|'.$sku;
            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'sku' => $sku,
                    'qty' => $qty,
                    'shopee_item_id' => $shopeeItemId > 0 ? $shopeeItemId : null,
                    'shopee_model_id' => $shopeeModelId > 0 ? $shopeeModelId : null,
                ];

                continue;
            }

            $buckets[$key]['qty'] = (float) $buckets[$key]['qty'] + $qty;
        }

        return array_values($buckets);
    }
}
