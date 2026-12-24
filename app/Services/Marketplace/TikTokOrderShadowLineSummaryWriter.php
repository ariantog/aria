<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use Illuminate\Support\Facades\Schema;

/**
 * Persist TikTok/Tokopedia normalized order lines on marketplace_order_shadows.line_summary.
 */
class TikTokOrderShadowLineSummaryWriter
{
    /**
     * @param  list<array<string, mixed>>  $normalizedLines  Output shape from TikTokOrderLineSummary::fromOrderDetailResponse
     */
    public function persistFromNormalizedLines(MarketplaceChannelOrder $order, array $normalizedLines): void
    {
        if (! Schema::hasTable('marketplace_order_shadows') || $normalizedLines === []) {
            return;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return;
        }

        $lines = [];
        foreach ($normalizedLines as $row) {
            if (! is_array($row)) {
                continue;
            }
            $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
            $qty = (float) ($row['qty'] ?? 0);
            if ($sku === '' || $qty <= 0) {
                continue;
            }

            $entry = [
                'sku' => $sku,
                'qty' => $qty,
            ];

            if (isset($row['amount']) && $row['amount'] !== null && is_numeric($row['amount'])) {
                $entry['amount'] = (float) $row['amount'];
            }

            $productId = trim((string) ($row['tiktok_shop_product_id'] ?? ''));
            $skuId = trim((string) ($row['tiktok_shop_sku_id'] ?? ''));
            if ($productId !== '') {
                $entry['tiktok_shop_product_id'] = $productId;
            }
            if ($skuId !== '') {
                $entry['tiktok_shop_sku_id'] = $skuId;
            }

            $lines[] = $entry;
        }

        if ($lines === []) {
            return;
        }

        $shopId = 0;
        if (is_numeric((string) $order->shop_ref)) {
            $shopId = (int) $order->shop_ref;
        }

        MarketplaceOrderShadow::query()->updateOrCreate(
            [
                'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                'external_order_sn' => $orderRef,
            ],
            [
                'shop_id' => $shopId,
                'channel_status' => (string) ($order->order_status ?? ''),
                'last_push_code' => 0,
                'compare_status' => MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
                'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
                'line_summary' => [
                    'lines' => $lines,
                    'line_count' => count($lines),
                ],
                'last_event_at' => now(),
            ],
        );
    }
}
