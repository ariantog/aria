<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use Illuminate\Support\Facades\Schema;

/**
 * Shopee COMPLETED orders can still have post-ship return/refund signals in get_order_detail
 * (return_request_due_date, item_list return qty fields) while order_status stays COMPLETED.
 */
class ShopeePostShipReturnDetector
{
    public function orderHasPostShipReturnSignal(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        $status = strtoupper(trim((string) $order->order_status));
        if ($status !== 'COMPLETED') {
            return false;
        }

        return $this->detailRowIndicatesPostShipReturn($this->resolveOrderDetailRow($order));
    }

    /**
     * @param  array<string, mixed>|null  $orderRow  get_order_detail order_list[0]
     */
    public function detailRowIndicatesPostShipReturn(?array $orderRow): bool
    {
        if (! is_array($orderRow)) {
            return false;
        }

        if (isset($orderRow['return_request_due_date']) && (int) $orderRow['return_request_due_date'] > 0) {
            return true;
        }

        $items = $orderRow['item_list'] ?? [];
        if (! is_array($items)) {
            return false;
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            if ((float) ($item['return_requested_qty'] ?? 0) > 0) {
                return true;
            }

            if ((float) ($item['returned_qty'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveOrderDetailRow(MarketplaceChannelOrder $order): ?array
    {
        if (! Schema::hasTable('marketplace_order_shadows')) {
            return null;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        $shadow = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('external_order_sn', $orderRef)
            ->first();

        if ($shadow === null || ! is_array($shadow->channel_payload)) {
            return null;
        }

        $row = $shadow->channel_payload['response']['order_list'][0] ?? null;

        return is_array($row) ? $row : null;
    }
}