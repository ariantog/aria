<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\LocationAccessService;
use App\Services\TransactionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cron / poll path: post FLEXI SELL from staging gudang after COMPLETED + usable escrow (cash-out settled).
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
    ) {}

    public function enabled(): bool
    {
        return (bool) config('marketplace.flexi.auto_post_escrow_sell', false);
    }

    /**
     * @return array{posted: bool, skipped: bool, transaction_id: int|null, error: ?string}
     */
    public function postIfEligible(int $shopId, string $orderSn): array
    {
        $result = ['posted' => false, 'skipped' => true, 'transaction_id' => null, 'error' => null, 'skip_reason' => null];
        $orderSn = trim($orderSn);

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

        $skipReason = $this->indonesiaCompletedGate->skipReason($orderSn);
        if ($skipReason !== null) {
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

        try {
            $transactionId = $this->createSell($data);
            $result['posted'] = true;
            $result['skipped'] = false;
            $result['transaction_id'] = $transactionId;
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            Log::warning('FLEXI escrow auto sell failed', [
                'shop_id' => $shopId,
                'order_sn' => $orderSn,
                'message' => $e->getMessage(),
            ]);
        }

        return $result;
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
    private function createSell(array $prefill): int
    {
        return (int) DB::transaction(function () use ($prefill) {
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

            return (int) $transaction->id;
        });
    }
}