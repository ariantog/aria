<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use Carbon\Carbon;

/**
 * Manual partial RETURN entry from a marketplace return row (transaction create form).
 *
 * Not offered when the row is posted/dismissed, linked SELL is missing, RETURN already exists,
 * lines cannot be resolved, or warehouse/customer mapping is missing (same sell-invoice rules as Verify).
 * Does not require physical verify — ops may enter only the SKUs that arrived.
 */
class OmnichannelReturnPartialPrefillService
{
    public function __construct(
        private OmnichannelPostReturnEligibility $eligibility,
        private OmnichannelMarketplaceCustomerResolver $customerResolver,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private OmnichannelReturnSellPricing $returnSellPricing,
        private MarketplaceReturnPostGuard $returnPostGuard,
        private OmnichannelMarketplaceReturnWorkflow $workflow,
        private OmnichannelReturnMarketplaceQtyAligner $returnQtyAligner,
    ) {}

    /**
     * @param  bool  $allowLiveMarketplaceApi  false on the Returns list: a list never calls the marketplace, so
     *                                         the lines come from stored data (or the linked sale). The click
     *                                         itself ({@see build()}) still checks with the marketplace.
     */
    public function rejectReason(MarketplaceChannelOrder $order, bool $allowLiveMarketplaceApi = true): ?string
    {
        $status = $this->workflow->workflowStatus($order);
        if (in_array($status, [
            OmnichannelMarketplaceReturnWorkflow::STATUS_POSTED,
            OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED,
        ], true)) {
            return null;
        }

        if (! $this->eligibility->passesChannelAllowlist($order)) {
            return 'Channel tidak diizinkan untuk native return.';
        }
        if (! $this->eligibility->passesReturnGate($order)) {
            return 'Order belum memenuhi gate return/cancelled.';
        }
        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return 'Gudang Aria belum dipetakan.';
        }

        $canonicalSellInvoice = $this->eligibility->resolveSellInvoice($order);
        if (! $this->returnPostGuard->linkedSellExistsForOrder($order, $canonicalSellInvoice)) {
            return 'Invoice jual tidak ditemukan.';
        }

        $linkedSellInvoice = $this->eligibility->resolveLinkedSellInvoice($order);
        $returnInvoice = $this->returnPostGuard->resolveReturnInvoice($linkedSellInvoice);
        if ((int) ($order->posted_return_transaction_id ?? 0) > 0
            || $this->returnPostGuard->shouldSkipNativeReturnPost($order, $linkedSellInvoice, $returnInvoice)) {
            return 'Transaksi retur sudah ada.';
        }

        $customerId = $this->customerResolver->customerIdForOrder($order);
        if ($customerId <= 0) {
            return 'Customer channel tidak ditemukan untuk gudang.';
        }

        $matched = $this->resolveMatchedItems($order, $allowLiveMarketplaceApi);
        if ($matched['error'] !== null) {
            return $matched['error'];
        }

        return null;
    }

    /**
     * Order detail entry: SELL must exist; marketplace return gate is not required.
     */
    public function rejectReasonForOrderDetailEntry(MarketplaceChannelOrder $order): ?string
    {
        if (! $this->eligibility->passesChannelAllowlist($order)) {
            return 'Channel tidak diizinkan untuk native return.';
        }
        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return 'Gudang Aria belum dipetakan.';
        }

        $canonicalSellInvoice = $this->eligibility->resolveSellInvoice($order);
        if (! $this->returnPostGuard->linkedSellExistsForOrder($order, $canonicalSellInvoice)) {
            return 'Invoice jual tidak ditemukan.';
        }

        $linkedSellInvoice = $this->eligibility->resolveLinkedSellInvoice($order);
        $returnInvoice = $this->returnPostGuard->resolveReturnInvoice($linkedSellInvoice);
        if ((int) ($order->posted_return_transaction_id ?? 0) > 0
            || $this->returnPostGuard->shouldSkipNativeReturnPost($order, $linkedSellInvoice, $returnInvoice)) {
            return 'Transaksi retur sudah ada.';
        }

        $customerId = $this->customerResolver->customerIdForOrder($order);
        if ($customerId <= 0) {
            return 'Customer channel tidak ditemukan untuk gudang.';
        }

        $matched = $this->resolveMatchedItems($order);
        if ($matched['error'] !== null) {
            return $matched['error'];
        }

        return null;
    }

    /**
     * Partial manual entry blocks only when this native row is already posted — not when another
     * RETURN exists on the linked sell (ops remove lines in the form).
     */
    private function partialNativeWorkflowBlocks(MarketplaceChannelOrder $order): bool
    {
        if ((int) ($order->posted_return_transaction_id ?? 0) > 0) {
            return true;
        }

        return $this->workflow->workflowStatus($order) === OmnichannelMarketplaceReturnWorkflow::STATUS_POSTED;
    }

    public function shouldShowPartialAction(
        MarketplaceChannelOrder $order,
        bool $verifyColumnsReady,
        bool $canReturnTransaction,
        bool $sellExists,
        bool $returnAlreadySubmitted,
        bool $dismissed,
    ): bool {
        if (! $canReturnTransaction || ! $verifyColumnsReady || $dismissed) {
            return false;
        }

        if (! $sellExists || $returnAlreadySubmitted) {
            return false;
        }

        return true;
    }

    public function canOffer(MarketplaceChannelOrder $order): bool
    {
        return $this->rejectReason($order) === null;
    }

    /**
     * @return array{success: bool, message: string, prefill?: array<string, mixed>}
     */
    public function build(MarketplaceChannelOrder $order, bool $fromOrderDetail = false): array
    {
        $reject = $fromOrderDetail
            ? $this->rejectReasonForOrderDetailEntry($order)
            : $this->rejectReason($order);
        if ($reject !== null) {
            return ['success' => false, 'message' => $reject];
        }

        $warehouseId = (int) $order->aria_warehouse_id;
        $customerId = $this->customerResolver->customerIdForOrder($order);
        $sellInvoice = $this->eligibility->resolveLinkedSellInvoice($order);

        $matched = $this->resolveMatchedItems($order);
        if ($matched['error'] !== null) {
            return ['success' => false, 'message' => $matched['error']];
        }

        $sellPriced = $this->returnSellPricing->priceForReturn($order, $sellInvoice, $matched['items']);
        $matchedItems = $sellPriced['items'];
        $adjustment = $sellPriced['adjustment'];

        $customer = Addrbook::query()->findOrFail($customerId);
        $warehouse = Addrbook::query()->findOrFail($warehouseId);

        $itemIds = array_values(array_unique(array_map(
            static fn (array $row) => (int) ($row['itemId'] ?? 0),
            $matchedItems,
        )));
        $itemIds = array_values(array_filter($itemIds, static fn (int $id) => $id > 0));

        /** @var \Illuminate\Support\Collection<int, Item> $itemsById */
        $itemsById = Item::query()
            ->with(['warehouseItems'])
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $prefillItems = [];
        foreach ($matchedItems as $row) {
            $itemId = (int) ($row['itemId'] ?? 0);
            $item = $itemsById->get($itemId);
            if ($item === null) {
                continue;
            }

            $qty = (float) ($row['quantity'] ?? 0);
            $price = (float) ($row['price'] ?? 0);
            $subtotal = (float) ($row['subtotal'] ?? ($price * $qty));
            $gross = $qty * $price;
            $discountMoney = max(0.0, $gross - $subtotal);

            $prefillItems[] = [
                'item_id' => (string) $item->id,
                'code' => (string) $item->code,
                'name' => $item->getItemName(),
                'quantity' => $qty,
                'price' => $price,
                'discount' => $discountMoney,
                'subtotal' => $subtotal,
                'note' => '',
                'jubelio_item_id' => (int) ($item->jubelio_item_id ?? 0),
                'warehouse_item' => $item->warehouseItems->map(fn ($wi) => [
                    'warehouse_id' => (string) $wi->warehouse_id,
                    'quantity' => (float) $wi->quantity,
                ])->values()->all(),
            ];
        }

        if ($prefillItems === []) {
            return ['success' => false, 'message' => 'Tidak ada baris item yang bisa diprefill.'];
        }

        $sell = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $sellInvoice)
            ->orderByDesc('id')
            ->first();

        $discountPercent = $sell !== null ? (float) ($sell->discount ?? 0) : 0.0;

        $anchor = $order->last_event_at ?? $order->marketplace_ordered_at ?? now();
        $date = Carbon::parse($anchor)->toDateString();

        $orderRef = trim((string) $order->order_ref);
        $note = 'partial return'."\n".'omnichannel '.$orderRef;
        $returnInvoice = $this->returnPostGuard->resolveReturnInvoice($sellInvoice);

        return [
            'success' => true,
            'message' => '',
            'prefill' => [
                'sender_id' => (string) $customer->id,
                'sender' => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'ppn' => (bool) $customer->ppn,
                    'ppn_included' => $customer->resolvedPpnIncluded(),
                ],
                'receiver_id' => (string) $warehouse->id,
                'receiver' => [
                    'id' => $warehouse->id,
                    'name' => $warehouse->name,
                    'ppn' => (bool) $warehouse->ppn,
                    'ppn_included' => $warehouse->resolvedPpnIncluded(),
                ],
                'invoice' => $returnInvoice,
                'date' => $date,
                'note' => $note,
                'discount_percent' => $discountPercent,
                'adjustment' => $adjustment,
                'items' => $prefillItems,
                'omnichannel_return_order_id' => (int) $order->id,
            ],
        ];
    }

    /**
     * @return array{error: ?string, items: list<array<string, mixed>>}
     */
    private function resolveMatchedItems(MarketplaceChannelOrder $order, bool $allowLiveMarketplaceApi = true): array
    {
        $rawLines = $this->lineResolver->linesForOrder($order, $allowLiveMarketplaceApi);
        if ($rawLines !== []) {
            $matched = $this->itemMatcher->match((string) $order->channel, $rawLines, (string) ($order->shop_ref ?? ''));
            if ($matched['error'] !== null) {
                return $matched;
            }

            $aligned = $this->returnQtyAligner->alignMatchedItems($order, $matched['items']);
            if ($aligned === []) {
                return ['error' => 'Tidak ada baris item retur yang cocok.', 'items' => []];
            }

            return [
                'error' => null,
                'items' => $aligned,
            ];
        }

        return $this->matchedItemsFromLinkedSell($order);
    }

    /**
     * When marketplace shadow/reservation lines are empty, build lines from linked SELL details.
     * Return payload / shadow qty (if any) overrides sell qty per SKU.
     *
     * @return array{error: ?string, items: list<array<string, mixed>>}
     */
    private function matchedItemsFromLinkedSell(MarketplaceChannelOrder $order): array
    {
        $sellInvoice = $this->eligibility->resolveLinkedSellInvoice($order);
        if ($sellInvoice === '') {
            return ['error' => 'Baris item tidak ditemukan (shadow/reservasi).', 'items' => []];
        }

        $sell = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $sellInvoice)
            ->orderByDesc('id')
            ->first();

        if ($sell === null) {
            return ['error' => 'Baris item tidak ditemukan (shadow/reservasi).', 'items' => []];
        }

        $details = TransactionDetail::query()
            ->where('transaction_id', $sell->id)
            ->get();

        if ($details->isEmpty()) {
            return ['error' => 'Baris item tidak ditemukan (shadow/reservasi).', 'items' => []];
        }

        $itemIds = $details->pluck('item_id')->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values()->all();
        /** @var \Illuminate\Support\Collection<int, Item> $itemsById */
        $itemsById = Item::query()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        $items = [];
        foreach ($details as $detail) {
            $itemId = (int) $detail->item_id;
            $item = $itemsById->get($itemId);
            if ($item === null) {
                continue;
            }

            $sellQty = abs((float) $detail->quantity);
            if ($sellQty <= 0) {
                continue;
            }

            $unit = abs((float) $detail->total) / $sellQty;
            $lineSubtotal = round($unit * $sellQty, 2);

            $items[] = [
                'itemId' => $itemId,
                'code' => (string) $item->code,
                'quantity' => $sellQty,
                'price' => $unit,
                'subtotal' => $lineSubtotal,
            ];
        }

        $items = $this->returnQtyAligner->alignMatchedItems($order, $items);

        if ($items === []) {
            return ['error' => 'Baris item tidak ditemukan (shadow/reservasi).', 'items' => []];
        }

        return ['error' => null, 'items' => $items];
    }
}
