<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Warm Shopee shadow detail / TikTok order detail before native post when line rows are missing.
 */
class OmnichannelPostSellLinePrefetcher
{
    public function __construct(
        private OmnichannelPostSellLineResolver $lineResolver,
        private ShopeeOrderShadowRecorder $shopeeShadowRecorder,
        private TikTokShopOpenApiService $tikTokOpenApi,
        private TikTokOrderLineSummary $tikTokLineSummary,
        private TikTokOrderShadowLineSummaryWriter $tikTokShadowLineSummaryWriter,
    ) {}

    /**
     * @param  Collection<int, MarketplaceChannelOrder>  $orders
     * @return array{attempted: int, warmed: int, skipped: int, failures: list<string>}
     */
    public function prefetchForOrders(Collection $orders): array
    {
        $stats = [
            'attempted' => 0,
            'warmed' => 0,
            'skipped' => 0,
            'failures' => [],
        ];

        foreach ($orders as $order) {
            if (! $order instanceof MarketplaceChannelOrder) {
                continue;
            }

            if ($this->lineResolver->persistedLinesForOrder($order) !== []) {
                $stats['skipped']++;

                continue;
            }

            $stats['attempted']++;
            $result = $this->prefetchOrder($order);
            if ($result['warmed']) {
                $stats['warmed']++;
            } elseif ($result['error'] !== null) {
                $stats['failures'][] = $order->order_ref.': '.$result['error'];
            }
        }

        return $stats;
    }

    /**
     * @return array{warmed: bool, source: ?string, error: ?string}
     */
    public function prefetchOrder(MarketplaceChannelOrder $order): array
    {
        $channel = strtolower((string) $order->channel);

        return match ($channel) {
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE => $this->prefetchShopee($order),
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK => $this->prefetchTikTok($order),
            default => ['warmed' => false, 'source' => null, 'error' => 'Channel tidak didukung prefetch.'],
        };
    }

    /**
     * @return array{warmed: bool, source: ?string, error: ?string}
     */
    private function prefetchShopee(MarketplaceChannelOrder $order): array
    {
        if (! Schema::hasTable('marketplace_order_shadows')) {
            return ['warmed' => false, 'source' => null, 'error' => 'Shadow table missing.'];
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return ['warmed' => false, 'source' => null, 'error' => 'order_ref kosong.'];
        }

        $shopId = $this->shopRefToPositiveInt($order->shop_ref);

        try {
            $shadow = $this->shopeeShadowRecorder->recordFromPush(
                $shopId,
                $orderRef,
                $order->order_status,
                3,
            );
        } catch (\Throwable $e) {
            Log::warning('Post-sell Shopee shadow prefetch failed', [
                'order_ref' => $orderRef,
                'message' => $e->getMessage(),
            ]);

            return ['warmed' => false, 'source' => null, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }

        $warmed = $this->lineResolver->linesForOrder($order->fresh() ?? $order) !== [];

        return [
            'warmed' => $warmed,
            'source' => $warmed ? 'shopee_shadow' : null,
            'error' => $warmed ? null : 'Shopee get_order_detail tidak menghasilkan line_summary.',
        ];
    }

    /**
     * @return array{warmed: bool, source: ?string, error: ?string}
     */
    private function prefetchTikTok(MarketplaceChannelOrder $order): array
    {
        if (! (bool) config('marketplace.post_sell.fetch_tiktok_lines_on_post', true)) {
            return ['warmed' => false, 'source' => null, 'error' => 'fetch_tiktok_lines_on_post=false.'];
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return ['warmed' => false, 'source' => null, 'error' => 'order_ref kosong.'];
        }

        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
        $ariaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $ariaWarehouseId = $ariaWarehouseId > 0 ? $ariaWarehouseId : null;
        $detail = $this->tikTokOpenApi->getOrderDetail($orderRef, null, $shopRef, $ariaWarehouseId);
        if ($detail === null) {
            Log::warning('Post-sell TikTok get_order_detail returned null', [
                'order_ref' => $orderRef,
                'shop_ref' => $shopRef,
            ]);

            return ['warmed' => false, 'source' => null, 'error' => 'TikTok get_order_detail gagal (cek OAuth / shop_cipher).'];
        }

        $firstOrder = $this->tikTokOpenApi->extractFirstOrder($detail);
        $rawRows = $this->tikTokLineSummary->collectRawLineRowsFromDetailResponse($detail);
        $lines = $this->tikTokLineSummary->fromOrderDetailResponse($detail);

        if ($lines === []) {
            $dataOrders = $detail['data']['orders'] ?? null;
            $hasDataOrders = is_array($dataOrders) && $dataOrders !== [];
            $commercePlatform = is_array($firstOrder) ? ($firstOrder['commerce_platform'] ?? null) : null;
            $unitQtyDefaultOn = $this->tikTokLineSummary->tiktokUnitLineQtyDefaultEnabled();

            Log::warning('Post-sell TikTok prefetch tidak menghasilkan baris', [
                'order_ref' => $orderRef,
                'shop_ref' => $shopRef,
                'commerce_platform' => $commercePlatform,
                'has_data_orders' => $hasDataOrders,
                'extract_first_order' => $firstOrder !== null,
                'raw_line_items_count' => count($rawRows),
                'normalized_line_count' => 0,
                'tiktok_unit_line_qty_default' => $unitQtyDefaultOn,
            ]);

            if ($rawRows !== [] && ! $unitQtyDefaultOn) {
                Log::warning('Post-sell TikTok: raw line_items ada tetapi OMNICHANNEL_POST_SELL_TIKTOK_UNIT_LINE_QTY=false — qty 0 tanpa field quantity tidak dinormalisasi (default seharusnya true).', [
                    'order_ref' => $orderRef,
                ]);
            }

            if ($firstOrder === null) {
                return [
                    'warmed' => false,
                    'source' => null,
                    'error' => 'TikTok order tidak ada di API (kosong) — cek shop_cipher & shop_ref.',
                ];
            }

            if ($rawRows !== []) {
                return [
                    'warmed' => false,
                    'source' => null,
                    'error' => 'TikTok line_items ada tetapi tidak ada baris valid (SKU kosong / qty 0 tanpa product_id+sku_id / gagal normalisasi atau agregasi?).',
                ];
            }

            return ['warmed' => false, 'source' => null, 'error' => 'TikTok detail tanpa line_items.'];
        }

        $this->persistTikTokPrefetchEvent($order, $detail);
        $this->tikTokShadowLineSummaryWriter->persistFromNormalizedLines($order, $lines);

        $warmed = $this->lineResolver->linesForOrder($order->fresh() ?? $order) !== [];

        return [
            'warmed' => $warmed,
            'source' => $warmed ? 'tiktok_order_detail' : null,
            'error' => $warmed ? null : 'Prefetch TikTok tersimpan tetapi resolver masih kosong.',
        ];
    }

    /**
     * @param  array<string, mixed>  $detailApiResponse
     */
    private function persistTikTokPrefetchEvent(MarketplaceChannelOrder $order, array $detailApiResponse): void
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return;
        }

        $orderRef = trim((string) $order->order_ref);
        $idempotency = 'aria:post-sell-lines:tiktok:'.sha1($orderRef);

        MarketplaceWebhookEvent::query()->updateOrCreate(
            ['idempotency_key' => $idempotency],
            [
                'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                'event_type' => 'post_sell_line_prefetch',
                'shop_ref' => $order->shop_ref,
                'order_ref' => $orderRef,
                'order_status' => $order->order_status,
                'signature_ok' => true,
                'payload' => $detailApiResponse,
                'received_at' => now(),
            ],
        );
    }

    private function shopRefToPositiveInt(mixed $shopRef): ?int
    {
        $shopRef = trim((string) $shopRef);
        if ($shopRef === '' || ! ctype_digit($shopRef)) {
            return null;
        }

        $id = (int) $shopRef;

        return $id > 0 ? $id : null;
    }
}
