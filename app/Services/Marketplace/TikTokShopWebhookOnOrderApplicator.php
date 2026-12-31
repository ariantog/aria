<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use App\Services\WarehouseOnOrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Increment warehouse_item.on_order on TikTok paid / awaiting-shipment webhooks only.
 */
class TikTokShopWebhookOnOrderApplicator
{
    public function __construct(
        private MarketplaceOnOrderReserveEligibility $reserveEligibility,
        private MarketplaceWebhookShopWarehouseResolver $shopWarehouseResolver,
        private TikTokOrderLineSummary $lineSummary,
        private WarehouseOnOrderService $warehouseOnOrder,
        private TikTokShopOpenApiService $openApi,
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
     * @param  array<string, mixed>  $payload
     */
    public function applyFromWebhook(array $payload): void
    {
        if (! $this->enabled() || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $orderRef = isset($data['order_id']) ? trim((string) $data['order_id']) : '';
        $orderStatus = isset($data['order_status']) ? (string) $data['order_status'] : null;

        if ($orderRef === '') {
            return;
        }

        if ($this->maybeReleaseTerminalCancel(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef, $orderStatus)) {
            return;
        }

        $channelOrder = $this->channelOrderForEligibility($orderRef, $orderStatus);
        if (! $this->reserveEligibility->shouldReserve($channelOrder, $payload)) {
            return;
        }

        $shopRef = isset($payload['shop_id']) ? trim((string) $payload['shop_id']) : '';

        $lines = $this->lineSummary->fromWebhookPayload($payload);
        if ($lines === []) {
            return;
        }

        $warehouseId = $this->shopWarehouseResolver->resolveAriaWarehouseId($shopRef, $payload);
        if ($warehouseId <= 0) {
            return;
        }

        // Reservation and listing sync both use the order's own (locked) gudang, not the payload's.
        $warehouseId = app(MarketplaceOnOrderReservationWarehouseMove::class)
            ->reserveWarehouseId(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef, $warehouseId);

        $newReservedItemIds = $this->applyLines(
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            $orderRef,
            $warehouseId,
            $lines,
        );

        if ($newReservedItemIds !== []) {
            $this->runCrossChannelListingSync($shopRef, $warehouseId, $newReservedItemIds, $orderRef);
        }
    }

    /**
     * Reserve after channel-order detail enrich (aria gudang hydrated).
     *
     * @param  array<string, mixed>|null  $orderDetailResponse  TikTok Get Order Detail body
     */
    public function applyFromEnrichedChannelOrder(
        string $orderRef,
        ?string $orderStatus,
        ?string $shopRef,
        int $preferredWarehouseId,
        ?array $orderDetailResponse = null,
    ): void {
        if (! $this->enabled() || ! $this->warehouseOnOrder->columnAvailable()) {
            return;
        }

        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return;
        }

        if ($this->maybeReleaseTerminalCancel(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef, $orderStatus)) {
            return;
        }

        $channelOrder = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->first();
        if ($channelOrder === null) {
            $channelOrder = new MarketplaceChannelOrder([
                'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                'order_ref' => $orderRef,
                'order_status' => $orderStatus,
                'commerce_platform' => null,
                'aria_warehouse_id' => $preferredWarehouseId > 0 ? $preferredWarehouseId : null,
            ]);
        }
        $detailPayload = is_array($orderDetailResponse) ? $orderDetailResponse : null;
        if (! $this->reserveEligibility->shouldReserve($channelOrder, $detailPayload)) {
            return;
        }

        $lines = [];
        if ($orderDetailResponse !== null) {
            $lines = $this->lineSummary->fromOrderDetailResponse($orderDetailResponse);
        }

        if ($lines === []) {
            $detail = $this->openApi->getOrderDetail(
                $orderRef,
                null,
                filled($shopRef) ? $shopRef : null,
                $preferredWarehouseId > 0 ? $preferredWarehouseId : null,
            );
            $lines = $this->lineSummary->fromOrderDetailResponse($detail);
        }

        if ($lines === []) {
            return;
        }

        $warehouseId = $preferredWarehouseId > 0
            ? $preferredWarehouseId
            : $this->shopWarehouseResolver->resolveAriaWarehouseId($shopRef, $orderDetailResponse);

        if ($warehouseId <= 0) {
            return;
        }

        // Reservation and listing sync both use the order's own (locked) gudang, not the payload's.
        $warehouseId = app(MarketplaceOnOrderReservationWarehouseMove::class)
            ->reserveWarehouseId(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef, $warehouseId);

        $newReservedItemIds = $this->applyLines(
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            $orderRef,
            $warehouseId,
            $lines,
        );

        if ($newReservedItemIds !== []) {
            $this->runCrossChannelListingSync($shopRef, $warehouseId, $newReservedItemIds, $orderRef);
        }
    }

    /**
     * @param  list<int>  $itemIds
     */
    private function runCrossChannelListingSync(
        ?string $shopRef,
        int $warehouseId,
        array $itemIds,
        string $orderRef,
    ): void {
        try {
            $this->crossChannelListingSync->pushAfterReserve(
                MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                filled($shopRef) ? $shopRef : null,
                $warehouseId,
                $itemIds,
                $orderRef,
            );
        } catch (Throwable $e) {
            Log::warning('on_order cross-channel listing sync failed', [
                'order_ref' => $orderRef,
                'shop_ref' => $shopRef,
                'message' => $e->getMessage(),
            ]);
        }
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

    private function channelOrderForEligibility(string $orderRef, ?string $fallbackStatus): MarketplaceChannelOrder
    {
        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order !== null) {
            return $order;
        }

        return new MarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'order_ref' => $orderRef,
            'order_status' => $fallbackStatus,
        ]);
    }

    /**
     * @param  list<array{sku: string, qty: float}>  $lines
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
}
