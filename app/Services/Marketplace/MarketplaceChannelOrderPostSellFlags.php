<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use Illuminate\Support\Facades\Schema;

/**
 * Denormalized post-sell KPI flags on marketplace_channel_orders (indexed COUNT path).
 */
class MarketplaceChannelOrderPostSellFlags
{
    public function __construct(
        private OmnichannelPostSellStatsScope $statsScope,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')
            && Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{post_sell_shipped: bool, has_sell_invoice: bool}
     */
    public function computeFromAttributes(array $attributes): array
    {
        $order = new MarketplaceChannelOrder;
        $order->forceFill($attributes);
        if (isset($attributes['id'])) {
            $order->exists = true;
        }

        return $this->computeForOrder($order);
    }

    /**
     * @return array{post_sell_shipped: bool, has_sell_invoice: bool}
     */
    public function computeForOrder(MarketplaceChannelOrder $order): array
    {
        return [
            'post_sell_shipped' => $this->statsScope->orderInScope($order),
            'has_sell_invoice' => $this->orderHasSellInvoice($order),
        ];
    }

    public function applyToModel(MarketplaceChannelOrder $order): void
    {
        if (! $this->columnsReady()) {
            return;
        }

        $flags = $this->computeForOrder($order);
        $order->post_sell_shipped = $flags['post_sell_shipped'];
        $order->has_sell_invoice = $flags['has_sell_invoice'];
    }

    /**
     * After a SELL transaction is written, refresh has_sell_invoice for matching channel orders.
     *
     * @return list<array{id: int, before: array<string, mixed>}>
     */
    public function refreshHasSellInvoiceForExpectedInvoice(string $invoice): array
    {
        if (! $this->columnsReady()
            || ! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            return [];
        }

        $invoice = trim($invoice);
        if ($invoice === '') {
            return [];
        }

        $hasSell = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $invoice)
            ->exists();

        $changed = [];

        MarketplaceChannelOrder::query()
            ->where('expected_sell_invoice', $invoice)
            ->orderBy('id')
            ->chunkById(200, function ($orders) use ($hasSell, &$changed): void {
                /** @var MarketplaceChannelOrder $order */
                foreach ($orders as $order) {
                    $before = $order->getAttributes();
                    $current = (bool) ($before['has_sell_invoice'] ?? false);
                    if ($current === $hasSell) {
                        continue;
                    }

                    MarketplaceChannelOrder::query()
                        ->whereKey($order->id)
                        ->update(['has_sell_invoice' => $hasSell]);

                    $changed[] = [
                        'id' => (int) $order->id,
                        'before' => $before,
                    ];
                }
            });

        return $changed;
    }

    private function orderHasSellInvoice(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            return false;
        }

        $invoice = trim((string) ($order->expected_sell_invoice ?? ''));
        if ($invoice === '') {
            return false;
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $invoice)
            ->exists();
    }
}