<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recompute denormalized post-sell KPI flags without a full channel-order save (observers bypassed on raw update).
 */
class OmnichannelPostSellOrderFlagsRefresher
{
    private const MARKETPLACE_LINK_KEYS = [
        'shopee_item_id',
        'shopee_model_id',
        'tiktok_shop_product_id',
        'tiktok_shop_sku_id',
    ];

    public function __construct(
        private MarketplaceChannelOrderPostSellFlags $postSellFlags,
        private OmnichannelPostSellStatsStore $postSellStats,
        private OmnichannelPostSellStatsScope $statsScope,
        private OmnichannelPostSellEligibility $eligibility,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelOnOrderReserveAfterItemLinkService $onOrderReserveAfterItemLink,
        private OmnichannelOnOrderPendingLineService $onOrderPendingLines,
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
    ) {}

    public function refreshOrder(MarketplaceChannelOrder $order): bool
    {
        if (! $this->postSellFlags->columnsReady()) {
            return false;
        }

        if ($this->sellPostGuard->clearStalePostedTransactionId($order)) {
            $order->refresh();
        }

        $before = $order->getAttributes();
        $next = $this->postSellFlags->computeForOrder($order);
        $patch = $this->patchFromComputed($next);

        if (! $this->patchDiffersFromAttributes($before, $patch)) {
            return false;
        }

        MarketplaceChannelOrder::query()->whereKey($order->id)->update($patch);
        $order->refresh();
        $this->postSellStats->recordOrderChange($order, $before);
        // This update fires no model event, and the Returns tab reads these flags (a cancelled order
        // with a SELL has something to bring back).
        app(OmnichannelReturnQueueStatus::class)->refreshOrder($order);

        return true;
    }

    /**
     * @param  list<string>  $changedKeys  subset of {@see self::MARKETPLACE_LINK_KEYS}
     */
    public function refreshOrdersAffectedByItemLinkChange(Item $item, array $changedKeys = []): int
    {
        $keys = $changedKeys === []
            ? self::MARKETPLACE_LINK_KEYS
            : array_values(array_intersect($changedKeys, self::MARKETPLACE_LINK_KEYS));

        if ($keys === []) {
            return 0;
        }

        $this->onOrderPendingLines->resolveForLinkedItem($item, $keys);

        $orderRefs = $this->orderRefsForItemMarketplaceLinks($item, $keys);
        if ($orderRefs !== []) {
            $this->onOrderReserveAfterItemLink->reserveForOrderRefs($orderRefs);
        }

        if (! $this->postSellFlags->columnsReady()) {
            return 0;
        }

        if ($orderRefs === []) {
            return 0;
        }

        return $this->refreshOrdersByRefs($orderRefs);
    }

    public function refreshOrderForShadow(MarketplaceOrderShadow $shadow): int
    {
        if (! $this->postSellFlags->columnsReady()) {
            return 0;
        }

        $orderRef = trim((string) $shadow->external_order_sn);
        if ($orderRef === '') {
            return 0;
        }

        return $this->refreshOrdersByRefs([$orderRef], strtolower((string) $shadow->channel));
    }

    /**
     * Reconcile unposted reservations, pending lines, and order error/post-sell flags after link removal.
     *
     * @param  list<array<string, mixed>>  $removedPairs
     */
    public function refreshOrdersAffectedByRemovedLinks(Item $item, string $channel, array $removedPairs = []): int
    {
        $channel = strtolower(trim($channel));
        if (! in_array($channel, [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return 0;
        }

        $refs = [];
        if (Schema::hasTable('marketplace_on_order_reservations')) {
            $refs = array_merge(
                $refs,
                DB::table('marketplace_on_order_reservations')
                    ->where('channel', $channel)
                    ->where('item_id', (int) $item->id)
                    ->pluck('order_ref')
                    ->map(static fn ($v) => trim((string) $v))
                    ->filter(static fn (string $v) => $v !== '')
                    ->all(),
            );
        }

        foreach ($removedPairs as $pair) {
            if (! is_array($pair)) {
                continue;
            }
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                $shopeeItemId = (int) ($pair['shopee_item_id'] ?? 0);
                $shopeeModelId = (int) ($pair['shopee_model_id'] ?? 0);
                if ($shopeeItemId > 0 && $shopeeModelId > 0) {
                    $refs = array_merge(
                        $refs,
                        $this->shadowOrderRefsForShopeePair($shopeeItemId, $shopeeModelId),
                        $this->pendingLineOrderRefsForShopeePair($shopeeItemId, $shopeeModelId),
                        $this->webhookOrderRefsForShopeePair($shopeeItemId, $shopeeModelId),
                    );
                }
            } else {
                $productId = trim((string) ($pair['tiktok_shop_product_id'] ?? ''));
                $skuId = trim((string) ($pair['tiktok_shop_sku_id'] ?? ''));
                if ($productId !== '' && $skuId !== '') {
                    $refs = array_merge(
                        $refs,
                        $this->shadowOrderRefsForTikTokPair($productId, $skuId),
                        $this->pendingLineOrderRefsForTikTokPair($productId, $skuId),
                        $this->webhookOrderRefsForTikTokPair($productId, $skuId),
                    );
                }
            }
        }

        $refs = array_values(array_unique(array_filter($refs, static fn (string $v) => $v !== '')));
        if ($refs === []) {
            return 0;
        }

        $this->reconcileUnpostedOrdersAfterLinkRemoval($item, $channel, $refs, $removedPairs);

        if (! $this->postSellFlags->columnsReady()) {
            return 0;
        }

        return $this->refreshOrdersByRefs($refs, $channel);
    }

    /**
     * @param  list<string>  $orderRefs
     */
    private function refreshOrdersByRefs(array $orderRefs, ?string $channel = null): int
    {
        $orderRefs = array_values(array_unique(array_filter(array_map(
            static fn ($v) => trim((string) $v),
            $orderRefs,
        ), static fn (string $v) => $v !== '')));

        if ($orderRefs === []) {
            return 0;
        }

        $updated = 0;
        // Recent orders, plus older ones that still have no SELL: those stay candidates for the cron at any
        // age, so a SKU linked today must clear their "SKU belum link" today. Older orders with a SELL are
        // left out: a popular SKU has hundreds of them and nothing about them can change.
        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', $this->eligibility->allowedChannels())
            ->whereIn('order_ref', $orderRefs)
            ->where(function (Builder $scope): void {
                $this->statsScope->constrainRollingWindow($scope);
                $scope->orWhere(function (Builder $noSell): void {
                    $noSell->where('has_sell_invoice', false)
                        ->where(fn (Builder $q) => $q->whereNull('posted_transaction_id')->orWhere('posted_transaction_id', '<=', 0));
                });
            });

        if ($channel !== null && $channel !== '') {
            $query->where('channel', $channel);
        }

        $query->orderBy('id')->chunkById(100, function ($orders) use (&$updated): void {
            /** @var MarketplaceChannelOrder $order */
            foreach ($orders as $order) {
                if ($this->refreshOrder($order)) {
                    $updated++;
                }
            }
        });

        return $updated;
    }

    /**
     * @param  list<string>  $changedKeys
     * @return list<string>
     */
    private function orderRefsForItemMarketplaceLinks(Item $item, array $changedKeys): array
    {
        $refs = [];

        if (Schema::hasTable('marketplace_on_order_reservations')) {
            $refs = array_merge(
                $refs,
                DB::table('marketplace_on_order_reservations')
                    ->where('item_id', (int) $item->id)
                    ->pluck('order_ref')
                    ->map(static fn ($v) => trim((string) $v))
                    ->filter(static fn (string $v) => $v !== '')
                    ->all(),
            );
        }

        if (in_array('shopee_item_id', $changedKeys, true) || in_array('shopee_model_id', $changedKeys, true)) {
            foreach ($this->marketplaceLinkResolver->shopeePairsForItem($item) as $pair) {
                $shopeeItemId = (int) ($pair['shopee_item_id'] ?? 0);
                $shopeeModelId = (int) ($pair['shopee_model_id'] ?? 0);
                if ($shopeeItemId > 0 && $shopeeModelId > 0) {
                    $refs = array_merge(
                        $refs,
                        $this->shadowOrderRefsForShopeePair($shopeeItemId, $shopeeModelId),
                        $this->pendingLineOrderRefsForShopeePair($shopeeItemId, $shopeeModelId),
                        $this->webhookOrderRefsForShopeePair($shopeeItemId, $shopeeModelId),
                        $this->channelOrderRefsWithStaleShopeeLinkBlock($shopeeItemId, $shopeeModelId),
                    );
                }
            }
        }

        if (
            in_array('tiktok_shop_product_id', $changedKeys, true)
            || in_array('tiktok_shop_sku_id', $changedKeys, true)
        ) {
            foreach ($this->marketplaceLinkResolver->tiktokPairsForItem($item) as $pair) {
                $productId = trim((string) ($pair['tiktok_shop_product_id'] ?? ''));
                $skuId = trim((string) ($pair['tiktok_shop_sku_id'] ?? ''));
                if ($productId !== '' && $skuId !== '') {
                    $refs = array_merge(
                        $refs,
                        $this->shadowOrderRefsForTikTokPair($productId, $skuId),
                        $this->pendingLineOrderRefsForTikTokPair($productId, $skuId),
                        $this->webhookOrderRefsForTikTokPair($productId, $skuId),
                        $this->channelOrderRefsWithStaleTikTokLinkBlock($skuId),
                    );
                }
            }
        }

        return array_values(array_unique($refs));
    }

    /**
     * @return list<string>
     */
    private function shadowOrderRefsForShopeePair(int $shopeeItemId, int $shopeeModelId): array
    {
        if (! Schema::hasTable('marketplace_order_shadows') || $shopeeItemId <= 0 || $shopeeModelId <= 0) {
            return [];
        }

        $earliest = $this->statsScope->earliestRollingAnchor();

        $itemIdNeedles = [
            '"shopee_item_id":'.$shopeeItemId,
            '"shopee_item_id": '.$shopeeItemId,
        ];
        $modelIdNeedles = [
            '"shopee_model_id":'.$shopeeModelId,
            '"shopee_model_id": '.$shopeeModelId,
        ];

        return MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('last_event_at', '>=', $earliest)
            ->where(function ($query) use ($itemIdNeedles): void {
                foreach ($itemIdNeedles as $needle) {
                    $query->orWhere('line_summary', 'like', '%'.$needle.'%');
                }
            })
            ->where(function ($query) use ($modelIdNeedles): void {
                foreach ($modelIdNeedles as $needle) {
                    $query->orWhere('line_summary', 'like', '%'.$needle.'%');
                }
            })
            ->pluck('external_order_sn')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function pendingLineOrderRefsForShopeePair(int $shopeeItemId, int $shopeeModelId): array
    {
        if (! Schema::hasTable('marketplace_on_order_pending_lines') || $shopeeItemId <= 0 || $shopeeModelId <= 0) {
            return [];
        }

        return MarketplaceOnOrderPendingLine::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('shopee_item_id', $shopeeItemId)
            ->where('shopee_model_id', $shopeeModelId)
            ->pluck('order_ref')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function webhookOrderRefsForShopeePair(int $shopeeItemId, int $shopeeModelId): array
    {
        if (! Schema::hasTable('marketplace_webhook_events') || $shopeeItemId <= 0 || $shopeeModelId <= 0) {
            return [];
        }

        $earliest = $this->statsScope->earliestRollingAnchor();
        $itemNeedles = [
            '"item_id":'.$shopeeItemId,
            '"item_id": '.$shopeeItemId,
            '"shopee_item_id":'.$shopeeItemId,
            '"shopee_item_id": '.$shopeeItemId,
        ];
        $modelNeedles = [
            '"model_id":'.$shopeeModelId,
            '"model_id": '.$shopeeModelId,
            '"shopee_model_id":'.$shopeeModelId,
            '"shopee_model_id": '.$shopeeModelId,
        ];

        return MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('received_at', '>=', $earliest)
            ->where(function ($builder) use ($itemNeedles): void {
                foreach ($itemNeedles as $needle) {
                    $builder->orWhere('payload', 'like', '%'.$needle.'%');
                }
            })
            ->where(function ($builder) use ($modelNeedles): void {
                foreach ($modelNeedles as $needle) {
                    $builder->orWhere('payload', 'like', '%'.$needle.'%');
                }
            })
            ->pluck('order_ref')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function channelOrderRefsWithStaleShopeeLinkBlock(int $shopeeItemId, int $shopeeModelId): array
    {
        if (! $this->postSellFlags->blockReasonColumnReady() || ($shopeeItemId <= 0 && $shopeeModelId <= 0)) {
            return [];
        }

        $needle = $shopeeModelId > 0 ? (string) $shopeeModelId : (string) $shopeeItemId;

        return $this->postSellCandidateQuery()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('post_sell_block_reason', 'like', '%'.addcslashes($needle, '%_\\').'%')
            ->pluck('order_ref')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $orderRefs
     * @param  list<array<string, mixed>>  $removedPairs
     */
    private function reconcileUnpostedOrdersAfterLinkRemoval(
        Item $item,
        string $channel,
        array $orderRefs,
        array $removedPairs,
    ): void {
        if (! Schema::hasTable('marketplace_channel_orders') || $orderRefs === []) {
            return;
        }

        $lineResolver = app(OmnichannelPostSellLineResolver::class);
        $itemMatcher = app(OmnichannelPostSellItemMatcher::class);
        $reserveEligibility = app(MarketplaceOnOrderReserveEligibility::class);
        $ledgerSync = app(MarketplaceOnOrderLedgerSync::class);
        $workflowResolver = app(MarketplaceChannelOrderWorkflowResolver::class);
        $itemStillHasChannelLinks = $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            ? $this->marketplaceLinkResolver->shopeePairsForItem($item) !== []
            : $this->marketplaceLinkResolver->tiktokPairsForItem($item) !== [];

        $query = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->whereIn('order_ref', $orderRefs);

        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $query->where(function ($q): void {
                $q->whereNull('posted_transaction_id')->orWhere('posted_transaction_id', '<=', 0);
            });
        }

        $query->orderBy('id')->chunkById(50, function ($orders) use (
            $item,
            $channel,
            $removedPairs,
            $lineResolver,
            $itemMatcher,
            $reserveEligibility,
            $ledgerSync,
            $workflowResolver,
            $itemStillHasChannelLinks,
        ): void {
            /** @var MarketplaceChannelOrder $order */
            foreach ($orders as $order) {
                $orderRef = (string) $order->order_ref;
                $reopenedPending = $this->reopenResolvedPendingLinesForRemovedPairs(
                    $channel,
                    $orderRef,
                    (int) $item->id,
                    $removedPairs,
                    $itemMatcher,
                );

                $jsonLines = $lineResolver->persistedLinesForOrder($order, includeOnOrderFallbacks: false);

                if (Schema::hasTable('marketplace_on_order_reservations')) {
                    $reservations = MarketplaceOnOrderReservation::query()
                        ->where('channel', $channel)
                        ->where('order_ref', $orderRef)
                        ->where('item_id', (int) $item->id)
                        ->get();

                    if ($reservations->isNotEmpty()) {
                        $remainingQty = null;
                        if ($jsonLines !== []) {
                            $remainingQty = 0.0;
                            foreach ($jsonLines as $line) {
                                $resolved = $itemMatcher->resolveItemForOnOrderReservation($channel, $line);
                                if ($resolved !== null && (int) $resolved->id === (int) $item->id) {
                                    $remainingQty += (float) ($line['qty'] ?? 0);
                                }
                            }
                        } elseif ($reopenedPending || ! $itemStillHasChannelLinks) {
                            $remainingQty = 0.0;
                        }

                        if ($remainingQty !== null) {
                            $releasedByWarehouse = [];
                            foreach ($reservations as $reservation) {
                                $whId = (int) $reservation->warehouse_id;
                                if ($remainingQty <= 0) {
                                    MarketplaceOnOrderMoveHistory::within(
                                        MarketplaceOnOrderMove::REASON_LINK_CHANGED,
                                        fn () => $reservation->delete(),
                                    );
                                    if ($whId > 0) {
                                        $releasedByWarehouse[$whId][] = (int) $item->id;
                                    }
                                } else {
                                    MarketplaceOnOrderMoveHistory::within(
                                        MarketplaceOnOrderMove::REASON_LINK_CHANGED,
                                        fn () => $reservation->update(['qty' => $remainingQty]),
                                    );
                                }
                                if ($whId > 0 && $ledgerSync->ready()) {
                                    $ledgerSync->syncPair($whId, (int) $item->id);
                                }
                            }
                            if ($releasedByWarehouse !== []) {
                                foreach ($releasedByWarehouse as $whId => $ids) {
                                    $releasedByWarehouse[$whId] = array_values(array_unique($ids));
                                }
                                app(OmnichannelOnOrderReserveCrossChannelHook::class)->afterReleasedReservations(
                                    $channel,
                                    $orderRef,
                                    $releasedByWarehouse,
                                );
                            }
                        }
                    }
                }

                $whId = (int) ($order->aria_warehouse_id ?? 0);
                if ($whId > 0 && $jsonLines !== [] && $reserveEligibility->shouldReserve($order)) {
                    $newItemIds = [];
                    if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                        $newItemIds = app(ShopeePushWebhookOnOrderApplicator::class)->applyLines($channel, $orderRef, $whId, $jsonLines);
                    } else {
                        $newItemIds = app(TikTokShopWebhookOnOrderApplicator::class)->applyLines($channel, $orderRef, $whId, $jsonLines);
                    }
                    app(OmnichannelOnOrderReserveCrossChannelHook::class)->afterNewReservations(
                        $channel,
                        $orderRef,
                        $whId,
                        $newItemIds,
                    );
                }

                $workflowResolver->refreshOrder($order->fresh() ?? $order);
            }
        });
    }

    /**
     * @param  list<array<string, mixed>>  $removedPairs
     */
    private function reopenResolvedPendingLinesForRemovedPairs(
        string $channel,
        string $orderRef,
        int $itemId,
        array $removedPairs,
        OmnichannelPostSellItemMatcher $itemMatcher,
    ): bool {
        if (! Schema::hasTable('marketplace_on_order_pending_lines') || $removedPairs === []) {
            return false;
        }

        $reopened = false;
        foreach ($removedPairs as $pair) {
            $query = MarketplaceOnOrderPendingLine::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->whereNotNull('resolved_at');

            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                $shopeeItemId = (int) ($pair['shopee_item_id'] ?? 0);
                $shopeeModelId = (int) ($pair['shopee_model_id'] ?? 0);
                if ($shopeeItemId <= 0 || $shopeeModelId <= 0) {
                    continue;
                }
                $query->where('shopee_item_id', $shopeeItemId)->where('shopee_model_id', $shopeeModelId);
            } else {
                $productId = trim((string) ($pair['tiktok_shop_product_id'] ?? ''));
                $skuId = trim((string) ($pair['tiktok_shop_sku_id'] ?? ''));
                if ($productId === '' || $skuId === '') {
                    continue;
                }
                $query->where('tiktok_shop_product_id', $productId)->where('tiktok_shop_sku_id', $skuId);
            }

            foreach ($query->get() as $pending) {
                if ($pending->item_id !== null && (int) $pending->item_id !== $itemId) {
                    continue;
                }
                $probeLine = [
                    'sku' => (string) $pending->seller_sku,
                    'qty' => (float) $pending->qty,
                    'shopee_item_id' => (int) $pending->shopee_item_id,
                    'shopee_model_id' => (int) $pending->shopee_model_id,
                    'tiktok_shop_product_id' => (string) $pending->tiktok_shop_product_id,
                    'tiktok_shop_sku_id' => (string) $pending->tiktok_shop_sku_id,
                ];
                if ($itemMatcher->resolveItemForOnOrderReservation($channel, $probeLine) !== null) {
                    continue;
                }
                $pending->resolved_at = null;
                $pending->item_id = null;
                $pending->save();
                $reopened = true;
            }
        }

        return $reopened;
    }

    /**
     * @return list<string>
     */
    private function pendingLineOrderRefsForTikTokPair(string $productId, string $skuId): array
    {
        if (! Schema::hasTable('marketplace_on_order_pending_lines') || $productId === '' || $skuId === '') {
            return [];
        }

        return MarketplaceOnOrderPendingLine::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('tiktok_shop_product_id', $productId)
            ->where('tiktok_shop_sku_id', $skuId)
            ->pluck('order_ref')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function webhookOrderRefsForTikTokPair(string $productId, string $skuId): array
    {
        if (! Schema::hasTable('marketplace_webhook_events') || $productId === '' || $skuId === '') {
            return [];
        }

        $earliest = $this->statsScope->earliestRollingAnchor();
        $productNeedles = [
            '"product_id":"'.addcslashes($productId, '"\\').'"',
            '"product_id": "'.addcslashes($productId, '"\\').'"',
        ];
        $skuNeedles = [
            '"sku_id":"'.addcslashes($skuId, '"\\').'"',
            '"sku_id": "'.addcslashes($skuId, '"\\').'"',
        ];

        $query = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('received_at', '>=', $earliest)
            ->where(function ($builder) use ($productNeedles): void {
                foreach ($productNeedles as $needle) {
                    $builder->orWhere('payload', 'like', '%'.$needle.'%');
                }
            })
            ->where(function ($builder) use ($skuNeedles): void {
                foreach ($skuNeedles as $needle) {
                    $builder->orWhere('payload', 'like', '%'.$needle.'%');
                }
            });

        return $query
            ->pluck('order_ref')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function channelOrderRefsWithStaleTikTokLinkBlock(string $skuId): array
    {
        if (! $this->postSellFlags->blockReasonColumnReady() || $skuId === '') {
            return [];
        }

        $needle = addcslashes($skuId, '%_\\');

        $query = $this->postSellCandidateQuery();
        $query->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('post_sell_block_reason', 'like', '%'.$needle.'%');

        return $query
            ->pluck('order_ref')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    private function shadowOrderRefsForTikTokPair(string $productId, string $skuId): array
    {
        if (! Schema::hasTable('marketplace_order_shadows') || $productId === '' || $skuId === '') {
            return [];
        }

        $earliest = $this->statsScope->earliestRollingAnchor();
        $productNeedle = '"tiktok_shop_product_id":"'.addcslashes($productId, '"\\').'"';
        $skuNeedle = '"tiktok_shop_sku_id":"'.addcslashes($skuId, '"\\').'"';

        return MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('last_event_at', '>=', $earliest)
            ->where('line_summary', 'like', '%'.$productNeedle.'%')
            ->where('line_summary', 'like', '%'.$skuNeedle.'%')
            ->pluck('external_order_sn')
            ->map(static fn ($v) => trim((string) $v))
            ->filter(static fn (string $v) => $v !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Recent orders only: the callers search text columns (`post_sell_block_reason LIKE`), which must not
     * run over every order there ever was. Older orders are picked up by {@see MarketplaceOrderErrorSweep}.
     *
     * @return Builder<MarketplaceChannelOrder>
     */
    private function postSellCandidateQuery(): Builder
    {
        $query = MarketplaceChannelOrder::query();
        $query->whereIn('channel', $this->eligibility->allowedChannels());
        $this->statsScope->constrainRollingWindow($query);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $computed
     * @return array<string, mixed>
     */
    private function patchFromComputed(array $computed): array
    {
        $patch = [
            'post_sell_shipped' => $computed['post_sell_shipped'],
            'has_sell_invoice' => $computed['has_sell_invoice'],
        ];

        if ($this->postSellFlags->opsBucketColumnReady()) {
            $patch['ops_bucket_code'] = $computed['ops_bucket_code'] ?? null;
        }

        if ($this->postSellFlags->kpiColumnsReady()) {
            $patch['native_marketplace_posted'] = $computed['native_marketplace_posted'] ?? false;
            $patch['post_sell_kpi_eligible'] = $computed['post_sell_kpi_eligible'] ?? false;
            $patch['post_sell_kpi_error'] = $computed['post_sell_kpi_error'] ?? false;
        }

        if ($this->postSellFlags->blockReasonColumnReady()) {
            $patch['post_sell_block_reason'] = $computed['post_sell_block_reason'] ?? null;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
            $patch['workflow_status'] = $computed['workflow_status'] ?? null;
        }
        if (Schema::hasColumn('marketplace_channel_orders', 'error_status')) {
            $patch['error_status'] = $computed['error_status'] ?? null;
        }
        if (Schema::hasColumn('marketplace_channel_orders', 'error_message')) {
            $patch['error_message'] = $computed['error_message'] ?? null;
        }

        return $patch;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $patch
     */
    private function patchDiffersFromAttributes(array $before, array $patch): bool
    {
        foreach ($patch as $column => $value) {
            $current = $before[$column] ?? null;
            if ((string) $current !== (string) $value) {
                return true;
            }
        }

        return false;
    }
}
