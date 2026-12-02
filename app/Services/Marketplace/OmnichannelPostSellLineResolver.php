<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\TiktokShopSync;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

/**
 * Resolve sell lines from shadow storage / on_order reservations (no new marketplace API).
 */
class OmnichannelPostSellLineResolver
{
    public function __construct(
        private ShopeeOrderLineSummary $shopeeLineSummary,
        private TikTokOrderLineSummary $tikTokLineSummary,
        private TikTokShopOpenApiService $tikTokOpenApi,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function linesForOrder(MarketplaceChannelOrder $order, bool $allowLiveMarketplaceApi = true): array
    {
        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return $this->linesForShopee($orderRef);
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return $this->linesForTikTok($order, $allowLiveMarketplaceApi);
        }

        return [];
    }

    /**
     * Shadow / webhook / reservation only — no live TikTok or Shopee API.
     */
    public function persistedLinesForOrder(MarketplaceChannelOrder $order): array
    {
        return $this->linesForOrder($order, allowLiveMarketplaceApi: false);
    }

    /**
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function linesForShopee(string $orderRef): array
    {
        if (Schema::hasTable('marketplace_order_shadows')) {
            $shadow = MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', $orderRef)
                ->first();

            if ($shadow !== null) {
                $fromSummary = $this->linesFromShadowSummary($shadow);
                if ($fromSummary !== []) {
                    return $fromSummary;
                }

                if ($shadow->detailLoaded()) {
                    $orderRow = $shadow->channel_payload['response']['order_list'][0] ?? null;
                    $parsed = $this->shopeeLineSummary->fromOrderRow(is_array($orderRow) ? $orderRow : null);

                    return $this->normalizeShopeeLines($parsed['lines'] ?? []);
                }
            }
        }

        return $this->linesFromReservations(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $orderRef);
    }

    /**
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function linesForTikTok(MarketplaceChannelOrder $order, bool $allowLiveMarketplaceApi): array
    {
        $fromWebhooks = $this->linesFromTikTokWebhookHistory((string) $order->order_ref);
        if ($fromWebhooks !== []) {
            return $fromWebhooks;
        }

        $fromReservations = $this->linesFromReservations(
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            (string) $order->order_ref,
        );
        if ($fromReservations !== []) {
            return $fromReservations;
        }

        if ($allowLiveMarketplaceApi && (bool) config('marketplace.post_sell.fetch_tiktok_lines_on_post', true)) {
            return $this->linesFromTikTokOrderDetail($order);
        }

        return [];
    }

    /**
     * Newest status-only webhooks often lack line_items; scan recent history for a payload with SKU rows.
     *
     * @return list<array<string, mixed>>
     */
    private function linesFromTikTokWebhookHistory(string $orderRef): array
    {
        if (! Schema::hasTable('marketplace_webhook_events') || $orderRef === '') {
            return [];
        }

        $events = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        foreach ($events as $event) {
            if (! is_array($event->payload)) {
                continue;
            }
            $skuLines = $this->tikTokLineSummary->fromWebhookPayload($event->payload);
            if ($skuLines === []) {
                $skuLines = $this->tikTokLineSummary->fromOrderDetailResponse($event->payload);
            }
            if ($skuLines === []) {
                continue;
            }

            return array_map(static fn (array $row) => [
                'sku' => $row['sku'],
                'qty' => $row['qty'],
                'amount' => null,
                'tiktok_shop_product_id' => $row['tiktok_shop_product_id'] ?? null,
                'tiktok_shop_sku_id' => $row['tiktok_shop_sku_id'] ?? null,
            ], $skuLines);
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function linesFromTikTokOrderDetail(MarketplaceChannelOrder $order): array
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return [];
        }

        $shopCipher = null;
        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
        if ($shopRef !== null && Schema::hasTable('tiktok_shop_syncs')) {
            $fromSync = TiktokShopSync::query()->where('shop_ref', $shopRef)->value('shop_cipher');
            if (filled($fromSync)) {
                $shopCipher = trim((string) $fromSync);
            }
        }
        if ($shopCipher === null || $shopCipher === '') {
            $fallback = trim((string) config('tiktok_shop.shop_cipher', ''));
            $shopCipher = $fallback !== '' ? $fallback : null;
        }

        $detail = $this->tikTokOpenApi->getOrderDetail($orderRef, $shopCipher, $shopRef);
        if ($detail === null) {
            return [];
        }

        $skuLines = $this->tikTokLineSummary->fromOrderDetailResponse($detail);
        if ($skuLines === []) {
            return [];
        }

        return array_map(static fn (array $row) => [
            'sku' => $row['sku'],
            'qty' => $row['qty'],
            'amount' => null,
            'tiktok_shop_product_id' => $row['tiktok_shop_product_id'] ?? null,
            'tiktok_shop_sku_id' => $row['tiktok_shop_sku_id'] ?? null,
        ], $skuLines);
    }

    /**
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function linesFromShadowSummary(MarketplaceOrderShadow $shadow): array
    {
        $summary = $shadow->line_summary;
        if (! is_array($summary)) {
            return [];
        }

        $lines = $summary['lines'] ?? $summary;
        if (! is_array($lines)) {
            return [];
        }

        return $this->normalizeShopeeLines($lines);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function normalizeShopeeLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            $qty = (float) ($line['qty'] ?? 0);
            if ($sku === '' || $qty <= 0) {
                continue;
            }
            $amount = isset($line['amount']) ? (float) $line['amount'] : null;
            $row = ['sku' => $sku, 'qty' => $qty, 'amount' => $amount];
            $shopeeItemId = isset($line['shopee_item_id']) ? (int) $line['shopee_item_id'] : 0;
            $shopeeModelId = isset($line['shopee_model_id']) ? (int) $line['shopee_model_id'] : 0;
            if ($shopeeItemId > 0) {
                $row['shopee_item_id'] = $shopeeItemId;
            }
            if ($shopeeModelId > 0) {
                $row['shopee_model_id'] = $shopeeModelId;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function linesFromReservations(string $channel, string $orderRef): array
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return [];
        }

        $rows = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $items = Item::query()
            ->whereIn('id', $rows->pluck('item_id')->map(fn ($id) => (int) $id)->unique()->all())
            ->get(['id', 'code', 'shopee_item_id', 'shopee_model_id', 'tiktok_shop_product_id', 'tiktok_shop_sku_id'])
            ->keyBy('id');

        $out = [];
        foreach ($rows as $row) {
            $item = $items->get((int) $row->item_id);
            $sku = strtoupper(trim((string) ($item?->code ?? '')));
            $qty = (float) $row->qty;
            if ($sku === '' || $qty <= 0) {
                continue;
            }
            $line = [
                'sku' => $sku,
                'qty' => $qty,
                'amount' => null,
                'item_id' => (int) $row->item_id,
            ];
            if ($item !== null) {
                if ((int) ($item->shopee_item_id ?? 0) > 0) {
                    $line['shopee_item_id'] = (int) $item->shopee_item_id;
                }
                if ((int) ($item->shopee_model_id ?? 0) > 0) {
                    $line['shopee_model_id'] = (int) $item->shopee_model_id;
                }
                if (filled($item->tiktok_shop_product_id)) {
                    $line['tiktok_shop_product_id'] = (string) $item->tiktok_shop_product_id;
                }
                if (filled($item->tiktok_shop_sku_id)) {
                    $line['tiktok_shop_sku_id'] = (string) $item->tiktok_shop_sku_id;
                }
            }
            $out[] = $line;
        }

        return $out;
    }
}