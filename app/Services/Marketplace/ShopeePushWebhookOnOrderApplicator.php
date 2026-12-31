<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Services\WarehouseOnOrderService;
use App\Support\ShopeeTestPushDetector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Increment warehouse_item.on_order when Shopee ops must pack / print AWB (no Jubelio placeholder).
 */
class ShopeePushWebhookOnOrderApplicator
{
    public function __construct(
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private ShopeeSyncWarehouseResolver $shopeeSyncWarehouseResolver,
        private ShopeeOrderLineSummary $lineSummary,
        private WarehouseOnOrderService $warehouseOnOrder,
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private OmnichannelOnOrderPendingLineService $pendingLines,
        private OmnichannelOnOrderCrossChannelListingSync $crossChannelListingSync,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
        private MarketplaceOnOrderCancelRelease $cancelRelease,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('marketplace.on_order.enabled', true);
    }

    /**
     * @param  array<string, mixed>  $fullPayload  Whole Shopee push envelope (code, shop_id, data, …)
     */
    public function applyFromPush(array $fullPayload): void
    {
        if (! $this->enabled() || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        $pushCode = isset($fullPayload['code']) ? (int) $fullPayload['code'] : 0;
        if ($pushCode !== 3) {
            return;
        }

        $shopId = isset($fullPayload['shop_id']) ? (int) $fullPayload['shop_id'] : null;

        $pushData = is_array($fullPayload['data'] ?? null) ? $fullPayload['data'] : [];
        $orderRef = $this->resolveOrderSn($pushData);
        $orderStatus = isset($pushData['status']) ? (string) $pushData['status'] : null;

        if ($orderRef === ''
            || ShopeeTestPushDetector::isTestPush($orderRef, $pushData, $fullPayload)) {
            return;
        }

        if ($this->maybeReleaseTerminalCancel(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $orderRef, $orderStatus)) {
            return;
        }

        $channelOrder = $this->channelOrderForEligibility($orderRef, $orderStatus);
        if (! $this->reserveEligibility->shouldReserve($channelOrder, $fullPayload)) {
            return;
        }

        $this->applyFromShopeeContext($shopId, $orderRef, $orderStatus, $pushData);
    }

    /**
     * After detail enrich when push omitted item_list but aria gudang is known.
     *
     * @param  array<string, mixed>|null  $orderDetailRow  get_order_detail order_list[0]
     */
    public function applyFromEnrichedChannelOrder(
        ?int $shopId,
        string $orderRef,
        ?string $orderStatus,
        ?array $orderDetailRow = null,
        int $preferredWarehouseId = 0,
    ): void {
        $this->applyFromShopeeContext(
            $shopId,
            $orderRef,
            $orderStatus,
            [],
            $orderDetailRow,
            $preferredWarehouseId,
        );
    }

    /**
     * @param  array<string, mixed>  $pushData
     * @param  array<string, mixed>|null  $orderDetailRow
     */
    public function applyFromShopeeContext(
        ?int $shopId,
        string $orderRef,
        ?string $orderStatus,
        array $pushData = [],
        ?array $orderDetailRow = null,
        int $preferredWarehouseId = 0,
    ): void {
        if (! $this->enabled() || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        if ($orderRef === ''
            || ShopeeTestPushDetector::isTestPush($orderRef, $pushData, $pushData)) {
            return;
        }

        if ($this->maybeReleaseTerminalCancel(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $orderRef, $orderStatus)) {
            return;
        }

        $channelOrder = $this->channelOrderForEligibility($orderRef, $orderStatus);
        $eligibilityPayload = $pushData !== []
            ? ['data' => $pushData]
            : (is_array($orderDetailRow) ? $orderDetailRow : null);
        if ($shopId !== null && $shopId > 0 && $this->shopeeInvoicePrefix->isFlexiExportShop($shopId)) {
            return;
        }

        if (! $this->reserveEligibility->shouldReserve($channelOrder, $eligibilityPayload)) {
            return;
        }

        $detailRow = $orderDetailRow;
        $lines = $this->lineSummary->fromOrderRow($detailRow ?? $pushData)['lines'] ?? [];

        if ($lines === []) {
            return;
        }

        $warehouseId = $preferredWarehouseId > 0
            ? $preferredWarehouseId
            : $this->shopeeSyncWarehouseResolver->ariaWarehouseIdFromPickupPayload($shopId, $pushData, $detailRow);

        if ($warehouseId <= 0) {
            return;
        }

        // Reservation and listing sync both use the order's own (locked) gudang, not the payload's.
        $warehouseId = app(MarketplaceOnOrderReservationWarehouseMove::class)
            ->reserveWarehouseId(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $orderRef, $warehouseId);

        $newReservedItemIds = $this->applyLines(
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            $orderRef,
            $warehouseId,
            $lines,
        );

        if ($newReservedItemIds !== []) {
            $this->runCrossChannelListingSync(
                MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                $shopId !== null && $shopId > 0 ? (string) $shopId : null,
                $warehouseId,
                $newReservedItemIds,
                $orderRef,
            );
        }
    }

    /**
     * @param  list<int>  $itemIds
     */
    private function runCrossChannelListingSync(
        string $originChannel,
        ?string $originShopRef,
        int $warehouseId,
        array $itemIds,
        string $orderRef,
    ): void {
        try {
            $this->crossChannelListingSync->pushAfterReserve(
                $originChannel,
                $originShopRef,
                $warehouseId,
                $itemIds,
                $orderRef,
            );
        } catch (Throwable $e) {
            Log::warning('on_order cross-channel listing sync failed', [
                'order_ref' => $orderRef,
                'origin_channel' => $originChannel,
                'origin_shop_ref' => $originShopRef,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<int> Item ids for newly created reservations only
     */
    public function applyLines(string $channel, string $orderRef, int $warehouseId, array $lines): array
    {
        $newItemIds = [];

        if ($warehouseId <= 0 || $lines === [] || ! Schema::hasTable('marketplace_on_order_reservations')) {
            return $newItemIds;
        }

        // Reserve in the order's own (locked) gudang, whatever gudang this payload names.
        $warehouseId = app(MarketplaceOnOrderReservationWarehouseMove::class)
            ->reserveWarehouseId($channel, $orderRef, $warehouseId);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $shopRef = MarketplaceChannelOrder::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->value('shop_ref');
            $flexiShopId = (int) ($shopRef ?? 0);
            if ($flexiShopId > 0 && $this->shopeeInvoicePrefix->isFlexiExportShop($flexiShopId)) {
                return $newItemIds;
            }
        }

        $reducedItemIds = [];

        DB::transaction(function () use ($channel, $orderRef, $warehouseId, $lines, &$newItemIds, &$reducedItemIds): void {
            $pairsToSync = [];
            $incomingQtyByItemId = [];

            foreach ($lines as $line) {
                $qty = (float) ($line['qty'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                $item = $this->itemMatcher->resolveItemForOnOrderReservation($channel, $line);
                if ($item === null) {
                    $this->pendingLines->queueUnlinkedLine($channel, $orderRef, $warehouseId, $line);

                    continue;
                }

                $itemId = (int) $item->id;
                $incomingQtyByItemId[$itemId] = ($incomingQtyByItemId[$itemId] ?? 0.0) + $qty;

                $existing = MarketplaceOnOrderReservation::query()
                    ->where('channel', $channel)
                    ->where('order_ref', $orderRef)
                    ->where('warehouse_id', $warehouseId)
                    ->where('item_id', $itemId)
                    ->first();

                if ($existing !== null) {
                    continue;
                }

                // Order's gudang changed after it was reserved: move that row, never add a second one.
                $movedPairs = app(MarketplaceOnOrderReservationWarehouseMove::class)
                    ->moveFromOtherWarehouse($channel, $orderRef, $warehouseId, $itemId);
                if ($movedPairs !== null) {
                    array_push($pairsToSync, ...$movedPairs);

                    continue;
                }

                MarketplaceOnOrderReservation::query()->create([
                    'channel' => $channel,
                    'order_ref' => $orderRef,
                    'warehouse_id' => $warehouseId,
                    'item_id' => $itemId,
                    'qty' => $qty,
                ]);

                $pairsToSync[] = ['warehouse_id' => $warehouseId, 'item_id' => $itemId];
                $newItemIds[] = $itemId;
            }

            // Partial cancel before handoff (bought 2, item list now says 1): lower the ledger row;
            // the released unit returns to quantity.
            foreach (app(MarketplaceOnOrderPartialCancelReducer::class)->reduceToIncoming(
                $channel,
                $orderRef,
                $warehouseId,
                array_diff_key($incomingQtyByItemId, array_flip($newItemIds)),
            ) as $reducedPair) {
                $pairsToSync[] = $reducedPair;
                $reducedItemIds[] = (int) $reducedPair['item_id'];
            }

            foreach ($pairsToSync as $pair) {
                if ($this->ledgerSync->ready()) {
                    $this->ledgerSync->syncPair($pair['warehouse_id'], $pair['item_id']);
                }
            }
        });

        // Partial cancel gave units back to quantity: set the other shops to the new number too.
        if ($reducedItemIds !== []) {
            app(OmnichannelOnOrderReserveCrossChannelHook::class)
                ->afterReleasedReservations($channel, $orderRef, [$warehouseId => $reducedItemIds]);
        }

        return $newItemIds;
    }

    /**
     * @param  array<string, mixed>  $pushData
     */
    private function channelOrderForEligibility(string $orderRef, ?string $fallbackStatus): MarketplaceChannelOrder
    {
        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order !== null) {
            return $order;
        }

        return new MarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $orderRef,
            'order_status' => $fallbackStatus,
        ]);
    }

    private function maybeReleaseTerminalCancel(string $channel, string $orderRef, ?string $pushStatus): bool
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '' || $pushStatus === null || trim($pushStatus) === '') {
            return false;
        }

        $channel = strtolower(trim($channel));
        $statusKey = strtoupper(trim($pushStatus));
        if (! $this->statusPresenter->isTerminalCancelledStatus($channel, $statusKey)) {
            return false;
        }

        $this->cancelRelease->releaseForOrder($channel, $orderRef);

        return true;
    }

    /**
     * @param  array<string, mixed>  $pushData
     */
    private function resolveOrderSn(array $pushData): string
    {
        if (isset($pushData['ordersn']) && $pushData['ordersn'] !== '') {
            return trim((string) $pushData['ordersn']);
        }

        if (isset($pushData['order_sn']) && $pushData['order_sn'] !== '') {
            return trim((string) $pushData['order_sn']);
        }

        return '';
    }
}
