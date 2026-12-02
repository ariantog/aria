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
        private OmnichannelPostSellStatsClassifier $classifier,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')
            && Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice');
    }

    public function kpiColumnsReady(): bool
    {
        return $this->columnsReady()
            && Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_error');
    }

    public function opsBucketColumnReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code');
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
     * @return array{
     *     post_sell_shipped: bool,
     *     has_sell_invoice: bool,
     *     native_marketplace_posted?: bool,
     *     post_sell_kpi_eligible?: bool,
     *     post_sell_kpi_error?: bool,
     *     ops_bucket_code?: ?string,
     * }
     */
    public function computeForOrder(MarketplaceChannelOrder $order): array
    {
        $postSellShipped = $this->statsScope->orderInScope($order);
        $flags = [
            'post_sell_shipped' => $postSellShipped,
            'has_sell_invoice' => $this->orderHasSellInvoice($order),
        ];

        if ($this->opsBucketColumnReady()) {
            $flags['ops_bucket_code'] = $this->opsBucket->resolveOpsBucketCodeForOrder($order);
        }

        if (! $this->kpiColumnsReady()) {
            return $flags;
        }

        $nativePosted = false;
        $eligible = false;
        $error = false;

        if ($postSellShipped) {
            $bucket = $this->classifier->classify($order);
            match ($bucket) {
                OmnichannelPostSellStatsClassifier::BUCKET_POSTED => $nativePosted = true,
                OmnichannelPostSellStatsClassifier::BUCKET_ELIGIBLE => $eligible = true,
                OmnichannelPostSellStatsClassifier::BUCKET_ERROR => $error = true,
                default => null,
            };
        }

        $flags['native_marketplace_posted'] = $nativePosted;
        $flags['post_sell_kpi_eligible'] = $eligible;
        $flags['post_sell_kpi_error'] = $error;

        return $flags;
    }

    public function applyToModel(MarketplaceChannelOrder $order): void
    {
        if (! $this->columnsReady()) {
            return;
        }

        $flags = $this->computeForOrder($order);
        $order->post_sell_shipped = $flags['post_sell_shipped'];
        $order->has_sell_invoice = $flags['has_sell_invoice'];

        if (isset($flags['ops_bucket_code'])) {
            $order->ops_bucket_code = $flags['ops_bucket_code'];
        }

        if ($this->kpiColumnsReady()) {
            $order->native_marketplace_posted = $flags['native_marketplace_posted'] ?? false;
            $order->post_sell_kpi_eligible = $flags['post_sell_kpi_eligible'] ?? false;
            $order->post_sell_kpi_error = $flags['post_sell_kpi_error'] ?? false;
        }
    }

    /**
     * After a SELL transaction is written, refresh has_sell_invoice for matching channel orders.
     */
    public function refreshHasSellInvoiceForExpectedInvoice(string $invoice): int
    {
        if (! $this->columnsReady()
            || ! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
            return 0;
        }

        $invoice = trim($invoice);
        if ($invoice === '') {
            return 0;
        }

        $hasSell = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $invoice)
            ->exists();

        $query = MarketplaceChannelOrder::query()->where('expected_sell_invoice', $invoice);

        if (! $this->kpiColumnsReady() && ! $this->opsBucketColumnReady()) {
            return $query->update(['has_sell_invoice' => $hasSell]);
        }

        $updated = 0;
        foreach ($query->cursor() as $order) {
            $order->has_sell_invoice = $hasSell;
            $next = $this->computeForOrder($order);
            $patch = ['has_sell_invoice' => $hasSell];
            if ($this->kpiColumnsReady()) {
                $patch['native_marketplace_posted'] = $next['native_marketplace_posted'] ?? false;
                $patch['post_sell_kpi_eligible'] = $next['post_sell_kpi_eligible'] ?? false;
                $patch['post_sell_kpi_error'] = $next['post_sell_kpi_error'] ?? false;
            }
            if ($this->opsBucketColumnReady()) {
                $patch['ops_bucket_code'] = $next['ops_bucket_code'] ?? null;
            }

            MarketplaceChannelOrder::query()->whereKey($order->id)->update($patch);
            $updated++;
        }

        return $updated;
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