<?php

namespace App\Actions\Transactions;

use App\Actions\Transactions\Concerns\CalculatesTransactionTotals;
use App\Exceptions\InsufficientWarehouseStockException;
use App\Http\Requests\StoreItemTransactionRequest;
use App\Models\Addrbook;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\Marketplace\ShopeeJubelioSellOnOrderRelease;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateItemTransaction
{
    use CalculatesTransactionTotals;

    public function __construct(private readonly TransactionService $transactionService) {}

    public function execute(StoreItemTransactionRequest $request): Transaction
    {
        $type = $request->validatedType();
        $data = $request->validated();
        $sender = Addrbook::findOrFail($data['sender_id']);
        $receiver = Addrbook::findOrFail($data['receiver_id']);
        if ($type === Transaction::TYPE_MOVE) {
            Transaction::assertMovePartiesAllowed(Auth::user(), $sender, $receiver);
        }
        $cashInPayload = $request->cashInPayload();

        return DB::transaction(function () use ($type, $data, $sender, $receiver, $cashInPayload) {
            $this->assertUniqueInvoiceForCreate($type, $data['invoice'] ?? null);
            $this->validateStock($type, $sender, $data['items'], (string) ($data['invoice'] ?? ''));
            $transaction = $this->createTransaction($type, $data, $sender, $receiver);
            $this->createDetails($transaction, $data);
            $this->calculateAndSetTotals($transaction, $type, $data, $sender, $receiver);
            try {
                $this->transactionService->handleTransaction($transaction);
            } catch (InsufficientWarehouseStockException $e) {
                throw $e->asValidationException();
            }

            if ($type === Transaction::TYPE_SELL && $cashInPayload) {
                $sell = $transaction->fresh(['receiver']) ?? $transaction;
                $cashInPayload['sell_remaining'] = $sell->displayGrandTotal();
                app(CreateCashInFromSell::class)->execute($sell, $cashInPayload);
            } elseif (in_array($type, [Transaction::TYPE_SELL, Transaction::TYPE_CASH_IN], true)) {
                app(\App\Services\StandaloneInvoiceSettlement::class)
                    ->reconcileByNumber((string) $transaction->invoice, Auth::user());
            }

            return $transaction->fresh(['details', 'sender', 'receiver']);
        });
    }

    private function assertUniqueInvoiceForCreate(int $type, mixed $invoice): void
    {
        $invoice = trim((string) ($invoice ?? ''));
        if ($invoice === '') {
            return;
        }

        $guard = app(JubelioSellInvoiceGuard::class);

        if ($type === Transaction::TYPE_SELL) {
            Transaction::query()
                ->where('type', Transaction::TYPE_SELL)
                ->where('invoice', $invoice)
                ->lockForUpdate()
                ->first();

            if ($guard->sellInvoiceInTransactions($invoice)) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice jual sudah digunakan pada transaksi SELL lain — tidak boleh duplikat.',
                ]);
            }
        }

        if ($type === Transaction::TYPE_RETURN) {
            Transaction::query()
                ->where('type', Transaction::TYPE_RETURN)
                ->where('invoice', $invoice)
                ->lockForUpdate()
                ->first();

            if ($guard->returnInvoiceInTransactions($invoice)) {
                throw ValidationException::withMessages([
                    'invoice' => 'Invoice retur sudah digunakan pada transaksi RETURN lain — tidak boleh duplikat.',
                ]);
            }
        }
    }

    private function validateStock(int $type, Addrbook $sender, array $items, string $invoice = ''): void
    {
        if (! Transaction::typeHasItems($type)) {
            return;
        }

        $senderType = (int) $sender->type;
        if (! Addrbook::typeIsWarehouse($senderType)) {
            return;
        }
        if (Addrbook::typeAllowsNegativeStock($senderType)) {
            return;
        }

        $insufficient = [];
        foreach ($items as $item) {
            $itemModel = \App\Models\Item::find($item['item_id']);
            if ($itemModel && ! $itemModel->tracksInventory()) {
                continue;
            }
            $wi = WarehouseItem::where('warehouse_id', $sender->id)->where('item_id', $item['item_id'])->first();
            $available = $wi ? (float) $wi->quantity : 0;
            if ($type === Transaction::TYPE_SELL && (float) $item['quantity'] > $available) {
                // Units the marketplace order behind this invoice already took out of quantity are its own stock.
                $available += app(ShopeeJubelioSellOnOrderRelease::class)
                    ->movedQtyForSellInvoice($invoice, (int) $sender->id, (int) $item['item_id']);
            }
            if ((float) $item['quantity'] > $available) {
                $insufficient[] = ($itemModel ? $itemModel->code : 'ID: '.$item['item_id'])." (avail: {$available})";
            }
        }
        if (! empty($insufficient)) {
            throw ValidationException::withMessages(['items' => ['Insufficient stock for: '.implode(', ', $insufficient)]]);
        }
    }

    private function createTransaction(int $type, array $data, Addrbook $sender, Addrbook $receiver): Transaction
    {
        $trx = Transaction::create([
            'date' => $data['date'], 'type' => $type,
            'due' => $data['due'] ?? null,
            'sender_type' => (int) $sender->type,
            'sender_id' => $sender->id,
            'receiver_type' => (int) $receiver->type,
            'receiver_id' => $receiver->id,
            'notes' => $data['note'] ?? null, 'user_id' => Auth::id(),
            'status' => Transaction::STATUS_COMPLETED,
            'total_items' => 0,
            'adjustment' => $data['adjustment'] ?? 0,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'invoice' => ! empty($data['invoice']) ? $data['invoice'] : null,
        ]);
        if (empty($trx->invoice)) {
            $trx->update(['invoice' => (string) $trx->id]);
        }

        return $trx;
    }

    private function createDetails(Transaction $transaction, array $data): void
    {
        foreach ($data['items'] as $item) {
            $total = $this->calculateItemTotal((float) $item['quantity'], (float) $item['price'], (float) ($item['discount'] ?? 0));
            $transaction->details()->create([
                'item_id' => $item['item_id'], 'date' => $transaction->date,
                'transaction_type' => (int) $transaction->type,
                'sender_id' => $transaction->sender_id,
                'receiver_id' => $transaction->receiver_id,
                'quantity' => $item['quantity'], 'price' => $item['price'],
                'discount' => $item['discount'] ?? 0, 'total' => $total, 'notes' => $item['note'] ?? null,
            ]);
        }
    }

    private function calculateAndSetTotals(Transaction $transaction, int $type, array $data, Addrbook $sender, Addrbook $receiver): void
    {
        $transaction->refresh();
        $itemsTotal = (float) $transaction->details()->sum('total');
        $totalItems = (float) $transaction->details()->sum('quantity');
        if ($type === Transaction::TYPE_MOVE) {
            $signedSubtotal = Transaction::signedAmount($type, $itemsTotal);
            $transaction->update([
                'total' => $signedSubtotal,
                'discount' => 0,
                'adjustment' => 0,
                'ppn' => 0,
                'total_items' => $totalItems,
            ]);

            return;
        }

        $discountPercent = (float) ($data['discount_percent'] ?? 0);
        $adjustment = (float) ($data['adjustment'] ?? 0);
        $isPpn = $this->shouldApplyPpn($type, $sender->id, $receiver->id);
        $ppnIncluded = array_key_exists('ppn_included', $data)
            ? (bool) $data['ppn_included']
            : $this->resolveCounterpartyPpnIncluded($type, $sender, $receiver);
        $totals = $this->calculateTaxTotals($itemsTotal, $discountPercent, $adjustment, $isPpn, $ppnIncluded);
        $grandTotal = $totals['grand_total'];
        // total = signed net payable only. Never write line subtotal here or net to real_total.
        $transaction->update([
            'discount' => $discountPercent,
            'adjustment' => $adjustment,
            'ppn' => $totals['tax_amount'],
            'total' => Transaction::signedAmount($type, $grandTotal),
            'total_items' => $totalItems,
        ]);
    }
}
