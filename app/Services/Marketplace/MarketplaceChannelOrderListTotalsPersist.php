<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Schema;

/**
 * Denormalize line qty sum + buyer-paid total on marketplace_channel_orders for the orders list.
 * Values align with MOR/export {@code grand_total} / platform {@code total_amount}, not escrow.
 */
class MarketplaceChannelOrderListTotalsPersist
{
    public function __construct(
        private ShopeeOrderLineSummary $shopeeLineSummary,
        private TikTokOrderLineSummary $tikTokLineSummary,
        private OmnichannelPostSellPlatformTotalResolver $platformTotalResolver,
        private TikTokShopOpenApiService $tikTokOpenApi,
        private MarketplaceChannelOrderPaymentMethodResolver $paymentMethodResolver,
    ) {}

    /**
     * @param  array<string, mixed>|null  $orderRow  Shopee order_list[0]
     */
    public function persistFromShopeeOrderRow(MarketplaceChannelOrder $order, ?array $orderRow): void
    {
        if (! $this->columnsAvailable() || ! is_array($orderRow)) {
            return;
        }

        $summary = $this->shopeeLineSummary->fromOrderRow($orderRow);
        $qtyTotal = $this->sumPurchasedQty($summary['lines']);

        $payment = $this->platformTotalResolver->buyerTotalFromMarketplaceOrderRow($orderRow);
        if ($payment === null && isset($summary['total_amount']) && is_numeric($summary['total_amount'])) {
            $payment = (float) $summary['total_amount'];
        }

        $paymentMethod = $this->paymentMethodResolver->fromShopeeOrderRow($orderRow);

        $this->write($order, $qtyTotal, $payment, $paymentMethod);
    }

    /**
     * @param  array<string, mixed>|null  $apiResponse  TikTok get_order_detail response
     */
    public function persistFromTikTokApiResponse(MarketplaceChannelOrder $order, ?array $apiResponse): void
    {
        if (! $this->columnsAvailable() || ! is_array($apiResponse)) {
            return;
        }

        $lines = $this->tikTokLineSummary->fromOrderDetailResponse($apiResponse);
        $qtyTotal = $this->sumPurchasedQty($lines);

        $orderRow = $this->tikTokOpenApi->extractFirstOrder($apiResponse);
        $payment = is_array($orderRow)
            ? $this->platformTotalResolver->buyerTotalFromMarketplaceOrderRow($orderRow)
            : null;

        $paymentMethod = $this->paymentMethodResolver->fromTikTokApiResponse($apiResponse);

        $this->write($order, $qtyTotal, $payment, $paymentMethod);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function sumPurchasedQty(array $lines): ?int
    {
        if ($lines === []) {
            return null;
        }

        $sum = 0;
        foreach ($lines as $line) {
            $qty = (float) ($line['qty'] ?? 0);
            if ($qty > 0) {
                $sum += (int) round($qty);
            }
        }

        return $sum > 0 ? $sum : null;
    }

    private function write(
        MarketplaceChannelOrder $order,
        ?int $qtyTotal,
        ?float $payment,
        ?string $paymentMethod = null,
    ): void {
        $dirty = false;

        if ($qtyTotal !== null && Schema::hasColumn('marketplace_channel_orders', 'order_line_qty_total')) {
            $order->order_line_qty_total = $qtyTotal;
            $dirty = true;
        }

        if ($payment !== null
            && $payment >= 0
            && Schema::hasColumn('marketplace_channel_orders', 'order_payment_received')) {
            $order->order_payment_received = round($payment, 2);
            $dirty = true;
        }

        if (filled($paymentMethod)
            && Schema::hasColumn('marketplace_channel_orders', 'order_payment_method')) {
            $order->order_payment_method = $paymentMethod;
            $dirty = true;
        }

        if ($dirty) {
            $order->save();
        }
    }

    private function columnsAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'order_line_qty_total')
            && Schema::hasColumn('marketplace_channel_orders', 'order_payment_received');
    }
}