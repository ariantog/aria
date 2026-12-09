<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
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
    ) {}

    public function rejectReason(MarketplaceChannelOrder $order): ?string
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
        if (! $this->eligibility->passesRollingWindow($order)) {
            return 'Order di luar rolling window.';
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

        if ($this->eligibility->alreadyPosted($order)) {
            return 'Transaksi retur sudah ada.';
        }

        $customerId = $this->customerResolver->customerIdForOrder($order);
        if ($customerId <= 0) {
            return 'Customer channel tidak ditemukan untuk gudang.';
        }

        $rawLines = $this->lineResolver->linesForOrder($order);
        if ($rawLines === []) {
            return 'Baris item tidak ditemukan (shadow/reservasi).';
        }

        $matched = $this->itemMatcher->match((string) $order->channel, $rawLines, (string) ($order->shop_ref ?? ''));
        if ($matched['error'] !== null) {
            return $matched['error'];
        }

        return null;
    }

    public function canOffer(MarketplaceChannelOrder $order): bool
    {
        $status = $this->workflow->workflowStatus($order);
        if (! in_array($status, [
            OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION,
            OmnichannelMarketplaceReturnWorkflow::STATUS_VERIFIED,
        ], true)) {
            return false;
        }

        return $this->rejectReason($order) === null;
    }

    /**
     * @return array{success: bool, message: string, prefill?: array<string, mixed>}
     */
    public function build(MarketplaceChannelOrder $order): array
    {
        $reject = $this->rejectReason($order);
        if ($reject !== null) {
            return ['success' => false, 'message' => $reject];
        }

        $warehouseId = (int) $order->aria_warehouse_id;
        $customerId = $this->customerResolver->customerIdForOrder($order);
        $sellInvoice = $this->eligibility->resolveLinkedSellInvoice($order);

        $rawLines = $this->lineResolver->linesForOrder($order);
        $matched = $this->itemMatcher->match((string) $order->channel, $rawLines, (string) ($order->shop_ref ?? ''));
        if ($matched['error'] !== null) {
            return ['success' => false, 'message' => $matched['error']];
        }

        $sellPriced = $this->returnSellPricing->applyLinkedSell($sellInvoice, $matched['items']);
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
                'invoice' => $sellInvoice,
                'date' => $date,
                'note' => $note,
                'discount_percent' => $discountPercent,
                'adjustment' => $adjustment,
                'items' => $prefillItems,
                'omnichannel_return_order_id' => (int) $order->id,
            ],
        ];
    }
}