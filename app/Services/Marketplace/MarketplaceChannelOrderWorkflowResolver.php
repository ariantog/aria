<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use Illuminate\Support\Facades\Schema;

/**
 * Deterministic workflow_status + error_status for marketplace_channel_orders.
 * Keeps ops_bucket_code aligned for legacy filters and caches.
 */
class MarketplaceChannelOrderWorkflowResolver
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    public function columnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'workflow_status');
    }

    /**
     * @return array{workflow_status: string, error_status: ?string, error_message: ?string, ops_bucket_code?: ?string}
     */
    public function computePatch(MarketplaceChannelOrder $order): array
    {
        $workflow = $this->resolveWorkflowStatus($order);
        $error = $this->resolveErrorStatus($order, $workflow);

        $patch = [
            'workflow_status' => $workflow,
            'error_status' => $error,
            'error_message' => $error !== null ? $this->resolveErrorMessage($order, $error) : null,
        ];

        if ($this->opsBucketColumnReady()) {
            $patch['ops_bucket_code'] = $this->opsBucketCodeForWorkflow($workflow);
        }

        return $patch;
    }

    public function applyToModel(MarketplaceChannelOrder $order): void
    {
        if (! $this->columnsReady()) {
            return;
        }

        foreach ($this->computePatch($order) as $key => $value) {
            $order->{$key} = $value;
        }
    }

    public function refreshOrder(MarketplaceChannelOrder $order): void
    {
        if (! $this->columnsReady()) {
            return;
        }

        $this->applyToModel($order);
        if ($order->isDirty(['workflow_status', 'error_status', 'error_message', 'ops_bucket_code'])) {
            $order->saveQuietly();
        }
    }

    public function refreshByOrderRef(string $channel, string $orderRef): void
    {
        if (! $this->columnsReady()) {
            return;
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return;
        }

        $order = MarketplaceChannelOrder::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->first();

        if ($order !== null) {
            $this->refreshOrder($order);
        }
    }

    public function resolveWorkflowStatus(MarketplaceChannelOrder $order): string
    {
        if ($this->isUnpaidOrder($order)) {
            return MarketplaceChannelOrderWorkflowStatus::UNPAID;
        }

        $opsBucket = $this->opsBucket->resolveOpsBucketCodeForOrder($order);
        if ($opsBucket !== null) {
            $mapped = $this->workflowFromOpsBucket($opsBucket);
            if ($mapped !== null) {
                return $mapped;
            }
        }

        return MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS;
    }

    public function resolveErrorStatus(MarketplaceChannelOrder $order, string $workflow): ?string
    {
        if (in_array($workflow, [
            MarketplaceChannelOrderWorkflowStatus::CANCELLED,
            MarketplaceChannelOrderWorkflowStatus::COMPLETED,
        ], true)) {
            return null;
        }

        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return null;
        }

        if ($this->hasOpenPendingLines($order)) {
            return MarketplaceChannelOrderWorkflowStatus::ERROR_UNLINKED_ITEM;
        }

        $block = strtolower(trim((string) ($order->post_sell_block_reason ?? '')));
        if ($block !== '') {
            if (str_contains($block, 'stok') || str_contains($block, 'stock')) {
                return MarketplaceChannelOrderWorkflowStatus::ERROR_STOCK_SHORTAGE;
            }
            if (str_contains($block, 'belum terhubung') || str_contains($block, 'unlinked') || str_contains($block, 'link')) {
                return MarketplaceChannelOrderWorkflowStatus::ERROR_UNLINKED_ITEM;
            }
            if (str_contains($block, 'perkaya') || str_contains($block, 'enrich') || str_contains($block, 'shadow')) {
                return MarketplaceChannelOrderWorkflowStatus::ERROR_ENRICH_FAILED;
            }
            if (str_contains($block, 'awb') || str_contains($block, 'label')) {
                return MarketplaceChannelOrderWorkflowStatus::ERROR_AWB_FAILED;
            }

            return MarketplaceChannelOrderWorkflowStatus::ERROR_POST_FAILED;
        }

        if (filled($order->detail_enrich_error ?? null) && blank($order->detail_enriched_at ?? null)) {
            return MarketplaceChannelOrderWorkflowStatus::ERROR_ENRICH_FAILED;
        }

        if ((bool) ($order->post_sell_kpi_error ?? false)) {
            return MarketplaceChannelOrderWorkflowStatus::ERROR_POST_FAILED;
        }

        return null;
    }

    public function resolveErrorMessage(MarketplaceChannelOrder $order, string $errorStatus): string
    {
        $label = MarketplaceChannelOrderWorkflowStatus::errorLabel($errorStatus) ?? $errorStatus;
        $block = trim((string) ($order->post_sell_block_reason ?? ''));
        if ($block !== '') {
            return mb_substr($block, 0, 255);
        }
        $enrich = trim((string) ($order->detail_enrich_error ?? ''));

        return mb_substr($enrich !== '' ? $enrich : $label, 0, 255);
    }

    public function opsBucketCodeForWorkflow(string $workflow): ?string
    {
        return match ($workflow) {
            MarketplaceChannelOrderWorkflowStatus::UNPAID => MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID,
            MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL => MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL,
            MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
            MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT => MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
            MarketplaceChannelOrderWorkflowStatus::COMPLETED => MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
            MarketplaceChannelOrderWorkflowStatus::CANCELLED => MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED,
            default => null,
        };
    }

    public function workflowFromOpsBucket(string $opsBucket): ?string
    {
        return match ($opsBucket) {
            MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID => MarketplaceChannelOrderWorkflowStatus::UNPAID,
            MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT => MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS,
            MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL => MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL,
            MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP => MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP,
            MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT => MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT,
            MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED => MarketplaceChannelOrderWorkflowStatus::COMPLETED,
            MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED => MarketplaceChannelOrderWorkflowStatus::CANCELLED,
            default => null,
        };
    }

    private function isUnpaidOrder(MarketplaceChannelOrder $order): bool
    {
        $upper = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);

        return $upper === 'UNPAID';
    }

    private function hasOpenPendingLines(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
            return false;
        }

        return MarketplaceOnOrderPendingLine::query()
            ->where('channel', (string) $order->channel)
            ->where('order_ref', (string) $order->order_ref)
            ->whereNull('resolved_at')
            ->exists();
    }

    private function opsBucketColumnReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code');
    }
}
