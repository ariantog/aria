<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Omnichannel;
use App\Models\User;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only stock truth + maintainer on_order context for channel order detail (native post).
 */
class OmnichannelOrderStockPostPresenter
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private OmnichannelSettingStore $settings,
        private OmnichannelShippedOrderPoster $poster,
        private OmnichannelOrderPostFixActions $fixActions,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelMarkOrderFinishedService $markFinishedService,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private OmnichannelOnOrderReconcileService $onOrderReconcile,
        private OmnichannelOnOrderStaleReservationRelease $staleReservationRelease,
    ) {}

    /**
     * @return array{
     *     show: bool,
     *     post_sell_block_reason: ?string,
     *     post_sell_waiting: bool,
     *     warehouse: array{id: int, name: ?string},
     *     lines: list<array<string, mixed>>,
     *     listing_buffer: int,
     *     order_fix_actions: list<array{id: string, label: string, url: string, style: string, description?: string}>,
     *     can_mark_finished: bool,
     *     finish_mode: string|null,
     *     mark_finished_url: ?string,
     *     ops_manually_finished_at: ?string,
     *     ops_manually_finished_note: ?string,
     *     reconcile_ready: bool,
     *     can_on_order_ops: bool,
     *     tools_on_order_url: ?string,
     *     release_stale_reservations_url: ?string,
     *     can_release_stale_reservations: bool,
     *     order_has_stale_reservations: bool,
     * }
     */
    public function forOrder(MarketplaceChannelOrder $order, string $urlChannel, ?User $viewer = null): array
    {
        $empty = [
            'show' => false,
            'post_sell_block_reason' => null,
            'post_sell_waiting' => false,
            'warehouse' => ['id' => 0, 'name' => null],
            'lines' => [],
            'listing_buffer' => 0,
            'order_fix_actions' => [],
            'can_mark_finished' => false,
            'finish_mode' => null,
            'mark_finished_url' => null,
            'ops_manually_finished_at' => null,
            'ops_manually_finished_note' => null,
            'reconcile_ready' => false,
            'can_on_order_ops' => false,
            'tools_on_order_url' => null,
            'release_stale_reservations_url' => null,
            'can_release_stale_reservations' => false,
            'order_has_stale_reservations' => false,
        ];

        if (! $this->shouldShow($order)) {
            return $empty;
        }

        $warehouseId = $this->flexiSellWarehouseResolver->resolveSellWarehouseId($order);
        $warehouseName = null;
        $warehouseUrl = null;
        if ($warehouseId > 0) {
            $warehouse = Addrbook::query()->find($warehouseId);
            $warehouseName = $warehouse?->name;
            $warehouseUrl = $warehouse?->transactionsUrl();
        }

        $blockReason = $this->resolvePostSellBlockReason($order);

        $rawLines = $this->lineResolver->linesForOrder($order, allowLiveMarketplaceApi: true);
        $listingBuffer = $this->settings->getInt(OmnichannelSettingStore::KEY_SHOPEE_LOW_STOCK_THRESHOLD, 0);

        $lines = [];
        $channel = (string) $order->channel;
        $orderRef = (string) $order->order_ref;

        $shopRef = (string) ($order->shop_ref ?? '');

        $urlChannelLower = strtolower($urlChannel);

        $reconcileReady = $this->onOrderReconcile->ready();
        $canOnOrderOps = $this->viewerCanOnOrderOps($viewer);
        $orderPosted = $this->sellPostGuard->nativeAlreadyPosted($order);
        $orderHasStaleReservations = $this->staleReservationRelease->orderHasStaleReservations($order);

        foreach ($rawLines as $index => $rawLine) {
            $lines[] = $this->buildLineRow(
                $order,
                $channel,
                $orderRef,
                $shopRef,
                $warehouseId,
                $warehouseName,
                $rawLine,
                $index,
                $listingBuffer,
                $urlChannelLower,
                $reconcileReady,
                $canOnOrderOps,
                $orderPosted,
            );
        }

        $urlChannel = $urlChannelLower;
        $canMarkFinished = $this->markFinishedService->canMarkFinished($order);
        $opsFinishedAt = $order->ops_manually_finished_at;
        $opsFinishedAtIso = $opsFinishedAt !== null ? $opsFinishedAt->toIso8601String() : null;

        return [
            'show' => true,
            'post_sell_block_reason' => $blockReason,
            'post_sell_waiting' => OmnichannelPostSellEligibility::flexiSaleIsWaiting($blockReason),
            'warehouse' => [
                'id' => $warehouseId,
                'name' => $warehouseName !== null ? (string) $warehouseName : null,
                'url' => $warehouseUrl,
            ],
            'lines' => $lines,
            'listing_buffer' => $listingBuffer,
            'order_fix_actions' => $this->fixActions->forOrder($order, $blockReason, $lines, $viewer),
            'can_mark_finished' => $canMarkFinished,
            'finish_mode' => $canMarkFinished ? $this->markFinishedService->finishMode($order) : null,
            'mark_finished_url' => route('omnichannel.orders.mark-finished', [
                'channel' => $urlChannel,
                'orderRef' => (string) $order->order_ref,
            ]),
            'ops_manually_finished_at' => $opsFinishedAtIso,
            'ops_manually_finished_note' => filled($order->ops_manually_finished_note ?? null)
                ? (string) $order->ops_manually_finished_note
                : null,
            'reconcile_ready' => $reconcileReady,
            'can_on_order_ops' => $canOnOrderOps,
            'tools_on_order_url' => Omnichannel::userCanTools($viewer)
                ? route('omnichannel.tools.index', array_filter([
                    'warehouse_id' => $warehouseId > 0 ? $warehouseId : null,
                ]))
                : null,
            'release_stale_reservations_url' => route('omnichannel.orders.release-stale-on-order-reservations', [
                'channel' => $urlChannel,
                'orderRef' => (string) $order->order_ref,
            ]),
            'can_release_stale_reservations' => $canOnOrderOps && $orderHasStaleReservations,
            'order_has_stale_reservations' => $orderHasStaleReservations,
        ];
    }

    public function shouldShow(MarketplaceChannelOrder $order): bool
    {
        if (! $this->eligibility->masterEnabled()) {
            return false;
        }
        if (! $this->eligibility->passesChannelAllowlist($order)) {
            return false;
        }
        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return false;
        }
        if ($this->eligibility->alreadyPosted($order) && ! $this->hasVisiblePostSellErrorState($order)) {
            if (! $this->staleReservationRelease->orderHasStaleReservations($order)
                && ! $this->orderHasOnOrderDriftForAnyLine($order)) {
                return false;
            }
        }

        if ($this->eligibility->orderIsCancelled($order)) {
            return ! $this->sellPostGuard->nativeAlreadyPosted($order)
                || $this->hasVisiblePostSellErrorState($order)
                || $this->staleReservationRelease->orderHasStaleReservations($order)
                || $this->orderHasOnOrderDriftForAnyLine($order);
        }

        return true;
    }

    private function resolvePostSellBlockReason(MarketplaceChannelOrder $order): ?string
    {
        $diagnose = $this->poster->diagnosePrimarySkipReason($order);
        $liveReason = $diagnose !== '(would post)' ? $diagnose : null;

        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
            $raw = trim((string) ($order->post_sell_block_reason ?? ''));
            if ($raw !== '') {
                if ($liveReason === null && $this->persistedLinkBlockLooksStale($raw)) {
                    return null;
                }
                if ($liveReason === null && $this->persistedDuplicateSellBlockLooksStale($order, $raw)) {
                    return null;
                }

                if ($liveReason !== null) {
                    return $liveReason;
                }

                return $raw;
            }
        }

        return $liveReason;
    }

    private function persistedLinkBlockLooksStale(string $persistedReason): bool
    {
        return str_contains($persistedReason, 'SKU belum terhubung Shopee')
            || str_contains($persistedReason, 'Item tidak ditemukan untuk tiktok_shop_sku_id')
            || str_contains($persistedReason, 'belum terhubung TikTok');
    }

    private function persistedDuplicateSellBlockLooksStale(MarketplaceChannelOrder $order, string $persistedReason): bool
    {
        if (! str_contains($persistedReason, 'Transaction sudah ada')) {
            return false;
        }

        return ! $this->sellPostGuard->nativeAlreadyPosted($order);
    }

    private function hasVisiblePostSellErrorState(MarketplaceChannelOrder $order): bool
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_error')
            && (bool) ($order->post_sell_kpi_error ?? false)) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
            return trim((string) ($order->post_sell_block_reason ?? '')) !== '';
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $rawLine
     * @return array<string, mixed>
     */
    private function buildLineRow(
        MarketplaceChannelOrder $order,
        string $channel,
        string $orderRef,
        string $shopRef,
        int $warehouseId,
        ?string $warehouseName,
        array $rawLine,
        int $index,
        int $listingBuffer,
        string $urlChannel,
        bool $reconcileReady,
        bool $canOnOrderOps,
        bool $orderPosted,
    ): array {
        $qtyNeeded = (float) ($rawLine['qty'] ?? 0);
        $marketplaceLineId = $this->marketplaceLineId($channel, $rawLine);

        $match = $this->itemMatcher->match($channel, [$rawLine], $shopRef);
        $matchError = $match['error'];
        $item = null;
        $itemId = 0;
        $itemCode = null;
        $physical = null;
        $onOrder = null;
        $reservationQty = null;
        $sellableListing = null;
        $physicalShort = false;
        $itemLinksUrl = null;

        if ($matchError === null && $match['items'] !== []) {
            $matched = $match['items'][0];
            $itemId = (int) $matched['itemId'];
            $itemCode = (string) $matched['code'];
            $item = Item::query()->find($itemId);

            $wi = WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->first();

            $physical = $wi ? (float) $wi->quantity : 0.0;
            $onOrder = $wi ? (float) $wi->on_order : 0.0;
            $reservationQty = $this->reservationSum($channel, $orderRef, $warehouseId, $itemId);
            $mover = app(MarketplaceOnOrderQtyMover::class);
            $sellableListing = max(0.0, $physical - $mover->unmovedOnOrder($warehouseId, $itemId, $onOrder) - $listingBuffer);
            // Units this order's reservation already took out of quantity still count for its own SELL.
            $physicalShort = $qtyNeeded > $physical + $mover->movedForOrder($channel, $orderRef, $warehouseId, $itemId);
        } elseif ($matchError !== null) {
            $sku = strtoupper(trim((string) ($rawLine['sku'] ?? '')));
            $itemLinksUrl = $this->fixActions->marketplaceItemLinkUrl(
                $channel,
                $warehouseId,
                null,
                $sku !== '' ? $sku : null,
            );
        }

        $lineFixActions = $this->fixActions->forLine(
            $channel,
            $warehouseId,
            $rawLine,
            $matchError,
            $item,
            $physicalShort,
        );

        $marketplaceSku = strtoupper(trim((string) ($rawLine['sku'] ?? '')));
        $itemCodeUrl = null;
        if ($item !== null) {
            $itemCodeUrl = $item->showUrl();
        } elseif ($itemCode !== null && $itemCode !== '') {
            $itemCodeUrl = Item::catalogIndexSearchUrlForCode($itemCode);
        } elseif ($marketplaceSku !== '') {
            $itemCodeUrl = Item::catalogIndexSearchUrlForCode($marketplaceSku, null, true);
        }

        $onOrderActions = $this->onOrderLineActions(
            $order,
            $urlChannel,
            $warehouseId,
            $itemId,
            $onOrder,
            $reservationQty,
            $reconcileReady,
            $canOnOrderOps,
            $orderPosted,
        );

        return [
            'line_index' => $index,
            'marketplace_line_id' => $marketplaceLineId,
            'marketplace_sku' => $marketplaceSku,
            'item_id' => $itemId > 0 ? $itemId : null,
            'item_code' => $itemCode,
            'item_code_url' => $itemCodeUrl,
            'item_name' => $item?->name,
            'warehouse_id' => $warehouseId,
            'warehouse_name' => $warehouseName,
            'qty_needed' => $qtyNeeded,
            'physical_qty' => $physical,
            'on_order' => $onOrder,
            'reservation_qty' => $reservationQty,
            'sellable_listing_hint' => $sellableListing,
            'listing_buffer' => $listingBuffer,
            'physical_short_for_native_post' => $physicalShort,
            'match_error' => $matchError,
            'fix_actions' => $lineFixActions,
            'item_links_url' => $itemLinksUrl,
            'shopee_item_id' => isset($rawLine['shopee_item_id']) ? (int) $rawLine['shopee_item_id'] : null,
            'shopee_model_id' => isset($rawLine['shopee_model_id']) ? (int) $rawLine['shopee_model_id'] : null,
            'jubelio_stock_check_url' => $itemId > 0
                ? route('jubelio.stock.cek', ['item_id' => $itemId])
                : null,
            'sell_create_url' => route('transactions.create', ['type' => 'sell']),
            'on_order_actions' => $onOrderActions,
        ];
    }

    private function orderHasOnOrderDriftForAnyLine(MarketplaceChannelOrder $order): bool
    {
        if (! $this->onOrderReconcile->ready()) {
            return false;
        }

        $warehouseId = $this->flexiSellWarehouseResolver->resolveSellWarehouseId($order);
        if ($warehouseId <= 0) {
            return false;
        }

        $rawLines = $this->lineResolver->persistedLinesForOrder($order);
        if ($rawLines === []) {
            return false;
        }

        $shopRef = (string) ($order->shop_ref ?? '');
        $channel = (string) $order->channel;

        foreach ($rawLines as $rawLine) {
            $match = $this->itemMatcher->match($channel, [$rawLine], $shopRef);
            if ($match['error'] !== null || $match['items'] === []) {
                continue;
            }

            $itemId = (int) $match['items'][0]['itemId'];
            if ($itemId <= 0) {
                continue;
            }

            if ($this->onOrderReconcile->buildDriftRows($warehouseId, $itemId, 1)->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function onOrderLineActions(
        MarketplaceChannelOrder $order,
        string $urlChannel,
        int $warehouseId,
        int $itemId,
        ?float $onOrder,
        ?float $reservationQty,
        bool $reconcileReady,
        bool $canOnOrderOps,
        bool $orderPosted,
    ): array {
        $empty = [
            'show' => false,
            'global_drift' => false,
            'stale_order_reservation' => false,
            'can_reconcile_sku' => false,
            'reconcile_requires_force' => false,
            'reconcile_one_click' => false,
            'reconcile_url' => null,
            'tools_url' => null,
            'target_on_order' => null,
            'delta_on_order' => null,
        ];

        if ($itemId <= 0 || $warehouseId <= 0 || ! $canOnOrderOps) {
            return $empty;
        }

        $globalDrift = false;
        $requiresForce = false;
        $oneClick = false;
        $target = null;
        $delta = null;

        if ($reconcileReady) {
            $driftRows = $this->onOrderReconcile->buildDriftRows($warehouseId, $itemId, 1);
            if ($driftRows->isNotEmpty()) {
                $row = $driftRows->first();
                $globalDrift = true;
                $requiresForce = (bool) $row->requires_force;
                $oneClick = ! $requiresForce;
                $target = (float) $row->target_on_order;
                $delta = (float) $row->delta;
            }
        }

        $staleOrderReservation = $orderPosted
            && $reservationQty !== null
            && $reservationQty > OmnichannelOnOrderJubelioAuditService::QTY_EPSILON;

        $show = $globalDrift || $staleOrderReservation;

        if (! $show) {
            return $empty;
        }

        $toolsQuery = [
            'warehouse_id' => $warehouseId,
            'item_id' => $itemId,
        ];

        return [
            'show' => true,
            'global_drift' => $globalDrift,
            'stale_order_reservation' => $staleOrderReservation,
            'can_reconcile_sku' => $reconcileReady && $globalDrift,
            'reconcile_requires_force' => $requiresForce,
            'reconcile_one_click' => $oneClick,
            'reconcile_url' => route('omnichannel.orders.reconcile-on-order-line', [
                'channel' => strtolower($urlChannel),
                'orderRef' => (string) $order->order_ref,
            ]),
            'tools_url' => route('omnichannel.tools.index', $toolsQuery),
            'target_on_order' => $target,
            'delta_on_order' => $delta,
            'warehouse_id' => $warehouseId,
            'item_id' => $itemId,
        ];
    }

    private function viewerCanOnOrderOps(?User $viewer): bool
    {
        return Omnichannel::userCanOrders($viewer) || Omnichannel::userCanTools($viewer);
    }

    /**
     * @param  array<string, mixed>  $rawLine
     */
    private function marketplaceLineId(string $channel, array $rawLine): string
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $modelId = (int) ($rawLine['shopee_model_id'] ?? 0);
            $itemId = (int) ($rawLine['shopee_item_id'] ?? 0);
            if ($modelId > 0) {
                return $itemId > 0 ? "{$itemId}/{$modelId}" : (string) $modelId;
            }
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $skuId = trim((string) ($rawLine['tiktok_shop_sku_id'] ?? ''));
            if ($skuId !== '') {
                return $skuId;
            }
            $productId = trim((string) ($rawLine['tiktok_shop_product_id'] ?? ''));
            if ($productId !== '') {
                return $productId;
            }
        }

        $sku = trim((string) ($rawLine['sku'] ?? ''));

        return $sku !== '' ? $sku : '—';
    }

    private function reservationSum(string $channel, string $orderRef, int $warehouseId, int $itemId): ?float
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return null;
        }

        $sum = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->sum('qty');

        return (float) $sum;
    }
}
