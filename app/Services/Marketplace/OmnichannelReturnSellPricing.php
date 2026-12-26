<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\TransactionDetail;

/**
 * Price native RETURN lines from the linked SELL transaction (not raw marketplace line amounts).
 */
class OmnichannelReturnSellPricing
{
    public function __construct(
        private OmnichannelPostSellPlatformTotalResolver $platformTotalResolver,
    ) {}

    /**
     * Linked SELL repricing, then buyer-paid fallbacks when cancelled/zero line amounts would post RETURN at 0.
     *
     * @param  list<array{itemId: int, code: string, quantity: float, price: float, subtotal: float}>  $matchedItems
     * @return array{items: list<array{itemId: int, code: string, quantity: float, price: float, subtotal: float}>, adjustment: float}
     */
    public function priceForReturn(MarketplaceChannelOrder $order, string $sellInvoice, array $matchedItems): array
    {
        $priced = $this->applyLinkedSell($sellInvoice, $matchedItems);

        return $this->ensureNonZeroPayable($order, $sellInvoice, $priced);
    }

    /**
     * @param  list<array{itemId: int, code: string, quantity: float, price: float, subtotal: float}>  $matchedItems
     * @return array{items: list<array{itemId: int, code: string, quantity: float, price: float, subtotal: float}>, adjustment: float}
     */
    public function applyLinkedSell(string $sellInvoice, array $matchedItems): array
    {
        if ($matchedItems === []) {
            return ['items' => [], 'adjustment' => 0.0];
        }

        $sellInvoice = trim($sellInvoice);
        if ($sellInvoice === '') {
            return ['items' => $matchedItems, 'adjustment' => 0.0];
        }

        $sell = $this->findSell($sellInvoice);
        if ($sell === null) {
            return ['items' => $matchedItems, 'adjustment' => 0.0];
        }

        $sellDetails = TransactionDetail::query()
            ->where('transaction_id', $sell->id)
            ->get();

        if ($sellDetails->isEmpty()) {
            return ['items' => $matchedItems, 'adjustment' => 0.0];
        }

        /** @var array<int, TransactionDetail> $detailByItemId */
        $detailByItemId = [];
        foreach ($sellDetails as $detail) {
            $itemId = (int) $detail->item_id;
            if ($itemId <= 0) {
                continue;
            }
            if (! isset($detailByItemId[$itemId])) {
                $detailByItemId[$itemId] = $detail;
            }
        }

        $repriced = [];
        foreach ($matchedItems as $row) {
            $itemId = (int) ($row['itemId'] ?? 0);
            $qty = (float) ($row['quantity'] ?? 0);
            $detail = $detailByItemId[$itemId] ?? null;

            if ($detail === null || $qty <= 0) {
                $repriced[] = $row;

                continue;
            }

            $detailQty = (float) $detail->quantity;
            $unit = $detailQty > 0
                ? (float) $detail->total / $detailQty
                : (float) $detail->price;

            $lineSubtotal = round($unit * $qty, 2);

            $repriced[] = [
                'itemId' => $itemId,
                'code' => (string) ($row['code'] ?? ''),
                'quantity' => $qty,
                'price' => $detailQty > 0 ? round($unit, 2) : (float) $detail->price,
                'subtotal' => $lineSubtotal,
            ];
        }

        $sellSubtotal = (float) $sellDetails->sum(fn (TransactionDetail $d) => (float) $d->total);
        $returnSubtotal = (float) collect($repriced)->sum('subtotal');
        $sellAdjustment = (float) ($sell->adjustment ?? 0);

        $adjustment = 0.0;
        if ($sellSubtotal > 0 && $returnSubtotal > 0 && $sellAdjustment !== 0.0) {
            $adjustment = round($sellAdjustment * ($returnSubtotal / $sellSubtotal), 2);
        } elseif ($returnSubtotal <= 0.009 && $sellSubtotal <= 0.009 && abs($sellAdjustment) > 0.009) {
            $adjustment = $sellAdjustment;
        }

        return ['items' => $repriced, 'adjustment' => $adjustment];
    }

    /**
     * @param  array{items: list<array{itemId: int, code: string, quantity: float, price: float, subtotal: float}>, adjustment: float}  $priced
     * @return array{items: list<array{itemId: int, code: string, quantity: float, price: float, subtotal: float}>, adjustment: float}
     */
    private function ensureNonZeroPayable(MarketplaceChannelOrder $order, string $sellInvoice, array $priced): array
    {
        $items = $priced['items'];
        $adjustment = $priced['adjustment'];
        $subtotal = (float) collect($items)->sum('subtotal');

        if ($subtotal + $adjustment > 0.009) {
            return $priced;
        }

        $allowLiveApi = (bool) config('marketplace.post_sell.fetch_tiktok_lines_on_post', true);
        $platformTotal = $this->platformTotalResolver->totalAmountForOrder($order, $allowLiveApi);
        if ($platformTotal !== null && $platformTotal > 0.009) {
            return [
                'items' => $items,
                'adjustment' => OmnichannelPostSellPlatformTotalResolver::adjustmentForPlatformTotal($platformTotal, $items),
            ];
        }

        $sell = $this->findSell($sellInvoice);
        if ($sell !== null) {
            $sellPayable = abs((float) $sell->total);
            $sellAdjustment = (float) ($sell->adjustment ?? 0);
            if ($sellPayable > 0.009) {
                $adjustment = abs($sellAdjustment) > 0.009
                    ? $sellAdjustment
                    : OmnichannelPostSellPlatformTotalResolver::adjustmentForPlatformTotal($sellPayable, $items);

                return ['items' => $items, 'adjustment' => $adjustment];
            }
        }

        return $priced;
    }

    private function findSell(string $sellInvoice): ?Transaction
    {
        $sellInvoice = trim($sellInvoice);
        if ($sellInvoice === '') {
            return null;
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $sellInvoice)
            ->orderByDesc('id')
            ->first();
    }
}