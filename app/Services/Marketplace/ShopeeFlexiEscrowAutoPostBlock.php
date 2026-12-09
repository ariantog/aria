<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Durable stop for FLEXI escrow auto-SELL (cron / poll / push) after ops deletes a posted SPMY-* marketplace sell.
 */
class ShopeeFlexiEscrowAutoPostBlock
{
    public const SKIP_REASON = 'Auto FLEXI escrow SELL diblokir setelah penghapusan transaksi manual — kosongkan flexi_escrow_post_blocked_at untuk izinkan cron.';

    public function __construct(
        private ShopeeSyncInvoicePrefix $invoicePrefix,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'flexi_escrow_post_blocked_at');
    }

    public function blockAfterDeletedSell(Transaction $transaction): void
    {
        if (! $this->columnsReady()) {
            return;
        }

        if ((int) $transaction->type !== Transaction::TYPE_SELL) {
            return;
        }

        if ((int) $transaction->submit_type !== Transaction::SUBMIT_TYPE_MARKETPLACE) {
            return;
        }

        $invoice = trim((string) $transaction->invoice);
        if ($invoice === '') {
            return;
        }

        $orderRef = $this->orderRefFromFlexiEscrowInvoice($invoice);
        if ($orderRef === null) {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->orderByDesc('id')
            ->first();

        if ($order === null) {
            return;
        }

        if (filled($order->flexi_escrow_post_blocked_at ?? null)) {
            return;
        }

        $now = Carbon::now();
        MarketplaceChannelOrder::query()->whereKey($order->id)->update([
            'flexi_escrow_post_blocked_at' => $now,
        ]);

        Log::info('FLEXI escrow auto-post blocked after manual sell delete', [
            'order_ref' => $orderRef,
            'invoice' => $invoice,
            'deleted_transaction_id' => (int) $transaction->id,
        ]);
    }

    public function isBlockedForOrderRef(string $orderRef): bool
    {
        if (! $this->columnsReady()) {
            return false;
        }

        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return false;
        }

        return MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->whereNotNull('flexi_escrow_post_blocked_at')
            ->exists();
    }

    public function skipReason(string $orderSn): ?string
    {
        return $this->isBlockedForOrderRef($orderSn) ? self::SKIP_REASON : null;
    }

    /**
     * @return list<string>
     */
    public function flexiInvoicePrefixes(): array
    {
        $domestic = strtoupper((string) config('shopee_flexi.domestic_prefix', 'SP'));
        $prefixes = array_map(
            static fn (string $p): string => strtoupper($p),
            $this->invoicePrefix->allKnownPrefixes(),
        );

        return array_values(array_filter(
            array_unique($prefixes),
            static fn (string $prefix): bool => $prefix !== '' && $prefix !== $domestic,
        ));
    }

    private function orderRefFromFlexiEscrowInvoice(string $invoice): ?string
    {
        $invoice = strtoupper(trim($invoice));
        if ($invoice === '') {
            return null;
        }

        foreach ($this->flexiInvoicePrefixes() as $prefix) {
            $needle = $prefix.'-';
            if (! str_starts_with($invoice, $needle)) {
                continue;
            }

            $orderRef = trim(substr($invoice, strlen($needle)));
            if ($orderRef !== '') {
                return $orderRef;
            }
        }

        return null;
    }
}