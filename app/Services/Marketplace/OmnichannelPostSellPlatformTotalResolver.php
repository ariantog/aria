<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

/**
 * Buyer/platform payable from marketplace order JSON ({@code total_amount}), for native post-sell header adjustment.
 */
class OmnichannelPostSellPlatformTotalResolver
{
    public function __construct(
        private TikTokShopOpenApiService $tikTokOpenApi,
    ) {}

    public function totalAmountForOrder(MarketplaceChannelOrder $order, bool $allowLiveMarketplaceApi = true): ?float
    {
        $channel = strtolower((string) $order->channel);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return $this->totalForShopee(trim((string) $order->order_ref));
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return $this->totalForTikTok($order, $allowLiveMarketplaceApi);
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $matchedItems  Matcher rows with {@code subtotal}
     */
    public static function adjustmentForPlatformTotal(?float $platformTotal, array $matchedItems): float
    {
        if ($platformTotal === null) {
            return 0.0;
        }

        $itemsTotal = (float) collect($matchedItems)->sum('subtotal');

        return round($platformTotal - $itemsTotal, 2);
    }

    /**
     * Buyer-paid order total from a marketplace order row ({@code total_amount} and aliases).
     *
     * @param  array<string, mixed>  $row
     */
    public function buyerTotalFromMarketplaceOrderRow(array $row): ?float
    {
        return $this->readBuyerTotalFromRow($row);
    }

    private function totalForShopee(string $orderRef): ?float
    {
        if ($orderRef === '' || ! Schema::hasTable('marketplace_order_shadows')) {
            return null;
        }

        $shadow = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('external_order_sn', $orderRef)
            ->first();

        if ($shadow === null) {
            return null;
        }

        $summary = $shadow->line_summary;
        if (is_array($summary) && isset($summary['total_amount']) && is_numeric($summary['total_amount'])) {
            return (float) $summary['total_amount'];
        }

        $orderRow = $shadow->channel_payload['response']['order_list'][0] ?? null;
        if (is_array($orderRow)) {
            return $this->readBuyerTotalFromRow($orderRow);
        }

        return null;
    }

    private function totalForTikTok(MarketplaceChannelOrder $order, bool $allowLiveMarketplaceApi): ?float
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        if (Schema::hasTable('marketplace_webhook_events')) {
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

                $total = $this->readBuyerTotalFromTikTokPayload($event->payload);
                if ($total !== null) {
                    return $total;
                }
            }
        }

        if ($allowLiveMarketplaceApi && (bool) config('marketplace.post_sell.fetch_tiktok_lines_on_post', true)) {
            $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
            $ariaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
            $ariaWarehouseId = $ariaWarehouseId > 0 ? $ariaWarehouseId : null;

            $detail = $this->tikTokOpenApi->getOrderDetail($orderRef, null, $shopRef, $ariaWarehouseId);
            if ($detail !== null) {
                $orderRow = $this->tikTokOpenApi->extractFirstOrder($detail);
                if (is_array($orderRow)) {
                    return $this->readBuyerTotalFromRow($orderRow);
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function readBuyerTotalFromTikTokPayload(array $payload): ?float
    {
        $orderRow = $this->tikTokOpenApi->extractFirstOrder($payload);
        if (is_array($orderRow)) {
            $fromOrder = $this->readBuyerTotalFromRow($orderRow);
            if ($fromOrder !== null) {
                return $fromOrder;
            }
        }

        $data = $payload['data'] ?? null;
        if (is_array($data)) {
            return $this->readBuyerTotalFromRow($data);
        }

        return null;
    }

    /**
     * Platform buyer-paid total — prefer {@code total_amount}, not line list prices or {@code sub_total}.
     *
     * @param  array<string, mixed>  $row
     */
    private function readBuyerTotalFromRow(array $row): ?float
    {
        $bags = [$row];
        $payment = $row['payment'] ?? null;
        if (is_array($payment)) {
            $bags[] = $payment;
        }

        foreach ($bags as $bag) {
            foreach (['total_amount', 'payment_total_amount', 'order_amount'] as $key) {
                if (! isset($bag[$key]) || $bag[$key] === '' || $bag[$key] === null) {
                    continue;
                }
                if (! is_numeric($bag[$key])) {
                    continue;
                }
                $value = (float) $bag[$key];
                if ($value >= 0) {
                    return $value;
                }
            }
        }

        return null;
    }
}