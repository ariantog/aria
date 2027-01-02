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
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelSellPostOrderFilter $sellPostOrderFilter,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelPostSellBlockEvaluator $blockEvaluator,
        private MarketplaceChannelOrderWorkflowResolver $workflowResolver,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private OmnichannelPostSellEligibility $eligibility,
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

    public function blockReasonColumnReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason');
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
        $hasSellInvoice = $this->orderHasSellInvoice($order);
        $flags = [
            'post_sell_shipped' => $postSellShipped,
            'has_sell_invoice' => $hasSellInvoice,
        ];

        if ($this->kpiColumnsReady()) {
            $nativePosted = $this->sellPostOrderFilter->orderMatchesNativePosted($order);
            $flags = array_merge($flags, $this->computeKpiFlags(
                $postSellShipped,
                $order,
                $hasSellInvoice,
                $nativePosted,
                $this->jubelioBlocksNativeForOrder($order),
            ));
        }

        if ($this->workflowResolver->columnsReady()) {
            $probe = $this->orderWithComputedFlags($order, $flags);
            $workflowPatch = $this->workflowResolver->computePatch($probe);
            $flags['workflow_status'] = $workflowPatch['workflow_status'];
            $flags['error_status'] = $workflowPatch['error_status'];
            $flags['error_message'] = $workflowPatch['error_message'];
            if ($this->opsBucketColumnReady()) {
                $flags['ops_bucket_code'] = $workflowPatch['ops_bucket_code'] ?? null;
            }
        } elseif ($this->opsBucketColumnReady()) {
            $flags['ops_bucket_code'] = $this->opsBucket->resolveOpsBucketCodeForOrder($order);
        }

        return $flags;
    }

    /**
     * Backfill / bulk path: caller supplies batched has_sell_invoice and native-posted lookups (no per-row EXISTS).
     *
     * @return array{
     *     post_sell_shipped: bool,
     *     has_sell_invoice: bool,
     *     native_marketplace_posted?: bool,
     *     post_sell_kpi_eligible?: bool,
     *     post_sell_kpi_error?: bool,
     *     ops_bucket_code?: ?string,
     * }
     */
    public function computeForOrderBackfill(
        MarketplaceChannelOrder $order,
        bool $hasSellInvoice,
        bool $nativeMarketplacePosted,
        bool $jubelioBlocksNative = false,
    ): array {
        $postSellShipped = $this->statsScope->orderInScope($order);
        $flags = [
            'post_sell_shipped' => $postSellShipped,
            'has_sell_invoice' => $hasSellInvoice,
        ];

        if ($this->kpiColumnsReady()) {
            $flags = array_merge($flags, $this->computeKpiFlags(
                $postSellShipped,
                $order,
                $hasSellInvoice,
                $nativeMarketplacePosted,
                $jubelioBlocksNative,
            ));
        }

        if ($this->workflowResolver->columnsReady()) {
            $probe = $this->orderWithComputedFlags($order, $flags);
            $workflowPatch = $this->workflowResolver->computePatch($probe);
            $flags['workflow_status'] = $workflowPatch['workflow_status'];
            $flags['error_status'] = $workflowPatch['error_status'];
            $flags['error_message'] = $workflowPatch['error_message'];
            if ($this->opsBucketColumnReady()) {
                $flags['ops_bucket_code'] = $workflowPatch['ops_bucket_code'] ?? null;
            }
        } elseif ($this->opsBucketColumnReady()) {
            $flags['ops_bucket_code'] = $this->opsBucket->resolveOpsBucketCodeForOrder($order);
        }

        return $flags;
    }

    /**
     * @param  array<string, mixed>  $flags
     */
    private function orderWithComputedFlags(MarketplaceChannelOrder $order, array $flags): MarketplaceChannelOrder
    {
        $probe = clone $order;
        foreach (['has_sell_invoice', 'native_marketplace_posted', 'post_sell_kpi_eligible', 'post_sell_kpi_error', 'post_sell_block_reason'] as $key) {
            if (array_key_exists($key, $flags)) {
                $probe->setAttribute($key, $flags[$key]);
            }
        }

        return $probe;
    }

    /**
     * Snapshot counter bucket from denormalized KPI flags (same semantics as full KPI-flag recount).
     *
     * @param  array<string, mixed>  $attributes
     * @return OmnichannelPostSellStatsClassifier::BUCKET_*|null
     */
    public function snapshotBucketFromAttributes(array $attributes): ?string
    {
        if (! $this->kpiColumnsReady()) {
            return null;
        }

        if (! (bool) ($attributes['post_sell_shipped'] ?? false)) {
            return null;
        }

        if ((bool) ($attributes['native_marketplace_posted'] ?? false)) {
            return OmnichannelPostSellStatsClassifier::BUCKET_POSTED;
        }

        if ((bool) ($attributes['post_sell_kpi_eligible'] ?? false)) {
            return OmnichannelPostSellStatsClassifier::BUCKET_ELIGIBLE;
        }

        if ((bool) ($attributes['post_sell_kpi_error'] ?? false)) {
            return OmnichannelPostSellStatsClassifier::BUCKET_ERROR;
        }

        return null;
    }

    /**
     * KPI booleans without per-row classifier / EXISTS (warehouse gate only for eligible/error).
     *
     * @return array{native_marketplace_posted: bool, post_sell_kpi_eligible: bool, post_sell_kpi_error: bool}
     */
    private function computeKpiFlags(
        bool $postSellShipped,
        MarketplaceChannelOrder $order,
        bool $hasSellInvoice,
        bool $nativeMarketplacePosted,
        bool $jubelioBlocksNative,
    ): array {
        if (Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_at')
            && filled($order->ops_manually_finished_at ?? null)) {
            return $this->kpiNeutral();
        }

        if (! $nativeMarketplacePosted && ! $hasSellInvoice) {
            $flexiFlags = $this->flexiKpiFlags($order);
            if ($flexiFlags !== null) {
                return $flexiFlags;
            }
        }

        if (! $postSellShipped) {
            return $this->kpiNeutral();
        }

        if ($nativeMarketplacePosted) {
            $flags = $this->kpiNeutral();
            $flags['native_marketplace_posted'] = true;

            return $flags;
        }

        if ($this->sellPostGuard->verifiedPostedSellTransactionId($order) !== null) {
            return $this->kpiNeutral();
        }

        if ($hasSellInvoice) {
            return $this->kpiNeutral();
        }

        $expectedInvoice = trim((string) ($order->expected_sell_invoice ?? ''));
        if ($expectedInvoice === '' || $jubelioBlocksNative) {
            return $this->kpiNeutral();
        }

        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return $this->kpiBlocked('Gudang belum dipetakan.');
        }

        if ($this->sellPostGuard->resolveExistingSellInvoice($order) !== null) {
            return $this->kpiNeutral();
        }

        $blockReason = $this->blockEvaluator->primaryBlockReason($order);
        if (OmnichannelPostSellEligibility::flexiSaleIsWaiting($blockReason)) {
            return $this->kpiWaiting($blockReason);
        }
        if ($blockReason !== null) {
            return $this->kpiBlocked($blockReason);
        }

        return $this->kpiEligible();
    }

    /**
     * FLEXI rows do not follow the Siap Kirim / 30-day scope: waiting for Shopee is not an error, and a MOVE
     * that Minta AWB could not post is one, also before the parcel ships.
     *
     * @return array<string, mixed>|null null = not a FLEXI row
     */
    private function flexiKpiFlags(MarketplaceChannelOrder $order): ?array
    {
        if (! $this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return null;
        }

        $reason = $this->blockEvaluator->primaryBlockReason($order);
        if ($this->eligibility->orderIsCancelled($order) || in_array($reason, [
            null,
            OmnichannelPostSellEligibility::REJECT_FLEXI_MOVED_BACK,
            OmnichannelPostSellEligibility::REJECT_FLEXI_OLD_WITHOUT_MOVE,
        ], true)) {
            return $this->kpiNeutral();
        }

        return OmnichannelPostSellEligibility::flexiSaleIsWaiting($reason)
            ? $this->kpiWaiting($reason)
            : $this->kpiBlocked($reason);
    }

    /**
     * @return array{
     *     native_marketplace_posted: bool,
     *     post_sell_kpi_eligible: bool,
     *     post_sell_kpi_error: bool,
     *     post_sell_block_reason?: ?string,
     * }
     */
    /**
     * @return array{
     *     native_marketplace_posted: bool,
     *     post_sell_kpi_eligible: bool,
     *     post_sell_kpi_error: bool,
     *     post_sell_block_reason?: ?string,
     * }
     */
    private function kpiNeutral(): array
    {
        $flags = [
            'native_marketplace_posted' => false,
            'post_sell_kpi_eligible' => false,
            'post_sell_kpi_error' => false,
        ];
        if ($this->blockReasonColumnReady()) {
            $flags['post_sell_block_reason'] = null;
        }

        return $flags;
    }

    private function kpiEligible(): array
    {
        $flags = [
            'native_marketplace_posted' => false,
            'post_sell_kpi_eligible' => true,
            'post_sell_kpi_error' => false,
        ];
        if ($this->blockReasonColumnReady()) {
            $flags['post_sell_block_reason'] = null;
        }

        return $flags;
    }

    /** Keeps the reason for the order page without counting the order as an error. */
    private function kpiWaiting(string $reason): array
    {
        $flags = $this->kpiNeutral();
        if ($this->blockReasonColumnReady()) {
            $flags['post_sell_block_reason'] = $reason;
        }

        return $flags;
    }

    private function kpiBlocked(string $reason): array
    {
        $flags = [
            'native_marketplace_posted' => false,
            'post_sell_kpi_eligible' => false,
            'post_sell_kpi_error' => true,
        ];
        if ($this->blockReasonColumnReady()) {
            $flags['post_sell_block_reason'] = mb_substr(trim($reason), 0, 255);
        }

        return $flags;
    }

    private function jubelioBlocksNativeForOrder(MarketplaceChannelOrder $order): bool
    {
        $invoice = trim((string) ($order->expected_sell_invoice ?? ''));
        if ($invoice === '') {
            return false;
        }

        return $this->sellPostGuard->jubelioQueueBlocksNative($invoice, $order->order_ref);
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

        if ($this->blockReasonColumnReady()) {
            $order->post_sell_block_reason = $flags['post_sell_block_reason'] ?? null;
        }

        $this->workflowResolver->applyToModel($order);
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
                        if ($this->blockReasonColumnReady()) {
                            $patch['post_sell_block_reason'] = $next['post_sell_block_reason'] ?? null;
                        }
                        if ($this->opsBucketColumnReady()) {
                            $patch['ops_bucket_code'] = $next['ops_bucket_code'] ?? null;
                        }
                        // A SELL typed in by hand must also take the order out of the Error tab.
                        if ($this->workflowResolver->columnsReady()) {
                            $patch['workflow_status'] = $next['workflow_status'];
                            $patch['error_status'] = $next['error_status'];
                            $patch['error_message'] = $next['error_message'];
                        }

                        MarketplaceChannelOrder::query()->whereKey($order->id)->update($patch);
                        // No model event on this update: the Returns tab reads has_sell_invoice too.
                        app(OmnichannelReturnQueueStatus::class)->refreshOrder($order);
                    } elseif ($needsHasSellUpdate) {
                        MarketplaceChannelOrder::query()
                            ->whereKey($order->id)
                            ->update(['has_sell_invoice' => $hasSell]);
                        app(OmnichannelReturnQueueStatus::class)->refreshOrder($order);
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

    private function orderHasSellInvoice(MarketplaceChannelOrder $order): bool
    {
        return $this->sellPostGuard->resolveExistingSellInvoice($order) !== null;
    }
}
