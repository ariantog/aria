<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Services\LocationAccessService;
use App\Services\TransactionService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class OmnichannelReturnOrderPoster
{
    public function __construct(
        private OmnichannelPostReturnEligibility $eligibility,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelMarketplaceCustomerResolver $customerResolver,
        private MarketplaceReturnPostGuard $returnPostGuard,
        private TransactionService $transactionService,
        private LocationAccessService $locationAccessService,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private OmnichannelReturnLineExclusions $lineExclusions,
        private OmnichannelReturnSellPricing $returnSellPricing,
        private OmnichannelReturnMarketplaceQtyAligner $returnQtyAligner,
    ) {}

    /**
     * @return array{processed: int, posted: int, skipped: int, dry_run: int, errors: list<string>}
     */
    public function runBatch(?string $channelFilter, int $limit, bool $forceDryRun): array
    {
        $stats = [
            'processed' => 0,
            'posted' => 0,
            'skipped' => 0,
            'dry_run' => 0,
            'errors' => [],
        ];

        if (! Schema::hasTable('marketplace_channel_orders')) {
            $stats['errors'][] = 'marketplace_channel_orders table missing.';

            return $stats;
        }

        $dryRun = $forceDryRun || $this->eligibility->configDryRun();
        $orders = $this->candidateQuery($channelFilter, $limit)->get();

        foreach ($orders as $order) {
            $stats['processed']++;
            $result = $this->postOrder($order, $dryRun);
            if ($result['skipped']) {
                $stats['skipped']++;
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
     * @return array{posted: bool, skipped: bool, dry_run: bool, error: ?string}
     */
    public function postOrder(MarketplaceChannelOrder $order, ?bool $dryRunOverride = null): array
    {
        $dryRun = $dryRunOverride ?? $this->eligibility->configDryRun();

        $reject = $this->eligibility->rejectReason($order);
        $sellInvoice = $this->eligibility->resolveLinkedSellInvoice($order);
        $returnInvoice = $this->eligibility->resolveReturnInvoice($order);

        if ($reject !== null) {
            if ($reject === 'Transaksi retur sudah ada.') {
                $this->returnPostGuard->reconcileNativeSkipBecauseReturnExists($order, $sellInvoice, $returnInvoice);
            }

            return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => $reject];
        }

        $warehouseId = (int) $order->aria_warehouse_id;
        $customerId = $this->customerResolver->customerIdForOrder($order);
        if ($customerId <= 0) {
            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => 'Customer channel tidak ditemukan untuk gudang.'];
        }

        $rawLines = $this->lineResolver->linesForOrder($order);
        if ($rawLines === []) {
            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => 'Baris item tidak ditemukan (shadow/reservasi).'];
        }

        $rawLines = $this->lineExclusions->filterRawLines($order, $rawLines);
        if ($rawLines === []) {
            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => 'Tidak ada baris untuk RETURN (semua baris dikecualikan atau kosong).'];
        }

        $matched = $this->itemMatcher->match((string) $order->channel, $rawLines, (string) ($order->shop_ref ?? ''));
        if ($matched['error'] !== null) {
            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => $matched['error']];
        }

        $matched['items'] = $this->returnQtyAligner->alignMatchedItems($order, $matched['items']);
        if ($matched['items'] === []) {
            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => 'Tidak ada baris untuk RETURN (semua baris dikecualikan atau kosong).'];
        }

        $sellPriced = $this->returnSellPricing->priceForReturn($order, $sellInvoice, $matched['items']);
        $matched['items'] = $sellPriced['items'];
        $matched['adjustment'] = $sellPriced['adjustment'];

        if ($dryRun) {
            Log::info('Omnichannel post-return dry-run', [
                'channel' => $order->channel,
                'order_ref' => $order->order_ref,
                'sell_invoice' => $sellInvoice,
                'return_invoice' => $returnInvoice,
                'warehouse_id' => $warehouseId,
                'lines' => count($matched['items']),
            ]);

            return ['posted' => false, 'skipped' => false, 'dry_run' => true, 'error' => null];
        }

        $transactionDate = $order->last_event_at ?? $order->marketplace_ordered_at ?? now();

        try {
            return DB::transaction(function () use ($order, $sellInvoice, $returnInvoice, $warehouseId, $customerId, $transactionDate, $matched) {
                $locked = MarketplaceChannelOrder::query()
                    ->whereKey($order->id)
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => 'Order tidak ditemukan.'];
                }

                if ($this->returnPostGuard->shouldSkipNativeReturnPost($locked, $sellInvoice, $returnInvoice)) {
                    $this->returnPostGuard->reconcileNativeSkipBecauseReturnExists($locked, $sellInvoice, $returnInvoice);

                    return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => 'Transaksi retur sudah ada.'];
                }

                $transactionId = $this->createReturnTransaction(
                    $warehouseId,
                    $customerId,
                    $sellInvoice,
                    $returnInvoice,
                    Carbon::parse($transactionDate)->toDateString(),
                    $matched['items'],
                    $matched['adjustment'],
                );

                if (Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id')) {
                    $locked->forceFill([
                        'posted_return_transaction_id' => $transactionId,
                        'posted_return_at' => now(),
                    ])->save();
                }

                Log::info('Omnichannel post-return success', [
                    'order_ref' => $locked->order_ref,
                    'sell_invoice' => $sellInvoice,
                    'return_invoice' => $returnInvoice,
                    'transaction_id' => $transactionId,
                ]);

                return ['posted' => true, 'skipped' => false, 'dry_run' => false, 'error' => null];
            });
        } catch (\Throwable $e) {
            if ($this->returnPostGuard->sellReturnAlreadyPosted($sellInvoice)
                || $this->returnPostGuard->returnInvoiceTaken($returnInvoice)) {
                $this->returnPostGuard->reconcileNativeSkipBecauseReturnExists($order, $sellInvoice, $returnInvoice);

                return ['posted' => false, 'skipped' => true, 'dry_run' => false, 'error' => 'Transaksi retur sudah ada.'];
            }

            return ['posted' => false, 'skipped' => false, 'dry_run' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * RETURN that undoes the order's whole SELL: same items, amounts and gudang, read from the SELL itself.
     * Nothing is asked from the marketplace, so it also works for orders without stored item lines (TikTok).
     *
     * @return array{posted: bool, error: ?string, return_id: ?int, warehouse_id: int, item_ids: list<int>}
     */
    public function reverseSale(MarketplaceChannelOrder $order, string $note): array
    {
        $result = ['posted' => false, 'error' => null, 'return_id' => null, 'warehouse_id' => 0, 'item_ids' => []];

        try {
            return DB::transaction(function () use ($order, $note, $result): array {
                $locked = MarketplaceChannelOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $sellInvoice = $this->eligibility->resolveLinkedSellInvoice($locked);
                $returnInvoice = $this->returnPostGuard->resolveReturnInvoice($sellInvoice);
                $sell = Transaction::query()
                    ->where('type', Transaction::TYPE_SELL)
                    ->where('invoice', $sellInvoice)
                    ->orderByDesc('id')
                    ->first();
                if ($sell === null) {
                    return ['error' => 'Invoice jual tidak ditemukan.'] + $result;
                }
                if ($this->returnPostGuard->shouldSkipNativeReturnPost($locked, $sellInvoice, $returnInvoice)) {
                    return ['error' => 'Transaksi retur sudah ada.'] + $result;
                }

                $items = TransactionDetail::query()
                    ->where('transaction_id', $sell->id)
                    ->get()
                    ->map(static fn (TransactionDetail $detail): array => [
                        'itemId' => (int) $detail->item_id,
                        'quantity' => (float) $detail->quantity,
                        'price' => (float) $detail->price,
                        'discount' => (float) $detail->discount,
                        'subtotal' => (float) $detail->total,
                    ])
                    ->all();
                if ($items === []) {
                    return ['error' => 'Transaksi jual tidak punya baris item.'] + $result;
                }

                $returnId = $this->createReturnTransaction(
                    (int) $sell->sender_id,
                    (int) $sell->receiver_id,
                    $sellInvoice,
                    $returnInvoice,
                    now()->toDateString(),
                    $items,
                    (float) $sell->adjustment,
                    $sell,
                );
                $locked->forceFill([
                    'posted_return_transaction_id' => $returnId,
                    'posted_return_at' => now(),
                    'return_verified_at' => $locked->return_verified_at ?? now(),
                    'return_verify_note' => $locked->return_verify_note ?? $note,
                ])->save();

                return [
                    'posted' => true,
                    'error' => null,
                    'return_id' => $returnId,
                    'warehouse_id' => (int) $sell->sender_id,
                    'item_ids' => array_values(array_unique(array_column($items, 'itemId'))),
                ];
            });
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()] + $result;
        }
    }

    /**
     * @return Builder<MarketplaceChannelOrder>
     */
    private function candidateQuery(?string $channelFilter, int $limit): Builder
    {
        $statuses = $this->eligibility->candidateStatuses();

        return MarketplaceChannelOrder::query()
            ->when($channelFilter !== null && $channelFilter !== '', function (Builder $q) use ($channelFilter) {
                $q->where('channel', strtolower($channelFilter));
            })
            ->whereIn('channel', $this->eligibility->allowedChannels())
            ->when($statuses !== [], function (Builder $q) use ($statuses) {
                $q->where(function (Builder $inner) use ($statuses) {
                    foreach ($statuses as $status) {
                        $inner->orWhereRaw('UPPER(TRIM(order_status)) = ?', [strtoupper($status)]);
                    }
                });
            })
            ->when(
                Schema::hasColumn('marketplace_channel_orders', 'posted_return_transaction_id'),
                fn (Builder $q) => $q->where(function (Builder $inner) {
                    $inner->whereNull('posted_return_transaction_id')
                        ->orWhere('posted_return_transaction_id', '<=', 0);
                })
            )
            ->when(
                $this->eligibility->requirePhysicalVerify()
                && Schema::hasColumn('marketplace_channel_orders', 'return_verified_at'),
                fn (Builder $q) => $q->whereNotNull('return_verified_at')
            )
            ->orderByDesc('last_event_at')
            ->orderBy('id')
            ->limit($limit);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  Transaction|null  $reversedSell  Undo this whole SELL: the total, percentage discount and PPN are its own
     */
    private function createReturnTransaction(
        int $warehouseId,
        int $customerId,
        string $sellInvoice,
        string $returnInvoice,
        string $date,
        array $items,
        float $adjustment,
        ?Transaction $reversedSell = null,
    ): int {
        return (int) DB::transaction(function () use ($warehouseId, $customerId, $sellInvoice, $returnInvoice, $date, $items, $adjustment, $reversedSell) {
            if ($this->returnPostGuard->sellReturnAlreadyPosted($sellInvoice)
                || $this->returnPostGuard->returnInvoiceTaken($returnInvoice)) {
                throw new \RuntimeException('Transaksi retur sudah ada.');
            }

            $customer = Addrbook::findOrFail($customerId);
            $warehouse = Addrbook::findOrFail($warehouseId);
            $this->locationAccessService->ensureJubelioPartyLocations($warehouse, $customer);

            $transaction = new Transaction;
            $transaction->date = Carbon::parse($date);
            $transaction->type = Transaction::TYPE_RETURN;
            $transaction->adjustment = $adjustment;
            $transaction->user_id = Transaction::resolveJubelioCronUserId();
            $transaction->submit_type = Transaction::SUBMIT_TYPE_MARKETPLACE;
            $transaction->description = $sellInvoice;
            $transaction->notes = 'generated by omnichannel post-return';
            $transaction->invoice = $returnInvoice;
            $transaction->due = null;
            $transaction->status = Transaction::STATUS_COMPLETED;
            $transaction->sender_id = $customer->id;
            $transaction->sender_type = $customer->type;
            $transaction->receiver_id = $warehouse->id;
            $transaction->receiver_type = $warehouse->type;
            $transaction->save();

            $totalQty = 0;
            $subTotal = 0.0;

            foreach ($items as $item) {
                TransactionDetail::create([
                    'transaction_id' => $transaction->id,
                    'date' => $transaction->date,
                    'transaction_type' => Transaction::TYPE_RETURN,
                    'sender_id' => $transaction->sender_id,
                    'receiver_id' => $transaction->receiver_id,
                    'item_id' => $item['itemId'],
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'discount' => $item['discount'] ?? 0,
                    'total' => $item['subtotal'],
                ]);
                $totalQty += $item['quantity'];
                $subTotal += $item['subtotal'];
            }

            $grandTotal = $subTotal + $adjustment;
            if ($reversedSell !== null) {
                // A SELL typed in by hand can have both on the whole transaction; the cron never sets them.
                $transaction->discount = $reversedSell->discount;
                $transaction->ppn = $reversedSell->ppn;
                $grandTotal = abs((float) $reversedSell->total);
            }
            $transaction->total = Transaction::signedAmount(Transaction::TYPE_RETURN, $grandTotal);
            $transaction->total_items = $totalQty;
            $transaction->save();

            $this->transactionService->handleTransaction($transaction);

            $sellTxn = Transaction::query()
                ->where('type', Transaction::TYPE_SELL)
                ->where('invoice', $sellInvoice)
                ->orderByDesc('id')
                ->first();
            if ($sellTxn !== null) {
                $sellTxn->update(['jubelio_return' => 2]);
            }

            return (int) $transaction->id;
        });
    }
}
