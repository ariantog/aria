<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\LocationAccessService;
use App\Services\TransactionService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The only automatic route to a FLEXI SELL: from the staging gudang, after COMPLETED and only with Shopee's
 * rupiah escrow amount. Called by push, poll, both crons and {@see OmnichannelShippedOrderPoster}.
 */
class ShopeeFlexiEscrowSellPoster
{
    public function __construct(
        private ShopeeFlexiSellPrefillService $prefill,
        private JubelioSellInvoiceGuard $sellInvoiceGuard,
        private ShopeeFlexiStagingWarehouse $stagingWarehouse,
        private TransactionService $transactionService,
        private LocationAccessService $locationAccessService,
        private ShopeeFlexiIndonesiaCompletedGate $indonesiaCompletedGate,
        private ShopeeFlexiEscrowAutoPostBlock $escrowAutoPostBlock,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelPostSellEligibility $eligibility,
    ) {}

    public function enabled(): bool
    {
        return $this->eligibility->masterEnabled();
    }

    /**
     * waiting = Shopee is not ready yet (order not completed, no rupiah escrow): try again later.
     *
     * @return array{posted: bool, skipped: bool, waiting: bool, transaction_id: int|null, error: ?string, skip_reason: ?string}
     */
    public function postIfEligible(int $shopId, string $orderSn): array
    {
        try {
            return $this->attempt($shopId, trim($orderSn));
        } catch (\Throwable $e) {
            // Shopee unreachable: must not stop the cron or the poll for the other orders.
            Log::warning('FLEXI escrow auto sell failed', ['shop_id' => $shopId, 'order_sn' => $orderSn, 'message' => $e->getMessage()]);

            return ['posted' => false, 'skipped' => true, 'waiting' => false, 'transaction_id' => null, 'error' => $e->getMessage(), 'skip_reason' => null];
        }
    }

    /**
     * @return array{posted: bool, skipped: bool, waiting: bool, transaction_id: int|null, error: ?string, skip_reason: ?string}
     */
    private function attempt(int $shopId, string $orderSn): array
    {
        $result = ['posted' => false, 'skipped' => true, 'waiting' => false, 'transaction_id' => null, 'error' => null, 'skip_reason' => null];

        if (! $this->enabled() || $shopId <= 0 || $orderSn === '') {
            return $result;
        }

        $escrowBlock = $this->escrowAutoPostBlock->skipReason($orderSn);
        if ($escrowBlock !== null) {
            $result['skip_reason'] = $escrowBlock;
            Log::info('FLEXI escrow auto sell skipped — repost blocked after manual delete', [
                'order_sn' => $orderSn,
                'shop_id' => $shopId,
            ]);

            return $result;
        }

        $order = $this->channelOrder($orderSn)->first();
        if ($order !== null) {
            if ($this->sellPostGuard->nativeAlreadyPosted($order)) {
                $result['skip_reason'] = 'Transaction sudah ada.';

                return $result;
            }

            if (filled($order->ops_manually_finished_at ?? null)) {
                $result['skip_reason'] = 'Order sudah ditandai selesai manual.';

                return $result;
            }

            $reason = $this->eligibility->flexiSaleReason($order);
            if (! OmnichannelPostSellEligibility::flexiSaleIsWaiting($reason)) {
                $result['skip_reason'] = $reason;

                return $result;
            }
        }

        $skipReason = $this->indonesiaCompletedGate->skipReason($orderSn);
        if ($skipReason !== null) {
            $result['waiting'] = true;
            $result['error'] = $skipReason;
            Log::info('FLEXI escrow auto sell skipped — Indonesia domestic not COMPLETED', [
                'order_sn' => $orderSn,
                'shop_id' => $shopId,
                'reason' => $skipReason,
            ]);

            return $result;
        }

        $prefill = $this->prefill->build($shopId, $orderSn);
        if (! ($prefill['success'] ?? false) || empty($prefill['prefill'])) {
            $result['waiting'] = (bool) ($prefill['waiting'] ?? false);
            $result['error'] = $prefill['message'] ?? 'Prefill gagal.';

            return $result;
        }

        $data = $prefill['prefill'];
        $invoice = (string) ($data['invoice'] ?? '');
        if ($invoice !== '' && $this->sellInvoiceGuard->sellInvoiceInTransactions($invoice)) {
            return $result;
        }

        $senderId = (int) ($data['sender_id'] ?? 0);
        $receiverId = (int) ($data['receiver_id'] ?? 0);
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($senderId <= 0 || $receiverId <= 0 || $items === []) {
            $result['error'] = 'Prefill tidak lengkap.';

            return $result;
        }

        $stagingId = $this->stagingWarehouse->configuredId();
        if ($stagingId > 0 && $senderId !== $stagingId) {
            $result['error'] = 'Sender bukan gudang staging FLEXI — pastikan MOVE staging sudah dipost.';

            return $result;
        }

        $stockError = $this->validateStock($senderId, $items);
        if ($stockError !== null) {
            $result['error'] = $stockError;

            return $result;
        }

        $result['transaction_id'] = $this->createSell($orderSn, $data);
        $result['posted'] = true;
        $result['skipped'] = false;

        return $result;
    }

    /**
     * @return Builder<MarketplaceChannelOrder>
     */
    private function channelOrder(string $orderSn): Builder
    {
        return MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderSn);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function validateStock(int $warehouseId, array $items): ?string
    {
        $insufficient = [];
        foreach ($items as $row) {
            $itemId = (int) ($row['item_id'] ?? 0);
            $needed = (float) ($row['quantity'] ?? 0);
            if ($itemId <= 0 || $needed <= 0) {
                continue;
            }
            $wi = WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->first();
            $available = $wi ? (float) $wi->quantity : 0.0;
            if ($needed > $available) {
                $insufficient[] = (string) ($row['code'] ?? '#'.$itemId)." (avail: {$available})";
            }
        }

        if ($insufficient === []) {
            return null;
        }

        return 'Stok staging tidak cukup: '.implode(', ', $insufficient);
    }

    /**
     * @param  array<string, mixed>  $prefill
     */
    private function createSell(string $orderSn, array $prefill): int
    {
        return (int) DB::transaction(function () use ($orderSn, $prefill) {
            // Push, poll and the crons can try the same order at the same moment.
            $order = $this->channelOrder($orderSn)->lockForUpdate()->first();
            if ($order !== null && $this->sellPostGuard->nativeAlreadyPosted($order)) {
                throw new \RuntimeException('Transaction sudah ada.');
            }

            $invoice = (string) ($prefill['invoice'] ?? '');
            if ($invoice !== '' && $this->sellInvoiceGuard->sellInvoiceInTransactions($invoice)) {
                throw new \RuntimeException('Invoice sudah ada.');
            }

            $warehouse = Addrbook::findOrFail((int) $prefill['sender_id']);
            $customer = Addrbook::findOrFail((int) $prefill['receiver_id']);
            $this->locationAccessService->ensureJubelioPartyLocations($warehouse, $customer);

            $transaction = new Transaction;
            $sellDate = trim((string) ($prefill['date'] ?? ''));
            $transaction->date = $sellDate !== ''
                ? Carbon::parse($sellDate)->startOfDay()
                : Carbon::today();
            $transaction->type = Transaction::TYPE_SELL;
            $transaction->adjustment = (float) ($prefill['adjustment'] ?? 0);
            $transaction->user_id = Transaction::resolveJubelioCronUserId();
            $transaction->submit_type = Transaction::SUBMIT_TYPE_MARKETPLACE;
            $transaction->description = $invoice;
            $transaction->notes = (string) ($prefill['note'] ?? 'Shopee FLEXI auto escrow sell');
            $transaction->invoice = $invoice;
            $transaction->status = Transaction::STATUS_COMPLETED;
            $transaction->sender_id = $warehouse->id;
            $transaction->sender_type = $warehouse->type;
            $transaction->receiver_id = $customer->id;
            $transaction->receiver_type = $customer->type;
            $transaction->save();

            $totalQty = 0.0;
            $subTotal = 0.0;

            foreach ($prefill['items'] as $row) {
                $qty = (float) ($row['quantity'] ?? 0);
                $price = (float) ($row['price'] ?? 0);
                $subtotal = (float) ($row['subtotal'] ?? ($qty * $price));

                TransactionDetail::create([
                    'transaction_id' => $transaction->id,
                    'date' => $transaction->date,
                    'transaction_type' => Transaction::TYPE_SELL,
                    'sender_id' => $warehouse->id,
                    'receiver_id' => $customer->id,
                    'item_id' => (int) $row['item_id'],
                    'quantity' => $qty,
                    'price' => $price,
                    'discount' => 0,
                    'total' => $subtotal,
                ]);

                $totalQty += $qty;
                $subTotal += $subtotal;
            }

            $grandTotal = $subTotal + (float) $transaction->adjustment;
            $transaction->total = Transaction::signedAmount(Transaction::TYPE_SELL, $grandTotal);
            $transaction->total_items = $totalQty;
            $transaction->save();

            $this->transactionService->handleTransaction($transaction);

            if ($order !== null && Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
                $order->forceFill([
                    'posted_transaction_id' => (int) $transaction->id,
                    'posted_at' => now(),
                ])->save();
            }

            return (int) $transaction->id;
        });
    }
}
