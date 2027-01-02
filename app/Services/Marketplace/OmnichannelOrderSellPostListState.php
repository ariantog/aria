<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;

/**
 * Derives SELL column state on Omnichannel → Current orders (display only).
 */
class OmnichannelOrderSellPostListState
{
    public const STATE_POSTED = 'posted';

    public const STATE_LINKED = 'linked';

    public const STATE_JUBELIO_QUEUE = 'jubelio_queue';

    public const STATE_ELIGIBLE = 'eligible';

    public const STATE_BLOCKED = 'blocked';

    /** FLEXI sale that waits for Shopee (order completed, rupiah escrow): nothing for ops to fix. */
    public const STATE_WAITING = 'waiting';

    public function __construct(
        private OmnichannelPostSellEligibility $eligibility,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelPostSellBlockEvaluator $blockEvaluator,
    ) {}

    /**
     * @param  array<string, Transaction>  $txnsByInvoice
     * @param  array<string, bool>  $jubelioBlocksByInvoice
     * @return array{
     *     state: string,
     *     posted: bool,
     *     posted_transaction_id: ?int,
     *     invoice: string,
     *     submit_type_label: ?string,
     *     reject_reason: ?string,
     * }
     */
    public function resolve(
        MarketplaceChannelOrder $order,
        ?Transaction $prefetchedTxn = null,
        array $txnsByInvoice = [],
        array $jubelioBlocksByInvoice = [],
        ?array $linkedInvoicesByOrderId = null,
        array $txnsById = [],
    ): array {
        $postedId = (int) ($order->posted_transaction_id ?? 0);
        $invoice = $this->eligibility->resolveInvoice($order);

        $txn = $prefetchedTxn;
        if ($txn === null && $invoice !== '' && isset($txnsByInvoice[$invoice])) {
            $txn = $txnsByInvoice[$invoice];
        }
        $txnId = $txn?->id;
        if ($txn === null && $postedId > 0) {
            $txn = $txnsById[$postedId] ?? Transaction::query()->find($postedId);
            $txnId = $txn?->id ?? $postedId;
        }

        $linkedInvoice = null;
        if ($txn === null && $postedId <= 0) {
            if ($linkedInvoicesByOrderId !== null && array_key_exists($order->id, $linkedInvoicesByOrderId)) {
                $linkedInvoice = $linkedInvoicesByOrderId[$order->id];
            } else {
                $linkedInvoice = $this->sellPostGuard->resolveExistingSellInvoice($order);
            }
            if ($linkedInvoice !== null && $linkedInvoice !== '') {
                if (isset($txnsByInvoice[$linkedInvoice])) {
                    $txn = $txnsByInvoice[$linkedInvoice];
                } else {
                    $txnId = $this->sellPostGuard->existingSellTransactionId($linkedInvoice);
                    if ($txnId !== null) {
                        $txn = $txnsById[$txnId] ?? Transaction::query()->find($txnId);
                    }
                }
                $txnId = $txn?->id ?? $txnId;
            }
        }

        if ($invoice !== '' && array_key_exists($invoice, $jubelioBlocksByInvoice)) {
            $jubelioBlocks = $jubelioBlocksByInvoice[$invoice];
        } else {
            $jubelioBlocks = $invoice !== ''
                && $this->sellPostGuard->jubelioQueueBlocksNative($invoice, $order->order_ref);
        }

        $blockReason = null;
        if ($postedId > 0) {
            $state = self::STATE_POSTED;
        } elseif ($txn !== null) {
            $state = self::STATE_LINKED;
        } elseif ($jubelioBlocks) {
            $state = self::STATE_JUBELIO_QUEUE;
        } else {
            $blockReason = $this->blockReasonFromStoredData($order);
            if ($blockReason === null) {
                $state = self::STATE_ELIGIBLE;
            } elseif (OmnichannelPostSellEligibility::flexiSaleIsWaiting($blockReason)) {
                $state = self::STATE_WAITING;
            } else {
                $state = self::STATE_BLOCKED;
            }
        }

        $rejectReason = in_array($state, [self::STATE_BLOCKED, self::STATE_WAITING], true)
            ? ($blockReason ?? $this->eligibility->rejectReason($order))
            : null;

        if ($rejectReason === OmnichannelPostSellEligibility::REJECT_SHIPPED_GATE) {
            $rejectReason .= ' Scan AWB, klik Sudah diserahkan kurir, atau tunggu status dikirim dari marketplace.';
        }

        if ($rejectReason === 'Transaction sudah ada.') {
            $existingInvoice = $this->sellPostGuard->resolveExistingSellInvoice($order);
            if ($existingInvoice !== null && $existingInvoice !== '') {
                $rejectReason = 'Transaction sudah ada. (invoice: '.$existingInvoice.')';
            }
        }

        $displayInvoice = $invoice;
        if ($linkedInvoice !== null && $linkedInvoice !== '' && $txn !== null) {
            $displayInvoice = $linkedInvoice;
        }

        return [
            'state' => $state,
            'posted' => in_array($state, [self::STATE_POSTED, self::STATE_LINKED], true),
            'posted_transaction_id' => $txnId > 0 ? $txnId : null,
            'invoice' => $displayInvoice,
            'submit_type_label' => $txn !== null
                ? Transaction::submitTypeLabel((int) $txn->submit_type)
                : null,
            'reject_reason' => $rejectReason,
        ];
    }

    /**
     * The list never asks the marketplace. When Aria stored no lines for a TikTok order, show what the last
     * background check, which may ask TikTok, decided.
     */
    private function blockReasonFromStoredData(MarketplaceChannelOrder $order): ?string
    {
        $reason = $this->blockEvaluator->primaryBlockReason($order, allowLiveMarketplaceApi: false);

        if ($reason !== OmnichannelPostSellBlockEvaluator::REJECT_NO_LINES
            || strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return $reason;
        }

        if ((bool) ($order->post_sell_kpi_eligible ?? false)) {
            return null;
        }

        return filled($order->post_sell_block_reason ?? null) ? (string) $order->post_sell_block_reason : $reason;
    }
}
