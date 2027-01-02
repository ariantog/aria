<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Support\OmnichannelChannelOrderDetailUrl;
use Illuminate\Support\Facades\Schema;

/**
 * The marketplace order a transaction was made for, for the link on the transaction page.
 *
 * The order is read from the invoice number, never from marketplace_channel_orders.posted_transaction_id:
 * that column is set back to 0 when the order expects another invoice (a TikTok sale posted as
 * TT-{order}-{store id} under another store id), and it has no index. The order number in the invoice is
 * looked up on the unique (channel, order_ref) key, so a link is only given for an order Aria holds.
 */
class TransactionMarketplaceOrderLink
{
    private const CHANNEL_SHOPEE = MarketplaceWebhookRecorder::CHANNEL_SHOPEE;

    private const CHANNEL_TIKTOK = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;

    public function __construct(private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix) {}

    /**
     * @return array{channel: string, channel_label: string, order_ref: string, url: string}|null
     */
    public function forTransaction(Transaction $transaction): ?array
    {
        $candidates = $this->orderCandidates($transaction);
        if ($candidates === [] || ! Schema::hasTable('marketplace_channel_orders')) {
            return null;
        }

        $orders = MarketplaceChannelOrder::query()
            ->where(function ($query) use ($candidates): void {
                foreach ($candidates as [$channel, $orderRef]) {
                    $query->orWhere(function ($pair) use ($channel, $orderRef): void {
                        $pair->where('channel', $channel)->where('order_ref', $orderRef);
                    });
                }
            })
            ->get(['id', 'channel', 'order_ref', 'commerce_platform']);

        foreach ($candidates as [$channel, $orderRef]) {
            foreach ($orders as $order) {
                if (strtolower((string) $order->channel) !== $channel
                    || strcasecmp((string) $order->order_ref, $orderRef) !== 0) {
                    continue;
                }

                $url = OmnichannelChannelOrderDetailUrl::pageUrl(
                    $channel,
                    (string) $order->order_ref,
                    $order->commerce_platform,
                );
                if ($url === null) {
                    continue;
                }

                return [
                    'channel' => $channel,
                    'channel_label' => $this->channelLabel($channel, $order->commerce_platform),
                    'order_ref' => (string) $order->order_ref,
                    'url' => $url,
                ];
            }
        }

        return null;
    }

    /**
     * Order numbers the transaction's invoice can stand for, most exact first.
     *
     * @return list<array{0: string, 1: string}> [channel, order_ref]
     */
    private function orderCandidates(Transaction $transaction): array
    {
        $invoice = trim((string) $transaction->invoice);

        $candidates = match ((int) $transaction->type) {
            Transaction::TYPE_SELL => $this->fromSellInvoice($invoice, bareOrderNumber: true),
            // A return is RT-{sell invoice} (Verify, hand-typed prefill) or SR-{sell invoice} / the sell
            // invoice in the description (Jubelio cron).
            Transaction::TYPE_RETURN => array_merge(
                $this->fromSellInvoice($this->withoutReturnPrefix($invoice), bareOrderNumber: true),
                $this->fromSellInvoice(trim((string) $transaction->description), bareOrderNumber: false),
            ),
            Transaction::TYPE_MOVE => $this->fromFlexiMoveInvoice($invoice),
            default => [],
        };

        $unique = [];
        foreach ($candidates as $candidate) {
            $unique[$candidate[0].'|'.strtoupper($candidate[1])] ??= $candidate;
        }

        return array_values($unique);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function fromSellInvoice(string $invoice, bool $bareOrderNumber): array
    {
        if (! $this->looksLikeOrderNumber($invoice)) {
            return [];
        }

        if (preg_match('/^([A-Za-z]+)-(.+)$/', $invoice, $matches) === 1) {
            $prefix = strtoupper($matches[1]);
            $channel = match (true) {
                in_array($prefix, ['TT', 'TP'], true) => self::CHANNEL_TIKTOK,
                in_array($prefix, $this->shopeeInvoicePrefix->allKnownPrefixes(), true) => self::CHANNEL_SHOPEE,
                default => null,
            };

            if ($channel !== null) {
                $candidates = [[$channel, $matches[2]]];
                // Jubelio-style invoice: {prefix}-{order number}-{jubelio store id}.
                if (preg_match('/^(.+)-\d+$/', $matches[2], $withoutStore) === 1) {
                    $candidates[] = [$channel, $withoutStore[1]];
                }

                return $candidates;
            }
        }

        // No channel prefix: a sale typed under the order number itself.
        return $bareOrderNumber
            ? [[self::CHANNEL_TIKTOK, $invoice], [self::CHANNEL_SHOPEE, $invoice]]
            : [];
    }

    /**
     * The FLEXI moves of an order: FLEXI-STG-{order} (Minta AWB) and FLEXI-BACK-{order} (cancelled).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function fromFlexiMoveInvoice(string $invoice): array
    {
        foreach (['FLEXI-STG-', ShopeeFlexiStagingMoveBack::INVOICE_PREFIX] as $prefix) {
            if (stripos($invoice, $prefix) === 0 && $this->looksLikeOrderNumber(substr($invoice, strlen($prefix)))) {
                return [[self::CHANNEL_SHOPEE, substr($invoice, strlen($prefix))]];
            }
        }

        return [];
    }

    private function withoutReturnPrefix(string $invoice): string
    {
        return preg_match('/^(?:RT|SR)-(.+)$/i', $invoice, $matches) === 1 ? trim($matches[1]) : $invoice;
    }

    /** marketplace_channel_orders.order_ref holds one word of at most 64 characters. */
    private function looksLikeOrderNumber(string $value): bool
    {
        return $value !== '' && strlen($value) <= 64 && preg_match('/\s/', $value) !== 1;
    }

    private function channelLabel(string $channel, ?string $commercePlatform): string
    {
        if ($channel === self::CHANNEL_TIKTOK) {
            return strtoupper(trim((string) $commercePlatform)) === 'TOKOPEDIA' ? 'Tokopedia' : 'TikTok';
        }

        return 'Shopee';
    }
}
