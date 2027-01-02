<?php

namespace App\Services\Marketplace;

use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Transaction;
use App\Services\WarehouseOnOrderService;
use Illuminate\Support\Facades\Schema;

/**
 * Shopee Jubelio-ingested SELL: release warehouse_item.on_order only when ingress opted into on_order pairing.
 *
 * Legacy queue placeholders (`shopee-push:`) and bare `SP-` invoices do not release — many rows never reserved on_order.
 * When {@see ShopeeJubelioQueuePrecreator::PLACEHOLDER_ON_ORDER_PREFIX} is used, or the webhook replaced the placeholder
 * but `marketplace_on_order_reservations` exist for the order ref, release on physical deduct.
 */
class ShopeeJubelioSellOnOrderRelease
{
    public function __construct(
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
    ) {}

    /**
     * Release warehouse on_order and consume matching reservation ledger rows for a marketplace sell line.
     */
    public function releaseOnOrderAndReservationLedgerForSellDetail(
        Transaction $transaction,
        int $warehouseId,
        int $itemId,
        float $deductQty,
    ): void {
        if ($deductQty <= 0) {
            return;
        }

        $submitType = (int) $transaction->submit_type;
        $invoice = (string) $transaction->invoice;

        if ($submitType !== Transaction::SUBMIT_TYPE_JUBELIO) {
            $this->consumeReservationLedgerForSellLineReturningQty(
                $invoice,
                $warehouseId,
                $itemId,
                $deductQty,
                (int) $transaction->getKey(),
            );
            if ($this->ledgerSync->ready()) {
                $this->ledgerSync->syncPair($warehouseId, $itemId);
            }

            return;
        }

        $consumed = $this->consumeReservationLedgerForSellLineReturningQty(
            $invoice,
            $warehouseId,
            $itemId,
            $deductQty,
            (int) $transaction->getKey(),
        );

        if ($consumed > 0) {
            if ($this->ledgerSync->ready()) {
                $this->ledgerSync->syncPair($warehouseId, $itemId);
            }

            return;
        }

        app(WarehouseOnOrderService::class)
            ->releaseOnPhysicalDeduct($warehouseId, $itemId, $deductQty);
    }

    /**
     * The order was already completed / cancelled at the marketplace when its SELL posted: no later event
     * cleans up rows the SELL lines did not match (other gudang or SKU), so do it now.
     */
    public function releaseLeftoversOfFinishedOrder(Transaction $transaction): void
    {
        $parsed = $this->parseMarketplaceSellInvoice(trim((string) $transaction->invoice));
        if ($parsed === null || ! $this->hasOnOrderReservationForInvoice((string) $transaction->invoice)) {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $parsed['channel'])
            ->where('order_ref', $parsed['order_ref'])
            ->first();
        if ($order === null) {
            return;
        }

        $finished = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status) === 'COMPLETED'
            || app(OmnichannelPostSellEligibility::class)->orderIsCancelled($order);
        if ($finished) {
            app(MarketplaceOnOrderCompletedRelease::class)->releaseForOrder($order);
        }
    }

    /**
     * Units the order behind this SELL invoice already took out of quantity for one gudang + item.
     * Stock checks before a SELL post add this to warehouse_item.quantity.
     */
    public function movedQtyForSellInvoice(string $invoice, int $warehouseId, int $itemId): float
    {
        $parsed = $this->parseMarketplaceSellInvoice(trim($invoice));
        if ($parsed === null) {
            return 0.0;
        }

        return app(MarketplaceOnOrderQtyMover::class)->movedForOrder(
            $parsed['channel'],
            $parsed['order_ref'],
            $warehouseId,
            $itemId,
        );
    }

    public function shouldReleaseForTransaction(Transaction $transaction): bool
    {
        if ((int) $transaction->type !== Transaction::TYPE_SELL) {
            return false;
        }

        $submitType = (int) $transaction->submit_type;
        if (! in_array($submitType, [
            Transaction::SUBMIT_TYPE_JUBELIO,
            Transaction::SUBMIT_TYPE_MARKETPLACE,
            Transaction::SUBMIT_TYPE_MANUAL,
        ], true)) {
            return false;
        }

        // Manual: a SELL typed in for a marketplace order ("Buat SELL manual") sells the same units.
        if ($submitType !== Transaction::SUBMIT_TYPE_JUBELIO) {
            return $this->hasOnOrderReservationForInvoice((string) $transaction->invoice);
        }

        $invoice = trim((string) ($transaction->invoice ?? ''));
        if ($invoice === '') {
            return false;
        }

        if (Schema::hasTable('jubelioorders')) {
            $queue = Jubelioorder::query()
                ->where('type', 'SELL')
                ->where('invoice', $invoice)
                ->first();

            if ($queue !== null) {
                if (ShopeeJubelioQueuePrecreator::isOnOrderPlaceholderJubelioOrderId($queue->jubelio_order_id)) {
                    return true;
                }

                if (ShopeeJubelioQueuePrecreator::isLegacyPlaceholderJubelioOrderId($queue->jubelio_order_id)) {
                    return $this->hasOnOrderReservationForInvoice($invoice);
                }

                if ((int) $queue->source === Jubelioorder::SOURCE_SHOPEE_PUSH) {
                    return $this->hasOnOrderReservationForInvoice($invoice);
                }

                return false;
            }
        }

        return $this->hasOnOrderReservationForInvoice($invoice);
    }

    /**
     * @deprecated Release is no longer inferred from invoice prefix alone; kept for tests / diagnostics.
     */
    public function invoiceLooksLikeShopeeMarketplace(string $invoice): bool
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return false;
        }

        $domestic = strtoupper((string) config('shopee_flexi.domestic_prefix', 'SP'));
        if (str_starts_with(strtoupper($invoice), $domestic.'-')) {
            return true;
        }

        foreach (array_keys(config('shopee_flexi.flexi_prefixes', [])) as $prefix) {
            $prefix = strtoupper(trim((string) $prefix));
            if ($prefix !== '' && str_starts_with(strtoupper($invoice), $prefix.'-')) {
                return true;
            }
        }

        return false;
    }

    private function consumeReservationLedgerForSellLineReturningQty(
        string $invoice,
        int $warehouseId,
        int $itemId,
        float $consumedQty,
        ?int $transactionId = null,
    ): float {
        if ($consumedQty <= 0 || ! Schema::hasTable('marketplace_on_order_reservations')) {
            return 0.0;
        }

        $parsed = $this->parseMarketplaceSellInvoice(trim($invoice));
        if ($parsed === null) {
            return 0.0;
        }

        $reservation = MarketplaceOnOrderReservation::query()
            ->where('channel', $parsed['channel'])
            ->where('order_ref', $parsed['order_ref'])
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->first();

        if ($reservation === null) {
            return 0.0;
        }

        $ledgerQty = (float) $reservation->qty;
        $apply = min($consumedQty, $ledgerQty);

        // History: these units go back to quantity because the SELL deducts them in this same posting.
        MarketplaceOnOrderMoveHistory::within(
            MarketplaceOnOrderMove::REASON_SOLD,
            function () use ($reservation, $apply, $ledgerQty): void {
                if ($apply >= $ledgerQty - 0.0001) {
                    $reservation->delete();

                    return;
                }

                $reservation->update(['qty' => $ledgerQty - $apply]);
            },
            $transactionId,
        );

        return $apply;
    }

    private function hasOnOrderReservationForInvoice(string $invoice): bool
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return false;
        }

        $invoice = trim($invoice);
        if ($invoice === '') {
            return false;
        }

        $parsed = $this->parseMarketplaceSellInvoice($invoice);
        if ($parsed === null) {
            return false;
        }

        return MarketplaceOnOrderReservation::query()
            ->where('channel', $parsed['channel'])
            ->where('order_ref', $parsed['order_ref'])
            ->exists();
    }

    /**
     * @return array{channel: string, order_ref: string}|null
     */
    private function parseMarketplaceSellInvoice(string $invoice): ?array
    {
        $orderRef = $this->orderRefFromShopeeInvoice($invoice);
        if ($orderRef !== null) {
            return [
                'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                'order_ref' => $orderRef,
            ];
        }

        $tikTokOrderRef = $this->orderRefFromTikTokInvoice($invoice);
        if ($tikTokOrderRef !== null) {
            return [
                'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
                'order_ref' => $tikTokOrderRef,
            ];
        }

        return null;
    }

    private function orderRefFromTikTokInvoice(string $invoice): ?string
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return null;
        }

        foreach (['TT', 'TP'] as $prefix) {
            $quoted = preg_quote($prefix, '/');
            if (preg_match('/^'.$quoted.'-(.+)$/i', $invoice, $matches) !== 1) {
                continue;
            }

            $rest = trim($matches[1]);
            if ($rest === '') {
                continue;
            }

            // Jubelio-style suffix: TT-{order_ref}-{jubelio_store_id}
            if (preg_match('/^(.+)-(\d+)$/', $rest, $suffix) === 1 && trim($suffix[1]) !== '') {
                return trim($suffix[1]);
            }

            return $rest;
        }

        return null;
    }

    private function orderRefFromShopeeInvoice(string $invoice): ?string
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return null;
        }

        foreach ($this->shopeeInvoicePrefix->allKnownPrefixes() as $prefix) {
            $quoted = preg_quote($prefix, '/');
            if (preg_match('/^'.$quoted.'-(.+)$/i', $invoice, $matches) === 1) {
                $orderSn = trim($matches[1]);

                return $orderSn !== '' ? $orderSn : null;
            }
        }

        return null;
    }
}
