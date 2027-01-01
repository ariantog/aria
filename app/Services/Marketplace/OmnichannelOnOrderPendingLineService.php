<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use Illuminate\Support\Facades\Schema;

/**
 * Capture unlinked marketplace order lines for later on_order reserve after item link.
 */
class OmnichannelOnOrderPendingLineService
{
    public function __construct(
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelOnOrderReserveCrossChannelHook $crossChannelHook,
    ) {}

    public function tableReady(): bool
    {
        return Schema::hasTable('marketplace_on_order_pending_lines');
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public function queueUnlinkedLine(string $channel, string $orderRef, int $ariaWarehouseId, array $line): void
    {
        if (! $this->tableReady() || $ariaWarehouseId <= 0) {
            return;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($orderRef === '' || ! $this->lineQualifiesForQueue($channel, $line)) {
            return;
        }

        $qty = (float) ($line['qty'] ?? 0);
        if ($qty <= 0) {
            return;
        }

        $identity = $this->normalizeLineIdentity($channel, $line);
        $existing = MarketplaceOnOrderPendingLine::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('aria_warehouse_id', $ariaWarehouseId)
            ->where('shopee_item_id', $identity['shopee_item_id'])
            ->where('shopee_model_id', $identity['shopee_model_id'])
            ->where('tiktok_shop_product_id', $identity['tiktok_shop_product_id'])
            ->where('tiktok_shop_sku_id', $identity['tiktok_shop_sku_id'])
            ->where('seller_sku', $identity['seller_sku'])
            ->whereNull('resolved_at')
            ->first();

        if ($existing !== null) {
            if ((float) $existing->qty !== $qty) {
                $existing->qty = $qty;
                $existing->save();
            }

            $this->workflowResolver->refreshByOrderRef($channel, $orderRef);

            return;
        }

        MarketplaceOnOrderPendingLine::query()->create(array_merge($identity, [
            'channel' => $channel,
            'order_ref' => $orderRef,
            'aria_warehouse_id' => $ariaWarehouseId,
            'qty' => $qty,
        ]));

        $this->workflowResolver->refreshByOrderRef($channel, $orderRef);
    }

    /**
     * @param  list<string>  $changedKeys
     */
    public function resolveForLinkedItem(Item $item, array $changedKeys): int
    {
        if (! $this->canResolve() || $changedKeys === []) {
            return 0;
        }

        $rows = $this->openPendingRowsForItem($item, $changedKeys);
        if ($rows === []) {
            return 0;
        }

        $resolved = 0;
        foreach ($rows as $pending) {
            if ($this->resolveOnePendingRow($pending, $item)) {
                $resolved++;
            }
        }

        return $resolved;
    }

    public function countOpenForOrder(string $channel, string $orderRef): int
    {
        if (! $this->tableReady()) {
            return 0;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return 0;
        }

        return (int) MarketplaceOnOrderPendingLine::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->whereNull('resolved_at')
            ->count();
    }

    private function canResolve(): bool
    {
        if (! $this->tableReady() || ! Schema::hasTable('marketplace_on_order_reservations')) {
            return false;
        }

        $shopee = app(ShopeePushWebhookOnOrderApplicator::class);
        $tiktok = app(TikTokShopWebhookOnOrderApplicator::class);

        return $shopee->enabled() || $tiktok->enabled();
    }

    /**
     * @param  list<string>  $changedKeys
     * @return list<MarketplaceOnOrderPendingLine>
     */
    private function openPendingRowsForItem(Item $item, array $changedKeys): array
    {
        $rows = [];

        $shopeeKeys = array_intersect($changedKeys, ['shopee_item_id', 'shopee_model_id']);
        if ($shopeeKeys !== []) {
            foreach ($this->marketplaceLinkResolver->shopeePairsForItem($item) as $pair) {
                $found = MarketplaceOnOrderPendingLine::query()
                    ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                    ->where('shopee_item_id', $pair['shopee_item_id'])
                    ->where('shopee_model_id', $pair['shopee_model_id'])
                    ->whereNull('resolved_at')
                    ->orderBy('id')
                    ->get();
                foreach ($found as $row) {
                    $rows[$row->id] = $row;
                }
            }

            foreach ($this->openShopeeRowsWithoutModelFor($item) as $row) {
                $rows[$row->id] = $row;
            }
        }

        $tiktokKeys = array_intersect($changedKeys, ['tiktok_shop_product_id', 'tiktok_shop_sku_id']);
        if ($tiktokKeys !== []) {
            foreach ($this->marketplaceLinkResolver->tiktokPairsForItem($item) as $pair) {
                $found = MarketplaceOnOrderPendingLine::query()
                    ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                    ->where('tiktok_shop_product_id', $pair['tiktok_shop_product_id'])
                    ->where('tiktok_shop_sku_id', $pair['tiktok_shop_sku_id'])
                    ->whereNull('resolved_at')
                    ->orderBy('id')
                    ->get();
                foreach ($found as $row) {
                    $rows[$row->id] = $row;
                }
            }
        }

        return array_values($rows);
    }

    /**
     * Pending rows of a Shopee listing without variants (model id 0) that now resolve to this item. The
     * item may be linked by product id only, or by a model id while the order line carried none, so the
     * resolver decides, the same one the reserve step uses.
     *
     * @return list<MarketplaceOnOrderPendingLine>
     */
    private function openShopeeRowsWithoutModelFor(Item $item): array
    {
        $shopeeItemIds = [];
        if ((int) ($item->shopee_item_id ?? 0) > 0) {
            $shopeeItemIds[] = (int) $item->shopee_item_id;
        }
        if ($this->marketplaceLinkResolver->tableReady()) {
            $linked = ItemMarketplaceLink::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('item_id', (int) $item->id)
                ->where('shopee_item_id', '>', 0)
                ->pluck('shopee_item_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $shopeeItemIds = array_merge($shopeeItemIds, $linked);
        }

        $rows = [];
        foreach (array_values(array_unique($shopeeItemIds)) as $shopeeItemId) {
            $found = MarketplaceOnOrderPendingLine::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('shopee_item_id', $shopeeItemId)
                ->where('shopee_model_id', 0)
                ->whereNull('resolved_at')
                ->orderBy('id')
                ->get();
            if ($found->isEmpty()) {
                continue;
            }

            $resolved = $this->marketplaceLinkResolver->resolveItemForLine(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                ['shopee_item_id' => $shopeeItemId, 'shopee_model_id' => 0],
            );
            if ($resolved === null || (int) $resolved->id !== (int) $item->id) {
                continue;
            }

            foreach ($found as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private function resolveOnePendingRow(MarketplaceOnOrderPendingLine $pending, Item $item): bool
    {
        $channel = strtolower((string) $pending->channel);
        $orderRef = (string) $pending->order_ref;
        $warehouseId = (int) $pending->aria_warehouse_id;

        if ($pending->resolved_at !== null || $warehouseId <= 0 || $orderRef === '') {
            return false;
        }

        $channelOrder = null;
        if (Schema::hasTable('marketplace_channel_orders')) {
            $channelOrder = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->first();
        }

        if ($channelOrder !== null && $this->orderClosedForOnOrderReserve($channelOrder)) {
            $this->markResolved($pending, (int) $item->id);

            return true;
        }

        if ($this->reservationAlreadyExists($channel, $orderRef, $warehouseId, (int) $item->id)) {
            $this->markResolved($pending, (int) $item->id);

            return true;
        }

        if ($channelOrder === null) {
            return false;
        }

        if (! $this->reserveEligibility->shouldReserve($channelOrder)) {
            $this->markResolved($pending, (int) $item->id);

            return true;
        }

        $line = $this->lineArrayFromPending($pending);
        $newItemIds = [];
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $newItemIds = app(ShopeePushWebhookOnOrderApplicator::class)->applyLines(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                $orderRef,
                $warehouseId,
                [$line],
            );
        } elseif ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $newItemIds = app(TikTokShopWebhookOnOrderApplicator::class)->applyLines(
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                $orderRef,
                $warehouseId,
                [$line],
            );
        } else {
            return false;
        }

        $this->crossChannelHook->afterNewReservations($channel, $orderRef, $warehouseId, $newItemIds);

        $this->markResolved($pending, (int) $item->id);

        return true;
    }

    private function reservationAlreadyExists(string $channel, string $orderRef, int $warehouseId, int $itemId): bool
    {
        if (! Schema::hasTable('marketplace_on_order_reservations') || $itemId <= 0) {
            return false;
        }

        return MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->exists();
    }

    private function orderClosedForOnOrderReserve(MarketplaceChannelOrder $order): bool
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')
            && (int) ($order->posted_transaction_id ?? 0) > 0) {
            return true;
        }

        return $order->awb_printed_at !== null;
    }

    private function markResolved(MarketplaceOnOrderPendingLine $pending, int $itemId): void
    {
        $pending->item_id = $itemId > 0 ? $itemId : null;
        $pending->resolved_at = now();
        $pending->save();

        $this->workflowResolver->refreshByOrderRef(
            (string) $pending->channel,
            (string) $pending->order_ref,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function lineArrayFromPending(MarketplaceOnOrderPendingLine $pending): array
    {
        $line = [
            'sku' => (string) $pending->seller_sku,
            'qty' => (float) $pending->qty,
        ];
        if ((int) $pending->shopee_item_id > 0) {
            $line['shopee_item_id'] = (int) $pending->shopee_item_id;
        }
        if ((int) $pending->shopee_model_id > 0) {
            $line['shopee_model_id'] = (int) $pending->shopee_model_id;
        }
        if (trim((string) $pending->tiktok_shop_product_id) !== '') {
            $line['tiktok_shop_product_id'] = (string) $pending->tiktok_shop_product_id;
        }
        if (trim((string) $pending->tiktok_shop_sku_id) !== '') {
            $line['tiktok_shop_sku_id'] = (string) $pending->tiktok_shop_sku_id;
        }

        return $line;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function lineQualifiesForQueue(string $channel, array $line): bool
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            // A listing without variants has no model id; its product id is enough to find it again.
            return isset($line['shopee_item_id']) && (int) $line['shopee_item_id'] > 0;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
            $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));

            return $productId !== '' && $skuId !== '';
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{
     *     shopee_item_id: int,
     *     shopee_model_id: int,
     *     tiktok_shop_product_id: string,
     *     tiktok_shop_sku_id: string,
     *     seller_sku: string,
     * }
     */
    private function normalizeLineIdentity(string $channel, array $line): array
    {
        $sellerSku = strtoupper(trim((string) ($line['sku'] ?? '')));

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return [
                'shopee_item_id' => isset($line['shopee_item_id']) ? (int) $line['shopee_item_id'] : 0,
                'shopee_model_id' => isset($line['shopee_model_id']) ? (int) $line['shopee_model_id'] : 0,
                'tiktok_shop_product_id' => '',
                'tiktok_shop_sku_id' => '',
                'seller_sku' => $sellerSku,
            ];
        }

        return [
            'shopee_item_id' => 0,
            'shopee_model_id' => 0,
            'tiktok_shop_product_id' => trim((string) ($line['tiktok_shop_product_id'] ?? '')),
            'tiktok_shop_sku_id' => trim((string) ($line['tiktok_shop_sku_id'] ?? '')),
            'seller_sku' => $sellerSku,
        ];
    }
}
