<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use Illuminate\Support\Facades\Schema;

/**
 * After Shopee/TikTok marketplace IDs are saved on an item, reserve on_order for eligible open
 * channel orders that reference those IDs (same order-ref discovery as post-sell flag refresh).
 */
class OmnichannelOnOrderReserveAfterItemLinkService
{
    public function __construct(
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private OmnichannelPostSellLineResolver $lineResolver,
        private ShopeePushWebhookOnOrderApplicator $shopeeOnOrder,
        private TikTokShopWebhookOnOrderApplicator $tiktokOnOrder,
        private OmnichannelPostSellEligibility $postSellEligibility,
        private OmnichannelPostSellStatsScope $statsScope,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelOnOrderReserveCrossChannelHook $crossChannelHook,
    ) {}

    /**
     * @param  list<string>  $orderRefs
     * @return int Number of orders that received at least one new reservation line
     */
    public function reserveForOrderRefs(array $orderRefs): int
    {
        if (! $this->canRun() || $orderRefs === []) {
            return 0;
        }

        $orderRefs = array_values(array_unique(array_filter(array_map(
            static fn ($v) => trim((string) $v),
            $orderRefs,
        ), static fn (string $v) => $v !== '')));

        if ($orderRefs === []) {
            return 0;
        }

        $reservedOrderCount = 0;

        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', [
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            ])
            ->whereIn('order_ref', $orderRefs)
            ->where('aria_warehouse_id', '>', 0);

        $this->statsScope->constrainRollingWindow($query);

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $query->where(function ($q) {
                $q->whereNull('posted_transaction_id')->orWhere('posted_transaction_id', '<=', 0);
            });
        }

        $query->orderBy('id')->chunkById(50, function ($orders) use (&$reservedOrderCount): void {
            /** @var MarketplaceChannelOrder $order */
            foreach ($orders as $order) {
                if ($this->reserveForOrderIfEligible($order)) {
                    $reservedOrderCount++;
                }
                $this->workflowResolver->refreshByOrderRef(
                    (string) $order->channel,
                    (string) $order->order_ref,
                );
            }
        });

        return $reservedOrderCount;
    }

    private function canRun(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasTable('marketplace_on_order_reservations')
            && ($this->shopeeOnOrder->enabled() || $this->tiktokOnOrder->enabled());
    }

    private function reserveForOrderIfEligible(MarketplaceChannelOrder $order): bool
    {
        if (! in_array(strtolower((string) $order->channel), $this->postSellEligibility->allowedChannels(), true)) {
            return false;
        }

        if (! $this->reserveEligibility->shouldReserve($order)) {
            return false;
        }

        $lines = $this->lineResolver->persistedLinesForOrder($order);
        if ($lines === []) {
            return false;
        }

        $whId = (int) $order->aria_warehouse_id;
        $orderRef = (string) $order->order_ref;
        $channel = strtolower((string) $order->channel);

        $normalized = array_map(static function ($line) {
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
            if (isset($line['tiktok_shop_product_id']) && trim((string) $line['tiktok_shop_product_id']) !== '') {
                $row['tiktok_shop_product_id'] = trim((string) $line['tiktok_shop_product_id']);
            }
            if (isset($line['tiktok_shop_sku_id']) && trim((string) $line['tiktok_shop_sku_id']) !== '') {
                $row['tiktok_shop_sku_id'] = trim((string) $line['tiktok_shop_sku_id']);
            }

            return $row;
        }, $lines);

        $beforeCount = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $whId)
            ->count();

        $newItemIds = [];
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $newItemIds = $this->shopeeOnOrder->applyLines(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $orderRef, $whId, $normalized);
        } elseif ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $newItemIds = $this->tiktokOnOrder->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef, $whId, $normalized);
        } else {
            return false;
        }

        $this->crossChannelHook->afterNewReservations($channel, $orderRef, $whId, $newItemIds);

        $afterCount = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $whId)
            ->count();

        return $afterCount > $beforeCount;
    }
}
