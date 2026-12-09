<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\TransactionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Auto-post MOVE pickup gudang → FLEXI staging after on_order reserve (webhook/cron).
 */
class ShopeeFlexiStagingMovePoster
{
    public function __construct(
        private ShopeeFlexiStagingWarehouse $stagingWarehouse,
        private ShopeeFlexiSellItemMatcher $itemMatcher,
        private TransactionService $transactionService,
        private ShopeeFlexiIndonesiaCompletedGate $indonesiaCompletedGate,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('marketplace.flexi.auto_staging_move', true);
    }

    /**
     * @param  list<array<string, mixed>>  $lines  Shopee line summary rows
     * @return array{posted: bool, skipped: bool, move_id: int|null, error: ?string}
     */
    public function postIfNeeded(
        int $shopId,
        string $orderRef,
        int $fromWarehouseId,
        array $lines,
        ?bool $domesticCompletedKnown = null,
    ): array {
        $result = ['posted' => false, 'skipped' => true, 'move_id' => null, 'error' => null];

        if (! $this->enabled() || $shopId <= 0 || trim($orderRef) === '' || $fromWarehouseId <= 0 || $lines === []) {
            return $result;
        }

        $skipReason = $this->indonesiaCompletedGate->skipReason($orderRef, $domesticCompletedKnown);
        if ($skipReason !== null) {
            $result['error'] = $skipReason;
            Log::info('FLEXI auto staging move skipped — Indonesia domestic not COMPLETED', [
                'order_ref' => $orderRef,
                'shop_id' => $shopId,
                'reason' => $skipReason,
            ]);

            return $result;
        }

        $staging = $this->stagingWarehouse->resolveWarehouse();
        if ($staging === null) {
            $result['error'] = 'FLEXI staging gudang belum dikonfigurasi.';

            return $result;
        }

        $stagingId = (int) $staging->id;
        if ($fromWarehouseId === $stagingId) {
            return $result;
        }

        $invoice = $this->moveInvoice($orderRef);
        if ($this->moveExists($invoice)) {
            return $result;
        }

        $amountLines = $this->amountLinesFromSummary($lines);
        if ($amountLines === []) {
            $result['error'] = 'Tidak ada baris item untuk move staging.';

            return $result;
        }

        $matched = $this->itemMatcher->matchLines($amountLines);
        if ($matched['error'] !== null || $matched['items'] === []) {
            $result['error'] = $matched['error'] ?? 'SKU tidak ditemukan untuk move staging.';

            return $result;
        }

        $stockError = $this->validatePickupStock($fromWarehouseId, $matched['items']);
        if ($stockError !== null) {
            $result['error'] = $stockError;
            Log::warning('FLEXI auto staging move skipped — insufficient pickup stock', [
                'order_ref' => $orderRef,
                'shop_id' => $shopId,
                'message' => $stockError,
            ]);

            return $result;
        }

        try {
            $moveId = $this->createMoveTransaction(
                $fromWarehouseId,
                $stagingId,
                $invoice,
                $orderRef,
                $matched['items'],
            );
            $result['posted'] = true;
            $result['skipped'] = false;
            $result['move_id'] = $moveId;
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            Log::warning('FLEXI auto staging move failed', [
                'order_ref' => $orderRef,
                'shop_id' => $shopId,
                'message' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    private function moveInvoice(string $orderRef): string
    {
        $slug = preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($orderRef)) ?: 'order';

        return 'FLEXI-STG-'.strtoupper(substr($slug, 0, 64));
    }

    private function moveExists(string $invoice): bool
    {
        return Transaction::query()
            ->where('type', Transaction::TYPE_MOVE)
            ->where('invoice', $invoice)
            ->exists();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{sku: string, qty: float, amount: float}>
     */
    private function amountLinesFromSummary(array $lines): array
    {
        $skus = [];
        foreach ($lines as $line) {
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            if ($sku !== '') {
                $skus[] = $sku;
            }
        }

        $skuToItem = [];
        if ($skus !== []) {
            $upperSkus = array_values(array_unique($skus));
            $items = Item::query()
                ->where(function ($query) use ($upperSkus) {
                    foreach ($upperSkus as $sku) {
                        $query->orWhereRaw('UPPER(code) = ?', [$sku])
                            ->orWhereRaw('UPPER(legacy_code) = ?', [$sku]);
                    }
                })
                ->get(['id', 'code', 'legacy_code', 'price']);

            foreach ($items as $item) {
                $skuToItem[strtoupper((string) $item->code)] = $item;
                $legacy = trim((string) $item->legacy_code);
                if ($legacy !== '') {
                    $skuToItem[strtoupper($legacy)] = $item;
                }
            }
        }

        $out = [];
        foreach ($lines as $line) {
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            $qty = (float) ($line['qty'] ?? 0);
            if ($sku === '' || $qty <= 0) {
                continue;
            }

            $item = $skuToItem[$sku] ?? null;
            $unitPrice = $item !== null ? $item->effectivePrice() : 0.0;

            $out[] = [
                'sku' => $sku,
                'qty' => $qty,
                'amount' => $qty * $unitPrice,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{itemId: int, quantity: float}>  $items
     */
    private function validatePickupStock(int $warehouseId, array $items): ?string
    {
        $insufficient = [];
        foreach ($items as $row) {
            $itemId = (int) ($row['itemId'] ?? 0);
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
                $insufficient[] = '#'.$itemId." (avail: {$available}, need: {$needed})";
            }
        }

        if ($insufficient === []) {
            return null;
        }

        return 'Stok pickup tidak cukup: '.implode(', ', $insufficient);
    }

    /**
     * @param  list<array{itemId: int, code: string, name: string, quantity: float, price: float, subtotal: float}>  $items
     */
    private function createMoveTransaction(
        int $fromId,
        int $toId,
        string $invoice,
        string $orderRef,
        array $items,
    ): int {
        return (int) DB::transaction(function () use ($fromId, $toId, $invoice, $orderRef, $items) {
            if ($this->moveExists($invoice)) {
                throw new \RuntimeException('Move staging sudah ada.');
            }

            $from = Addrbook::findOrFail($fromId);
            $to = Addrbook::findOrFail($toId);
            $date = Carbon::today();
            $note = 'Shopee FLEXI staging move ('.$orderRef.')';

            $transaction = Transaction::create([
                'date' => $date,
                'type' => Transaction::TYPE_MOVE,
                'sender_type' => (string) $from->typeValue(),
                'sender_id' => $from->id,
                'receiver_type' => (string) $to->typeValue(),
                'receiver_id' => $to->id,
                'notes' => $note,
                'user_id' => Transaction::resolveJubelioCronUserId(),
                'status' => Transaction::STATUS_COMPLETED,
                'total_items' => 0,
                'adjustment' => 0,
                'discount' => 0,
                'ppn' => 0,
                'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
                'invoice' => $invoice,
            ]);

            $itemsTotal = 0.0;
            $qtyTotal = 0.0;

            foreach ($items as $row) {
                $item = Item::find((int) $row['itemId']);
                if (! $item) {
                    continue;
                }
                $qty = (float) $row['quantity'];
                $price = (float) ($row['price'] ?? $item->effectivePrice());
                $gross = $qty * $price;
                $lineTotal = (float) ($row['subtotal'] ?? $gross);

                TransactionDetail::create([
                    'transaction_id' => $transaction->id,
                    'date' => $date,
                    'transaction_type' => Transaction::TYPE_MOVE,
                    'sender_id' => $from->id,
                    'receiver_id' => $to->id,
                    'item_id' => $item->id,
                    'quantity' => $qty,
                    'price' => $price,
                    'discount' => 0,
                    'total' => $lineTotal,
                    'notes' => $note,
                ]);

                $itemsTotal += $lineTotal;
                $qtyTotal += $qty;
            }

            if ($qtyTotal <= 0) {
                throw new \RuntimeException('Move staging tanpa qty.');
            }

            $transaction->update([
                'total' => Transaction::signedAmount(Transaction::TYPE_MOVE, $itemsTotal),
                'total_items' => $qtyTotal,
            ]);

            $this->transactionService->handleTransaction($transaction->fresh(['details']));

            return (int) $transaction->id;
        });
    }
}