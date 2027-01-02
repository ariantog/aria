<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\LocationAccessService;
use App\Services\TransactionService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Native marketplace SELL: resolve lines → {@see OmnichannelPostSellItemMatcher} on linked catalog rows → `TransactionService` SELL.
 * Parallel to Jubelio inbound (match by link id, not bare SKU): Shopee `shopee_item_id` + `shopee_model_id`; TikTok Shop and Tokopedia
 * ingress (`channel` = tiktok) use `tiktok_shop_product_id` + `tiktok_shop_sku_id`.
 */
class OmnichannelShippedOrderPoster
{
    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelMarketplaceCustomerResolver $customerResolver,
        private MarketplaceSellPostGuard $sellPostGuard,
        private TransactionService $transactionService,
        private LocationAccessService $locationAccessService,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        private OmnichannelPostSellLinePrefetcher $linePrefetcher,
        private OmnichannelPostSellBlockEvaluator $blockEvaluator,
        private OmnichannelPostSellPlatformTotalResolver $platformTotalResolver,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private OmnichannelPostSellShopeeWarehouseRefresher $shopeeWarehouseRefresher,
        private ShopeeFlexiEscrowSellPoster $flexiEscrowSellPoster,
        private OmnichannelSellTransactionDate $sellTransactionDate,
    ) {}

    /**
     * @return array{processed: int, posted: int, skipped: int, dry_run: int, errors: list<string>, skip_reasons: array<string, int>}
     */
    public function runBatch(?string $channelFilter, int $limit, bool $forceDryRun, ?string $orderRef = null): array
    {
        $stats = [
            'processed' => 0,
            'posted' => 0,
            'skipped' => 0,
            'dry_run' => 0,
            'errors' => [],
            'skip_reasons' => [],
        ];

        if (! Schema::hasTable('marketplace_channel_orders')) {
            $stats['errors'][] = 'marketplace_channel_orders table missing.';

            return $stats;
        }

        $dryRun = $forceDryRun || $this->eligibility->configDryRun();
        $orders = $this->candidateQuery($channelFilter, $limit, $orderRef)->get();

        if ($orders->isNotEmpty()
            && (bool) config('marketplace.post_sell.prefetch_lines_before_post', true)) {
            $this->linePrefetcher->prefetchForOrders($orders);
        }

        foreach ($orders as $order) {
            $stats['processed']++;
            $result = $this->postOrder($order, $dryRun);
            if ($result['skipped']) {
                $stats['skipped']++;
                $reason = trim((string) ($result['error'] ?? ''));
                if ($reason === '') {
                    $reason = '(unknown)';
                }
                $stats['skip_reasons'][$reason] = ($stats['skip_reasons'][$reason] ?? 0) + 1;
            } elseif ($result['dry_run']) {
                $stats['dry_run']++;
            } elseif ($result['posted']) {
                $stats['posted']++;
            } elseif ($result['error'] !== null) {
                $stats['errors'][] = $order->order_ref.': '.$result['error'];
            }
        }

        return $stats;
    }

    /**
     * Repeated batch passes until no eligible candidates remain or per-run cap is reached.
     *
     * @return array{processed: int, posted: int, skipped: int, dry_run: int, errors: list<string>, skip_reasons: array<string, int>, batches: int}
     */
    public function runUntilDrained(
        ?string $channelFilter,
        int $batchSize,
        int $maxPerRun,
        bool $forceDryRun,
        ?string $orderRef = null,
        ?int $targetPosts = null,
    ): array {
        $totals = [
            'processed' => 0,
            'posted' => 0,
            'skipped' => 0,
            'dry_run' => 0,
            'errors' => [],
            'skip_reasons' => [],
            'batches' => 0,
        ];

        if ($orderRef !== null && $orderRef !== '') {
            $batch = $this->runBatch($channelFilter, 1, $forceDryRun, $orderRef);
            $this->mergeRunStats($totals, $batch);
            $totals['batches'] = 1;

            return $totals;
        }

        $maxPerRun = max(1, $maxPerRun);
        $batchSize = max(1, $batchSize);

        while ($totals['processed'] < $maxPerRun) {
            $remaining = $maxPerRun - $totals['processed'];
            $limit = min($batchSize, $remaining);
            $batch = $this->runBatch($channelFilter, $limit, $forceDryRun, null);
            $totals['batches']++;

            if ($batch['processed'] === 0) {
                break;
            }

            $this->mergeRunStats($totals, $batch);

            if ($targetPosts !== null && $totals['posted'] >= $targetPosts) {
                break;
            }

            $onlySkips = $batch['posted'] === 0
                && $batch['dry_run'] === 0
                && $batch['errors'] === []
                && $batch['skipped'] === $batch['processed'];

            if ($onlySkips) {
                break;
            }
        }

        return $totals;
    }

    /**
     * @param  array{processed: int, posted: int, skipped: int, dry_run: int, errors: list<string>, skip_reasons: array<string, int>, batches?: int}  $totals
     * @param  array{processed: int, posted: int, skipped: int, dry_run: int, errors: list<string>, skip_reasons: array<string, int>}  $batch
     */
    private function mergeRunStats(array &$totals, array $batch): void
    {
        $totals['processed'] += $batch['processed'];
        $totals['posted'] += $batch['posted'];
        $totals['skipped'] += $batch['skipped'];
        $totals['dry_run'] += $batch['dry_run'];
        $totals['errors'] = array_merge($totals['errors'], $batch['errors']);

        foreach ($batch['skip_reasons'] as $reason => $count) {
            $totals['skip_reasons'][$reason] = ($totals['skip_reasons'][$reason] ?? 0) + $count;
        }
    }

    /**
     * @return array{posted: bool, skipped: bool, dry_run: bool, error: ?string}
     */
    public function postOrder(
        MarketplaceChannelOrder $order,
        ?bool $dryRunOverride = null,
        bool $returnVerifySellBackfill = false,
        bool $allowInstantPreShipManualOverride = false,
    ): array {
        $dryRun = $dryRunOverride ?? $this->eligibility->configDryRun();
        $checkedStatus = $order->order_status;

        $reject = $this->eligibility->rejectReason($order);
        if ($returnVerifySellBackfill && $reject === OmnichannelPostSellEligibility::REJECT_SHIPPED_GATE) {
            $reject = null;
        }
        if ($reject === OmnichannelPostSellEligibility::REJECT_SHIPPED_GATE
            && $allowInstantPreShipManualOverride
            && $this->eligibility->passesReadyToShipInstantManualOverride($order)) {
            $reject = null;
        }
        // Only a click posts this one ({@see OmnichannelPostSellEligibility::canOfferManualPost()}), never the cron.
        if ($reject === OmnichannelPostSellEligibility::REJECT_CANCELLED_AFTER_SHIPPED
            && $allowInstantPreShipManualOverride) {
            $reject = null;
        }
        $flexiShopId = $this->flexiSellWarehouseResolver->flexiShopIdForOrder($order);
        if ($flexiShopId > 0 && $reject === null) {
            $reject = $this->eligibility->flexiSaleReason($order);
        }
        if ($reject === OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW && ! $dryRun) {
            return $this->postFlexiOrder($order, $flexiShopId);
        }
        if ($reject !== null) {
            if ($reject === 'Transaction sudah ada.') {
                $existingInvoice = $this->sellPostGuard->resolveExistingSellInvoice($order)
                    ?? $this->eligibility->resolveInvoice($order);
                $this->sellPostGuard->reconcileNativeSkipBecauseInvoiceExists($order, $existingInvoice);
            }

            return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => $reject];
        }

        $existingInvoice = $this->sellPostGuard->resolveExistingSellInvoice($order);
        if ($existingInvoice !== null) {
            $this->sellPostGuard->reconcileNativeSkipBecauseInvoiceExists($order, $existingInvoice);

            return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => 'Transaction sudah ada.'];
        }

        $invoice = $this->eligibility->resolveInvoice($order);

        $warehouseRefresh = $this->shopeeWarehouseRefresher->refreshForPost($order);
        if ($warehouseRefresh['error'] !== null) {
            return [
                'posted' => false,
                'skipped' => false,
                'dry_run' => false,
                'error' => $warehouseRefresh['error'],
            ];
        }
        $order = $warehouseRefresh['order'];

        $warehouseId = $this->flexiSellWarehouseResolver->resolveSellWarehouseId($order);
        $customerId = $this->customerResolver->customerIdForOrder($order);
        if ($customerId <= 0) {
            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => 'Customer channel tidak ditemukan untuk gudang.'];
        }

        $rawLines = $this->lineResolver->linesForOrder($order);
        if ($rawLines === []) {
            return [
                'posted' => false,
                'skipped' => true,
                'dry_run' => false,
                'error' => OmnichannelPostSellBlockEvaluator::REJECT_NO_LINES,
            ];
        }

        $matched = $this->itemMatcher->match((string) $order->channel, $rawLines, (string) ($order->shop_ref ?? ''));
        if ($matched['error'] !== null) {
            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => $matched['error']];
        }

        $platformTotal = $this->platformTotalResolver->totalAmountForOrder($order);
        $headerAdjustment = OmnichannelPostSellPlatformTotalResolver::adjustmentForPlatformTotal(
            $platformTotal,
            $matched['items'],
        );

        if ($dryRun) {
            Log::info('Omnichannel post-sell dry-run', [
                'channel' => $order->channel,
                'order_ref' => $order->order_ref,
                'invoice' => $invoice,
                'warehouse_id' => $warehouseId,
                'lines' => count($matched['items']),
            ]);

            return ['posted' => false, 'skipped' => false, 'dry_run' => true, 'error' => null];
        }

        $stockError = $this->validateWarehouseStock($warehouseId, $matched['items'], $order);
        if ($stockError !== null) {
            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => $stockError];
        }

        // The order's date, or today when that date is in a month closed for entry.
        $sellDate = $this->sellTransactionDate->forOrder($order);

        try {
            return DB::transaction(function () use ($order, $checkedStatus, $invoice, $warehouseId, $customerId, $sellDate, $matched, $headerAdjustment) {
                $locked = MarketplaceChannelOrder::query()
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => 'Order tidak ditemukan.'];
                }

                if ($locked->order_status !== $checkedStatus) {
                    // E.g. cancelled while this run was busy: its units may be back in stock already.
                    return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => 'Status order baru saja berubah, dicek lagi di run berikutnya.'];
                }

                if ($this->sellPostGuard->shouldSkipNativePost($locked, $invoice)) {
                    $this->sellPostGuard->reconcileNativeSkipBecauseInvoiceExists($locked, $invoice);

                    return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => 'Transaction sudah ada.'];
                }

                $transactionId = $this->createSellTransaction(
                    $warehouseId,
                    $customerId,
                    $invoice,
                    $sellDate['date'],
                    $matched['items'],
                    $headerAdjustment,
                    $sellDate['order_date'],
                );

                if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
                    $locked->forceFill([
                        'posted_transaction_id' => $transactionId,
                        'posted_at' => now(),
                    ])->save();
                }

                Log::info('Omnichannel post-sell success', [
                    'order_ref' => $locked->order_ref,
                    'invoice' => $invoice,
                    'transaction_id' => $transactionId,
                ]);

                return ['posted' => true, 'skipped' => false, 'dry_run' => false, 'error' => null];
            });
        } catch (\Throwable $e) {
            if ($this->sellPostGuard->invoiceTaken($invoice)) {
                $this->sellPostGuard->reconcileNativeSkipBecauseInvoiceExists($order, $invoice);

                return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => 'Transaction sudah ada.'];
            }

            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * This class writes the marketplace's own amount as rupiah, which is ringgit for a FLEXI order.
     *
     * @return array{posted: bool, skipped: bool, dry_run: bool, error: ?string}
     */
    private function postFlexiOrder(MarketplaceChannelOrder $order, int $flexiShopId): array
    {
        $result = $this->flexiEscrowSellPoster->postIfEligible($flexiShopId, trim((string) $order->order_ref));
        if ($result['posted']) {
            return ['posted' => true, 'skipped' => false, 'dry_run' => false, 'error' => null];
        }

        // A row flagged "eligible" under the old rules would otherwise stay in the candidate list.
        app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh() ?? $order);

        $error = $result['error'] ?? null;

        return [
            'posted' => false,
            'skipped' => $error === null || $result['waiting'],
            'dry_run' => false,
            'error' => $error ?? $result['skip_reason'] ?? OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW,
        ];
    }

    /**
     * Maintainer dry-run: same gates as {@see postOrder()} without posting or reconcile side effects.
     */
    public function diagnosePrimarySkipReason(MarketplaceChannelOrder $order): string
    {
        $reason = $this->blockEvaluator->primaryBlockReason($order);

        return $reason ?? '(would post)';
    }

    /**
     * @return Builder<MarketplaceChannelOrder>
     */
    private function candidateQuery(?string $channelFilter, int $limit, ?string $orderRef = null): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->when($channelFilter !== null && $channelFilter !== '', function (Builder $q) use ($channelFilter) {
                $q->where('channel', strtolower($channelFilter));
            })
            ->whereIn('channel', $this->eligibility->allowedChannels())
            ->when($orderRef === null || $orderRef === '', function (Builder $q) {
                // FLEXI orders have their own pass: {@see ShopeeFlexiEscrowSellBatchService}.
                $flexiShopRefs = $this->flexiSellWarehouseResolver->flexiShopRefs();
                $q->where(fn (Builder $shop) => $shop->whereNull('shop_ref')->orWhereNotIn('shop_ref', $flexiShopRefs));
            })
            ->when($orderRef !== null && $orderRef !== '', function (Builder $q) use ($orderRef) {
                $q->where('order_ref', trim($orderRef));
            });

        $this->sellPostOrderFilter->constrainEligibleForPosting($query);
        $this->sellPostOrderFilter->constrainNoPendingJubelioSellQueue($query);
        // No age limit (ari, 2027-01-02): an order without a SELL stays a candidate until it is sold, returned
        // or cancelled. An eligible order is never a posted one; saying so lets mco_post_sell_kpi_flags_idx
        // find the few candidates without reading every shipped order there ever was.
        if (Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')) {
            $query->where('marketplace_channel_orders.native_marketplace_posted', false);
        }

        return $query
            ->orderBy('last_event_at')
            ->orderBy('id')
            ->limit($limit);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function validateWarehouseStock(int $warehouseId, array $items, ?MarketplaceChannelOrder $order = null): ?string
    {
        $warehouse = Addrbook::find($warehouseId);
        if (! $warehouse || ! Addrbook::typeIsWarehouse((int) $warehouse->type)) {
            return null;
        }
        if (Addrbook::typeAllowsNegativeStock((int) $warehouse->type)) {
            return null;
        }

        $insufficient = [];
        foreach ($items as $item) {
            $wi = WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $item['itemId'])
                ->first();
            $available = $wi ? (float) $wi->quantity : 0.0;
            if ($order !== null) {
                // Units this order's own reservation already took out of quantity are still its stock.
                $available += app(MarketplaceOnOrderQtyMover::class)->movedForOrder(
                    (string) $order->channel,
                    (string) $order->order_ref,
                    $warehouseId,
                    (int) $item['itemId'],
                );
            }
            $needed = (float) $item['quantity'];
            if ($needed > $available) {
                $insufficient[] = "{$item['code']} (avail: {$available}, need: {$needed})";
            }
        }

        if ($insufficient === []) {
            return null;
        }

        return 'Stok tidak cukup: '.implode(', ', $insufficient);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function createSellTransaction(
        int $warehouseId,
        int $customerId,
        string $invoice,
        string $date,
        array $items,
        float $adjustment,
        ?string $lateOrderDate = null,
    ): int {
        return (int) DB::transaction(function () use ($warehouseId, $customerId, $invoice, $date, $items, $adjustment, $lateOrderDate) {
            if ($this->sellPostGuard->invoiceTaken($invoice)) {
                throw new \RuntimeException('Transaction sudah ada.');
            }

            $customer = Addrbook::findOrFail($customerId);
            $warehouse = Addrbook::findOrFail($warehouseId);
            $this->locationAccessService->ensureJubelioPartyLocations($warehouse, $customer);

            $transaction = new Transaction;
            $transaction->date = Carbon::parse($date);
            $transaction->type = Transaction::TYPE_SELL;
            $transaction->adjustment = $adjustment;
            $transaction->user_id = Transaction::resolveJubelioCronUserId();
            $transaction->submit_type = Transaction::SUBMIT_TYPE_MARKETPLACE;
            $transaction->description = $invoice;
            $transaction->notes = 'generated by omnichannel post-shipped-orders'
                .OmnichannelSellTransactionDate::lateNote($lateOrderDate);
            $transaction->invoice = $invoice;
            $transaction->due = null;
            $transaction->status = Transaction::STATUS_COMPLETED;
            $transaction->sender_id = $warehouse->id;
            $transaction->sender_type = $warehouse->type;
            $transaction->receiver_id = $customer->id;
            $transaction->receiver_type = $customer->type;
            $transaction->save();

            $totalQty = 0;
            $subTotal = 0.0;

            foreach ($items as $item) {
                TransactionDetail::create([
                    'transaction_id' => $transaction->id,
                    'date' => $transaction->date,
                    'transaction_type' => Transaction::TYPE_SELL,
                    'sender_id' => $transaction->sender_id,
                    'receiver_id' => $transaction->receiver_id,
                    'item_id' => $item['itemId'],
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'discount' => 0,
                    'total' => $item['subtotal'],
                ]);
                $totalQty += $item['quantity'];
                $subTotal += $item['subtotal'];
            }

            $grandTotal = $subTotal + $adjustment;
            $transaction->total = Transaction::signedAmount(Transaction::TYPE_SELL, $grandTotal);
            $transaction->total_items = $totalQty;
            $transaction->save();

            $this->transactionService->handleTransaction($transaction);

            return (int) $transaction->id;
        });
    }
}
