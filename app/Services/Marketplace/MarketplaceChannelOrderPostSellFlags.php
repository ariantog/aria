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
        private OmnichannelPostSellEligibility $eligibility,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelSellPostOrderFilter $sellPostOrderFilter,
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
            $bucket = $this->kpiBucketForOrder($order);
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
        $recomputeKpi = $this->kpiColumnsReady() || $this->opsBucketColumnReady();

        MarketplaceChannelOrder::query()
            ->where('expected_sell_invoice', $invoice)
            ->orderBy('id')
            ->chunkById(200, function ($orders) use ($hasSell, $recomputeKpi, &$changed): void {
                /** @var MarketplaceChannelOrder $order */
                foreach ($orders as $order) {
                    $before = $order->getAttributes();
                    $current = (bool) ($before['has_sell_invoice'] ?? false);
                    $needsHasSellUpdate = $current !== $hasSell;

                    if (! $needsHasSellUpdate && ! $recomputeKpi) {
                        continue;
                    }

                    if ($recomputeKpi) {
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
                    } elseif ($needsHasSellUpdate) {
                        MarketplaceChannelOrder::query()
                            ->whereKey($order->id)
                            ->update(['has_sell_invoice' => $hasSell]);
                    }

                    if ($needsHasSellUpdate) {
                        $changed[] = [
                            'id' => (int) $order->id,
                            'before' => $before,
                        ];
                    }
                }
            });

        return $changed;
    }

    /**
     * Mirror {@see OmnichannelPostSellStatsClassifier::classify()} without circular DI.
     *
     * @return OmnichannelPostSellStatsClassifier::BUCKET_*|null
     */
    private function kpiBucketForOrder(MarketplaceChannelOrder $order): ?string
    {
        if ($this->sellPostOrderFilter->orderMatchesNativePosted($order)) {
            return OmnichannelPostSellStatsClassifier::BUCKET_POSTED;
        }

        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return null;
        }

        if ($this->columnsReady()) {
            if ((bool) ($order->has_sell_invoice ?? false)) {
                return null;
            }
        } elseif ($this->sellPostGuard->resolveExistingSellInvoice($order) !== null) {
            return null;
        }

        if (! $this->eligibility->passesGate($order)) {
            return OmnichannelPostSellStatsClassifier::BUCKET_ERROR;
        }

        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return OmnichannelPostSellStatsClassifier::BUCKET_ERROR;
        }

        return OmnichannelPostSellStatsClassifier::BUCKET_ELIGIBLE;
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