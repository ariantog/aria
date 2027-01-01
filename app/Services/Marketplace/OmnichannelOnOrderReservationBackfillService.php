<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use Illuminate\Support\Facades\Schema;

/**
 * TEMPORARY: create missing marketplace_on_order_reservations (+ on_order) from stored order lines.
 * Uses the same idempotent applyLines path as live webhooks — no transaction history replay.
 */
class OmnichannelOnOrderReservationBackfillService
{
    public function __construct(
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private ShopeePushWebhookOnOrderApplicator $shopeeOnOrder,
        private TikTokShopWebhookOnOrderApplicator $tiktokOnOrder,
    ) {}

    public function enabled(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasTable('marketplace_on_order_reservations')
            && ($this->shopeeOnOrder->enabled() || $this->tiktokOnOrder->enabled());
    }

    /**
     * @return array{orders_scanned: int, orders_eligible: int, orders_with_lines: int, reservation_lines: int, skipped_has_reservations: int, skipped_no_lines: int, applied: bool}
     */
    public function backfill(
        ?int $warehouseId = null,
        ?int $limit = null,
        bool $execute = false,
        bool $fetchOrderLines = false,
    ): array {
        $stats = [
            'orders_scanned' => 0,
            'orders_eligible' => 0,
            'orders_with_lines' => 0,
            'reservation_lines' => 0,
            'skipped_has_reservations' => 0,
            'skipped_no_lines' => 0,
            'applied' => $execute,
        ];

        if (! $this->enabled()) {
            return $stats;
        }

        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', [
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            ])
            ->where('aria_warehouse_id', '>', 0)
            ->orderByDesc('last_event_at');

        if ($warehouseId !== null && $warehouseId > 0) {
            $query->where('aria_warehouse_id', $warehouseId);
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $query->where(function ($q) {
                $q->whereNull('posted_transaction_id')->orWhere('posted_transaction_id', '<=', 0);
            });
        }
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
            $query->whereNull('posted_at');
        }

        foreach ($query->cursor() as $order) {
            if ($limit !== null && $stats['orders_scanned'] >= $limit) {
                break;
            }

            $stats['orders_scanned']++;

            $result = $this->backfillOrder($order, $execute, $fetchOrderLines);
            if (! $result['eligible']) {
                continue;
            }

            $stats['orders_eligible']++;
            $stats['skipped_has_reservations'] += $result['skipped_has_reservations'];

            if (! $result['has_lines']) {
                $stats['skipped_no_lines']++;

                continue;
            }

            if ($result['lines_to_apply'] === 0) {
                continue;
            }

            $stats['orders_with_lines']++;
            $stats['reservation_lines'] += $result['lines_to_apply'];
        }

        return $stats;
    }

    /**
     * One order: reserve the stored lines that hold no reservation yet in the order's own gudang. A line
     * whose SKU is not linked becomes a "SKU belum link" record instead (same applyLines path as a live push).
     *
     * @return array{eligible: bool, has_lines: bool, lines_to_apply: int, skipped_has_reservations: int, new_item_ids: list<int>}
     */
    public function backfillOrder(
        MarketplaceChannelOrder $order,
        bool $execute = false,
        bool $fetchOrderLines = false,
    ): array {
        $result = [
            'eligible' => false,
            'has_lines' => false,
            'lines_to_apply' => 0,
            'skipped_has_reservations' => 0,
            'new_item_ids' => [],
        ];

        if (! $this->reserveEligibility->shouldReserve($order)) {
            return $result;
        }

        $result['eligible'] = true;

        $lines = $this->lineResolver->linesForOrder($order, $fetchOrderLines);
        if ($lines === []) {
            return $result;
        }

        $result['has_lines'] = true;

        $whId = (int) $order->aria_warehouse_id;
        $channel = strtolower((string) $order->channel);
        $orderRef = (string) $order->order_ref;

        $linesToApply = [];
        foreach ($lines as $line) {
            $normalized = $this->normalizeLine($line);
            if ((float) ($normalized['qty'] ?? 0) <= 0) {
                continue;
            }

            $item = $this->itemMatcher->resolveItemForOnOrderReservation($channel, $normalized);
            if ($item !== null
                && $this->lineHasReservation($channel, $orderRef, $whId, (int) $item->id)) {
                $result['skipped_has_reservations']++;

                continue;
            }

            $linesToApply[] = $normalized;
        }

        $result['lines_to_apply'] = count($linesToApply);

        if ($linesToApply === [] || ! $execute) {
            return $result;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $result['new_item_ids'] = $this->shopeeOnOrder->applyLines(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                $orderRef,
                $whId,
                $linesToApply,
            );
        } elseif ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $result['new_item_ids'] = $this->tiktokOnOrder->applyLines(
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                $orderRef,
                $whId,
                $linesToApply,
            );
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function normalizeLine(array $line): array
    {
        $row = [
            'sku' => (string) ($line['sku'] ?? ''),
            'qty' => (float) ($line['qty'] ?? 0),
        ];
        if (isset($line['shopee_item_id']) && (int) $line['shopee_item_id'] > 0) {
            $row['shopee_item_id'] = (int) $line['shopee_item_id'];
        }
        if (isset($line['shopee_model_id']) && (int) $line['shopee_model_id'] > 0) {
            $row['shopee_model_id'] = (int) $line['shopee_model_id'];
        }
        if (filled($line['tiktok_shop_product_id'] ?? null)) {
            $row['tiktok_shop_product_id'] = (string) $line['tiktok_shop_product_id'];
        }
        if (filled($line['tiktok_shop_sku_id'] ?? null)) {
            $row['tiktok_shop_sku_id'] = (string) $line['tiktok_shop_sku_id'];
        }

        return $row;
    }

    private function lineHasReservation(string $channel, string $orderRef, int $warehouseId, int $itemId): bool
    {
        if ($itemId <= 0) {
            return false;
        }

        return MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->exists();
    }
}
