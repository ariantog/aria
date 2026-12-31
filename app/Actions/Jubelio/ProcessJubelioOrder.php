<?php

namespace App\Actions\Jubelio;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\Jubeliosync;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\Jubelio\JubelioOrderLineQuantity;
use App\Services\Jubelio\JubelioOrderPayloadService;
use App\Services\Jubelio\JubelioOrderQueueEligibility;
use App\Services\Jubelio\JubelioOrderReadyToShip;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Jubelio\JubelioOrderWarehouseResolver;
use App\Services\Jubelio\JubelioSellerIncomeResolver;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Services\Jubelio\JubelioSellReturnGuard;
use App\Services\LocationAccessService;
use App\Services\Marketplace\MarketplaceReturnPostGuard;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelJubelioCutoverGate;
use App\Services\TransactionService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessJubelioOrder
{
    public function __construct(
        private TransactionService $transactionService,
        private JubelioOrderPayloadService $payloadService,
        private JubelioOrderWarehouseResolver $warehouseResolver,
        private LocationAccessService $locationAccessService,
        private JubelioSellerIncomeResolver $sellerIncomeResolver,
        private JubelioOrderQueueEligibility $queueEligibility,
        private JubelioSellInvoiceGuard $sellInvoiceGuard,
        private JubelioSellReturnGuard $sellReturnGuard,
        private MarketplaceSellPostGuard $marketplaceSellPostGuard,
        private MarketplaceReturnPostGuard $marketplaceReturnPostGuard,
        private OmnichannelJubelioCutoverGate $jubelioCutoverGate,
    ) {}

    /**
     * @return array{success: bool, message: string}
     */
    public function execute(Jubelioorder $order, ?int $executedByUserId = null): array
    {
        Log::info("Memproses Jubelioorder ID: {$order->id}, Type: {$order->type}, Invoice: {$order->invoice}");

        $order->refresh();
        $runCount = $order->run_count + 1;

        if ($order->isSuccessful()) {
            return ['success' => true, 'message' => 'Transaksi sudah berhasil diposting sebelumnya.'];
        }

        if (JubelioOrderReadyToShip::isHeldForCourier($order)) {
            return ['success' => false, 'message' => 'Order menunggu pickup kurir (READY TO SHIP).'];
        }

        if ($order->type === 'SELL' && $order->invoice !== null && $order->invoice !== '') {
            $sellInvoice = (string) $order->invoice;
            if ($this->marketplaceSellPostGuard->jubelioBlockedByNativePost($sellInvoice)) {
                return $this->marketplaceSellPostGuard->finishJubelioSellOnExistingInvoice(
                    $order,
                    $runCount,
                    $executedByUserId,
                    $sellInvoice,
                );
            }
            $existingSellInvoice = $this->sellInvoiceGuard->matchingSellInvoiceInTransactions($sellInvoice);
            if ($existingSellInvoice !== null) {
                return $this->marketplaceSellPostGuard->finishJubelioSellOnExistingInvoice(
                    $order,
                    $runCount,
                    $executedByUserId,
                    $existingSellInvoice,
                );
            }
            if ($this->jubelioCutoverGate->jubelioShouldSkipNativeMarketplaceSell($order)) {
                return $this->marketplaceSellPostGuard->finishJubelioSellDeferredToOmnichannel(
                    $order,
                    $runCount,
                    $executedByUserId,
                );
            }
            if ($this->jubelioQueueSellInvoiceTaken($sellInvoice, (int) $order->id)) {
                $this->markDuplicate($order, $runCount, $executedByUserId);

                return ['success' => false, 'message' => 'Transaction sudah ada'];
            }
        }

        if ($order->type === 'RETURN') {
            $sellInvoice = trim((string) ($order->source_sell_invoice ?? ''));
            if ($sellInvoice !== '' && $this->marketplaceReturnPostGuard->jubelioBlockedByNativeReturn($sellInvoice)) {
                return $this->marketplaceReturnPostGuard->finishJubelioReturnOnExistingReturn(
                    $order,
                    $runCount,
                    $executedByUserId,
                    $sellInvoice,
                    (string) $order->invoice,
                );
            }
        }

        $storedSkipReason = $this->queueEligibility->rejectReasonForStoredOrder($order);
        if ($storedSkipReason !== null) {
            $this->markSkipped($order, $runCount, $storedSkipReason, $executedByUserId);

            return ['success' => false, 'message' => $storedSkipReason];
        }

        $dataApi = $this->resolvePayload($order);

        if ($dataApi === []) {
            $message = JubelioOrderSyncStatus::MESSAGE_SELL_API_EMPTY;

            $order->update([
                'run_count' => $runCount,
                'error_type' => JubelioOrderSyncStatus::ERROR_PAYLOAD,
                'error' => $message,
                'stock_error_items' => null,
                'status' => 1,
            ]);

            return ['success' => false, 'message' => $message];
        }

        $skipReason = $this->queueEligibility->rejectReasonForProcessing($order, $dataApi);
        if ($skipReason !== null) {
            $this->markSkipped($order, $runCount, $skipReason, $executedByUserId);

            return ['success' => false, 'message' => $skipReason];
        }

        if ($order->type === 'SELL') {
            return $this->processSell($order, $dataApi, $runCount, $executedByUserId);
        }

        if ($order->type === 'RETURN') {
            return $this->processReturn($order, $dataApi, $runCount, $executedByUserId);
        }

        return ['success' => false, 'message' => 'Tipe order tidak didukung'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function resolvePayload(Jubelioorder $order): array
    {
        return $this->payloadService->fetchOrEmpty($order);
    }

    /**
     * @param  array<string, mixed>  $dataApi
     * @return array{success: bool, message: string}
     */
    protected function processSell(Jubelioorder $order, array $dataApi, int $runCount, ?int $executedByUserId): array
    {
        $this->warehouseResolver->persistWarehouseKeysFromPayload($order, $dataApi);

        $resolved = $this->warehouseResolver->resolveSellSync($dataApi, $order);
        $storeId = $resolved['store_id'];
        $locationId = $resolved['location_id'];

        $jubelioSync = $resolved['sync']
            ?? Jubeliosync::query()
                ->where('jubelio_store_id', $storeId)
                ->where('jubelio_location_id', $locationId)
                ->first();

        if (! $jubelioSync) {
            $order->update([
                'run_count' => $runCount,
                'error_type' => 1,
                'error' => 'Data sync store/location ID tidak ditemukan',
                'stock_error_items' => null,
                'status' => 1,
            ]);

            return ['success' => false, 'message' => 'Data sync store/location ID tidak ditemukan'];
        }

        $matched = $this->matchItems($dataApi['items'] ?? [], 'qty');

        if ($matched['error']) {
            $order->update([
                'run_count' => $runCount,
                'error_type' => 1,
                'error' => $matched['error'],
                'stock_error_items' => null,
                'status' => 1,
            ]);

            return ['success' => false, 'message' => $matched['error']];
        }

        $arrayInvoice = $dataApi['salesorder_no'] ?? $order->invoice;

        if ($this->marketplaceSellPostGuard->jubelioBlockedByNativePost($arrayInvoice)) {
            return $this->marketplaceSellPostGuard->finishJubelioSellOnExistingInvoice(
                $order,
                $runCount,
                $executedByUserId,
                $arrayInvoice,
            );
        }

        $existingSellInvoice = $this->sellInvoiceGuard->matchingSellInvoiceInTransactions($arrayInvoice);
        if ($existingSellInvoice !== null) {
            return $this->marketplaceSellPostGuard->finishJubelioSellOnExistingInvoice(
                $order,
                $runCount,
                $executedByUserId,
                $existingSellInvoice,
            );
        }
        if ($this->jubelioQueueSellInvoiceTaken($arrayInvoice, (int) $order->id)) {
            $this->markDuplicate($order, $runCount, $executedByUserId);

            return ['success' => false, 'message' => 'Transaction sudah ada'];
        }

        $stockError = $this->validateWarehouseStock($jubelioSync->warehouse_id, $matched['items'], (string) $arrayInvoice);
        if ($stockError !== null) {
            $order->update([
                'run_count' => $runCount,
                'error_type' => 1,
                'error' => $stockError['message'],
                'stock_error_items' => $stockError['items'],
                'status' => 1,
            ]);

            return ['success' => false, 'message' => $stockError['message']];
        }

        $createData = $this->createTransaction(Transaction::TYPE_SELL, (object) [
            'date' => $dataApi['transaction_date'] ?? now()->toDateString(),
            'warehouse' => $jubelioSync->warehouse_id,
            'customer' => $jubelioSync->customer_id,
            'invoice' => $arrayInvoice,
            'description' => (string) $arrayInvoice,
            'note' => $executedByUserId ? 'generated manually from aria' : 'generated by cron aria',
            'userId' => $executedByUserId,
            'account' => '7204',
            'addMoreInputFields' => $matched['items'],
            'disc' => '0',
            'adjustment' => $this->resolveLineAdjustment($matched['items'], $dataApi),
            'ongkir' => '0',
        ]);

        if ($createData['status'] === '200') {
            $order->update([
                'run_count' => $runCount,
                'error_type' => 10,
                'error' => null,
                'stock_error_items' => null,
                'status' => 2,
                'execute_by' => $executedByUserId ?? 0,
            ]);
            Log::info("Berhasil Sell: {$arrayInvoice}");

            return ['success' => true, 'message' => 'Transaksi berhasil dibuat'];
        }

        $order->update([
            'run_count' => $runCount,
            'error_type' => 1,
            'error' => $createData['message'],
            'stock_error_items' => null,
            'status' => 1,
        ]);

        return ['success' => false, 'message' => $createData['message']];
    }

    /**
     * @param  array<string, mixed>  $dataApi
     * @return array{success: bool, message: string}
     */
    protected function processReturn(Jubelioorder $order, array $dataApi, int $runCount, ?int $executedByUserId): array
    {
        $cekTransaksiSell = Transaction::where('type', Transaction::TYPE_SELL)
            ->where('invoice', $dataApi['salesorder_no'])
            ->first();

        if (! $cekTransaksiSell) {
            $message = JubelioOrderSyncStatus::MESSAGE_RETURN_SELL_MISSING;

            $order->update([
                'run_count' => $runCount,
                'error_type' => JubelioOrderSyncStatus::ERROR_PAYLOAD,
                'error' => $message,
                'stock_error_items' => null,
                'status' => 1,
            ]);

            return ['success' => false, 'message' => $message];
        }

        $sellInvoice = (string) ($dataApi['salesorder_no'] ?? '');
        if ($this->marketplaceReturnPostGuard->jubelioBlockedByNativeReturn($sellInvoice)) {
            return $this->marketplaceReturnPostGuard->finishJubelioReturnOnExistingReturn(
                $order,
                $runCount,
                $executedByUserId,
                $sellInvoice,
                (string) ($dataApi['return_no'] ?? $order->invoice),
            );
        }

        if ((int) $cekTransaksiSell->jubelio_return > 0
            || $this->sellReturnGuard->returnPostedForSell($sellInvoice)) {
            $message = 'Invoice jual sudah memiliki retur (pembatalan manual atau retur Jubelio SR).';

            $order->update([
                'run_count' => $runCount,
                'error_type' => 2,
                'error' => $message,
                'stock_error_items' => null,
                'status' => 2,
            ]);

            return ['success' => false, 'message' => $message];
        }

        $returnMapping = $this->warehouseResolver->resolveReturnSync($order, null, $dataApi);
        $jubelioSync = $returnMapping['sync'];

        if (! $jubelioSync || (int) $jubelioSync->customer_id <= 0) {
            $order->update([
                'run_count' => $runCount,
                'error_type' => 1,
                'error' => 'Data sync store/location ID tidak ditemukan',
                'stock_error_items' => null,
                'status' => 1,
            ]);

            return ['success' => false, 'message' => 'Data sync store/location ID tidak ditemukan'];
        }

        $matched = $this->matchItems($dataApi['items'] ?? [], 'qty_in_base');

        if ($matched['error']) {
            $order->update([
                'run_count' => $runCount,
                'error_type' => 1,
                'error' => $matched['error'],
                'stock_error_items' => null,
                'status' => 1,
            ]);

            return ['success' => false, 'message' => $matched['error']];
        }

        if (Transaction::where('type', Transaction::TYPE_RETURN)->where('invoice', $dataApi['return_no'])->exists()) {
            $order->update([
                'run_count' => $runCount,
                'error_type' => 2,
                'error' => 'Invoice Retur sudah ada',
                'stock_error_items' => null,
                'status' => 2,
            ]);

            return ['success' => false, 'message' => 'Invoice Retur sudah ada'];
        }

        $createData = $this->createTransaction(Transaction::TYPE_RETURN, (object) [
            'date' => $dataApi['transaction_date'] ?? now()->toDateString(),
            'warehouse' => $jubelioSync->warehouse_id,
            'customer' => $jubelioSync->customer_id,
            'invoice' => $dataApi['return_no'],
            'description' => $dataApi['salesorder_no'],
            'note' => $executedByUserId ? 'generated manually from aria' : 'generated by jubelio',
            'userId' => $executedByUserId,
            'account' => '7204',
            'addMoreInputFields' => $matched['items'],
            'disc' => '0',
            'adjustment' => $this->resolveLineAdjustment($matched['items'], $dataApi),
            'ongkir' => '0',
        ]);

        if ($createData['status'] === '200') {
            $order->update([
                'run_count' => $runCount,
                'error_type' => 10,
                'error' => null,
                'stock_error_items' => null,
                'status' => 2,
                'execute_by' => $executedByUserId ?? 0,
                'source_sell_invoice' => $sellInvoice !== '' ? $sellInvoice : $order->source_sell_invoice,
            ]);
            $cekTransaksiSell->update(['jubelio_return' => 2]);
            Log::info('Berhasil Return: '.$dataApi['return_no']);

            return ['success' => true, 'message' => 'Transaksi retur berhasil dibuat'];
        }

        $order->update([
            'run_count' => $runCount,
            'error_type' => 1,
            'error' => $createData['message'],
            'stock_error_items' => null,
            'status' => 1,
        ]);

        return ['success' => false, 'message' => $createData['message']];
    }

    /**
     * @param  list<array<string, mixed>>  $arrayItems
     * @return array{error: ?string, items: list<array<string, mixed>>}
     */
    protected function matchItems(array $arrayItems, string $qtyKey): array
    {
        $jubelioIds = collect($arrayItems)
            ->map(fn (array $line) => (int) ($line['item_id'] ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->all();

        $existingProducts = Item::findManyByJubelioItemIds($jubelioIds);

        $missingLabels = [];
        $items = [];

        foreach ($arrayItems as $line) {
            $jubelioItemId = (int) ($line['item_id'] ?? 0);
            if ($jubelioItemId <= 0) {
                $code = (string) ($line['item_code'] ?? $line['sku'] ?? '?');
                $missingLabels[] = $code.' (item_id kosong)';

                continue;
            }

            $product = $existingProducts->get($jubelioItemId);
            if (! $product) {
                $code = (string) ($line['item_code'] ?? $line['sku'] ?? (string) $jubelioItemId);
                $missingLabels[] = $code.' (Jubelio item_id '.$jubelioItemId.' belum terhubung di Aria)';

                continue;
            }

            $qty = JubelioOrderLineQuantity::resolve($line, $qtyKey);
            $lineTotal = $this->resolveItemLineTotal($line, $qty);

            $items[] = [
                'itemId' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'quantity' => $qty,
                'price' => $qty > 0 ? $lineTotal / $qty : (float) ($line['price'] ?? 0),
                'discount' => 0,
                'subtotal' => $lineTotal,
            ];
        }

        if ($missingLabels !== []) {
            return [
                'error' => 'Item Jubelio tidak ditemukan di Aria: '.implode(', ', $missingLabels),
                'items' => [],
            ];
        }

        if ($items === []) {
            return [
                'error' => 'Payload order tidak memiliki baris item.',
                'items' => [],
            ];
        }

        return ['error' => null, 'items' => $items];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    protected function resolveItemLineTotal(array $item, float $qty): float
    {
        if (isset($item['amount'])) {
            return (float) $item['amount'];
        }

        if (isset($item['total'])) {
            return (float) $item['total'];
        }

        return $qty * (float) ($item['price'] ?? 0);
    }

    /**
     * @param  list<array<string, mixed>>  $matchedItems
     * @param  array<string, mixed>  $dataApi
     */
    protected function resolveLineAdjustment(array $matchedItems, array $dataApi): float
    {
        $itemsTotal = (float) collect($matchedItems)->sum('subtotal');
        $receivable = $this->sellerIncomeResolver->resolve($dataApi, $itemsTotal);

        return $receivable - $itemsTotal;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{message: string, items: list<array{item_id: int, code: string, available: float, needed: float}>}|null
     */
    protected function validateWarehouseStock(int $warehouseId, array $items, ?string $sellInvoice = null): ?array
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
            if ($sellInvoice !== null && $sellInvoice !== '') {
                // Units this order's marketplace reservation already took out of quantity.
                $available += app(\App\Services\Marketplace\ShopeeJubelioSellOnOrderRelease::class)
                    ->movedQtyForSellInvoice($sellInvoice, $warehouseId, (int) $item['itemId']);
            }
            $needed = (float) $item['quantity'];

            if ($needed > $available) {
                $insufficient[] = [
                    'item_id' => (int) $item['itemId'],
                    'code' => (string) $item['code'],
                    'available' => $available,
                    'needed' => $needed,
                ];
            }
        }

        if ($insufficient === []) {
            return null;
        }

        $summary = collect($insufficient)
            ->map(fn (array $row) => "{$row['code']} (avail: {$row['available']}, need: {$row['needed']})")
            ->implode(', ');

        return [
            'message' => 'Stok tidak cukup di gudang '.$warehouse->name.': '.$summary,
            'items' => $insufficient,
        ];
    }

    /**
     * @return array{status: string, message: string, transaction_id?: int}
     */
    protected function createTransaction(int $type, object $dataJubelio): array
    {
        try {
            return DB::transaction(function () use ($type, $dataJubelio) {
                if ($type === Transaction::TYPE_SELL
                    && is_string($dataJubelio->invoice ?? null)
                    && $dataJubelio->invoice !== ''
                    && ($this->sellInvoiceGuard->matchingSellInvoiceInTransactions($dataJubelio->invoice) !== null
                        || $this->marketplaceSellPostGuard->jubelioBlockedByNativePost($dataJubelio->invoice))) {
                    throw new \RuntimeException('Transaction sudah ada');
                }

                $customer = Addrbook::find($dataJubelio->customer);
                $warehouse = Addrbook::find($dataJubelio->warehouse);

                if (! $customer || ! $warehouse) {
                    throw new \Exception('Customer or Warehouse not found.');
                }

                $this->locationAccessService->ensureJubelioPartyLocations($warehouse, $customer);

                $transaction = new Transaction;
                $transaction->date = Carbon::parse($dataJubelio->date);
                $transaction->type = $type;
                $transaction->adjustment = $dataJubelio->adjustment;
                $transaction->user_id = $dataJubelio->userId ?? Transaction::resolveJubelioCronUserId();
                $transaction->submit_type = Transaction::SUBMIT_TYPE_JUBELIO;
                $transaction->description = $dataJubelio->description ?? '';
                $transaction->notes = $dataJubelio->note ?? '';
                $transaction->invoice = $dataJubelio->invoice;
                $transaction->due = null;
                $transaction->status = Transaction::STATUS_COMPLETED;

                if ($type === Transaction::TYPE_RETURN) {
                    $transaction->sender_id = $customer->id;
                    $transaction->sender_type = $customer->type;
                    $transaction->receiver_id = $warehouse->id;
                    $transaction->receiver_type = $warehouse->type;
                } else {
                    $transaction->sender_id = $warehouse->id;
                    $transaction->sender_type = $warehouse->type;
                    $transaction->receiver_id = $customer->id;
                    $transaction->receiver_type = $customer->type;
                }

                $transaction->save();

                $totalQty = 0;
                $subTotal = 0;

                foreach ($dataJubelio->addMoreInputFields as $item) {
                    TransactionDetail::create([
                        'transaction_id' => $transaction->id,
                        'date' => $transaction->date,
                        'transaction_type' => $type,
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

                $grandTotal = $subTotal + (float) $transaction->adjustment;
                $transaction->total = Transaction::signedAmount($type, $grandTotal);
                $transaction->total_items = $totalQty;
                $transaction->save();

                $this->transactionService->handleTransaction($transaction);

                return [
                    'status' => '200',
                    'message' => 'ok',
                    'transaction_id' => $transaction->id,
                ];
            });
        } catch (\Exception $e) {
            return [
                'status' => '422',
                'message' => $e->getMessage(),
            ];
        }
    }

    protected function markSkipped(Jubelioorder $order, int $runCount, string $reason, ?int $executedByUserId): void
    {
        $order->update([
            'run_count' => $runCount,
            'error_type' => JubelioOrderSyncStatus::ERROR_SKIPPED,
            'error' => $reason,
            'stock_error_items' => null,
            'status' => 2,
            'execute_by' => $executedByUserId ?? 0,
        ]);
    }

    protected function markDuplicate(Jubelioorder $order, int $runCount, ?int $executedByUserId): void
    {
        $order->update([
            'run_count' => $runCount,
            'error_type' => JubelioOrderSyncStatus::ERROR_DUPLICATE,
            'error' => 'Transaction sudah ada',
            'stock_error_items' => null,
            'status' => 2,
            'execute_by' => $executedByUserId ?? 0,
        ]);
    }

    /**
     * Another Jubelio SELL queue row already finished success for this invoice (no txn yet).
     */
    protected function jubelioQueueSellInvoiceTaken(string $invoice, int $jubelioOrderId): bool
    {
        return $this->marketplaceSellPostGuard->invoiceTaken($invoice, $jubelioOrderId);
    }
}
