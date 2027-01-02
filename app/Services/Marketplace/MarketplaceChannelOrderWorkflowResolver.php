<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Deterministic workflow_status + error_status for marketplace_channel_orders.
 * Keeps ops_bucket_code aligned for legacy filters and caches.
 *
 * Dec 25 Siap Proses → Siap Kirim: AWB print + mobile scan, or Sudah diserahkan kurir only.
 * Premature marketplace SHIPPED/COMPLETED stays Siap Proses until scan/handoff (in-window unposted).
 */
class MarketplaceChannelOrderWorkflowResolver
{
    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private MarketplaceChannelOrderBuyerCancelEvaluator $buyerCancelEvaluator,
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
        $error = $this->resolveError($order, $workflow);

        $patch = [
            'workflow_status' => $workflow,
            'error_status' => $error['status'] ?? null,
            'error_message' => $error['message'] ?? null,
        ];

        if ($this->opsBucketColumnReady()) {
            // TikTok / Tokopedia have no status for a buyer cancel request, so the tab follows the workflow.
            $patch['ops_bucket_code'] = $workflow === MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL
                && ! $this->opsBucket->orderOpsManuallyFinished($order)
                ? MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL
                : $this->opsBucket->resolveOpsBucketCodeForOrder($order);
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

        $postedTransactionId = (int) ($order->posted_transaction_id ?? 0) > 0
            ? (int) $order->posted_transaction_id
            : null;

        $cancelBucket = $this->opsBucket->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform,
            $order->order_status,
            $order->awb_printed_at !== null,
            $postedTransactionId,
            $this->opsBucket->awbScannedFlagForOrder($order),
            $this->opsBucket->awbMintaDoneForOrder($order),
            $this->opsBucket->orderReadyToShipCleared($order),
            $this->opsBucket->orderHasPostAwbCancelProgress($order),
        );

        if ($cancelBucket === MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED) {
            return MarketplaceChannelOrderWorkflowStatus::CANCELLED;
        }

        if ($this->nativeSellPosted($order)) {
            // A scanned parcel has its SELL within minutes and may still be on the shelf: the buyer's cancel
            // request then still needs an answer.
            if ($this->buyerCancelEvaluator->requestOpenBeforeShipping($order)) {
                return MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL;
            }

            return $this->workflowAfterNativeSellPosted($order);
        }

        if ($cancelBucket === MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL) {
            return MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL;
        }

        if ($this->buyerCancelEvaluator->qualifiesForRequestBatal($order, $this->opsBucket)) {
            return MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL;
        }

        if ($this->orderEnteredSiapKirim($order)) {
            return MarketplaceChannelOrderWorkflowStatus::READY_TO_SHIP;
        }

        if ($this->prematurePostPickupShouldStaySiapProses($order)) {
            return MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS;
        }

        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            $flexiBucket = $cancelBucket;
            if ($flexiBucket !== null) {
                $mapped = $this->workflowFromOpsBucket($flexiBucket);
                if ($mapped !== null) {
                    return $mapped;
                }
            }
        }

        if ($cancelBucket !== null) {
            $mapped = $this->workflowFromOpsBucket($cancelBucket);
            if ($mapped !== null) {
                return $mapped;
            }
        }

        return MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS;
    }

    /**
     * Cron / native post-sell: row is in Siap Kirim (Dec 25 gate).
     */
    public function orderInSiapKirimForSellPosting(MarketplaceChannelOrder $order): bool
    {
        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return false;
        }

        return $this->orderEnteredSiapKirim($order);
    }

    /**
     * Way 1: printed AWB + Aria Mobile scan. Way 2: Sudah diserahkan kurir.
     */
    public function orderEnteredSiapKirim(MarketplaceChannelOrder $order): bool
    {
        if ($this->nativeSellPosted($order)) {
            return false;
        }

        if ($this->opsBucket->orderReadyToShipCleared($order)) {
            return true;
        }

        if (! $this->marketplaceAwbScanColumnReady()) {
            return false;
        }

        if ($order->awb_scanned_at === null) {
            return false;
        }

        if (strtolower((string) $order->channel) === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            && $order->awb_printed_at === null) {
            return false;
        }

        return true;
    }

    /**
     * What ops has to fix on this order, or null. Status and message come from the same check, so the chip
     * and its explanation always belong together. An order with a SELL, or closed with "Tandai selesai",
     * never has an error; neither has an order that only waits for the cron or for Shopee (FLEXI).
     *
     * @return array{status: string, message: string}|null
     */
    private function resolveError(MarketplaceChannelOrder $order, string $workflow): ?array
    {
        if ($this->opsBucket->orderOpsManuallyFinished($order)
            || $this->nativeSellPosted($order)
            || (bool) ($order->has_sell_invoice ?? false)) {
            return null;
        }

        $missingSell = app(MarketplaceOrderMissingSell::class)->reason($order);
        $kpiError = (bool) ($order->post_sell_kpi_error ?? false);
        $closed = in_array($workflow, [
            MarketplaceChannelOrderWorkflowStatus::CANCELLED,
            MarketplaceChannelOrderWorkflowStatus::COMPLETED,
        ], true);
        if ($closed && $missingSell === null && ! $kpiError) {
            return null;
        }

        $noWarehouse = $this->missingWarehouseSummary($order);
        if ($noWarehouse !== '') {
            return $this->error(MarketplaceChannelOrderWorkflowStatus::ERROR_NO_WAREHOUSE, $noWarehouse);
        }

        $pending = $this->openPendingLineSummary($order);
        if ($pending !== '') {
            return $this->error(MarketplaceChannelOrderWorkflowStatus::ERROR_UNLINKED_ITEM, $pending);
        }

        // Reserve-moves-quantity: the order reserved more than the shelf has (bought 2, 1 left).
        $short = $this->reservationShortSummary($order);
        if ($short !== '') {
            return $this->error(MarketplaceChannelOrderWorkflowStatus::ERROR_STOCK_SHORTAGE, $short);
        }

        $block = $this->fixableBlockReason($order);
        if ($block !== '') {
            return $this->error($this->errorStatusForBlockReason($block), $block);
        }

        if (filled($order->detail_enrich_error ?? null) && blank($order->detail_enriched_at ?? null)) {
            return $this->error(
                MarketplaceChannelOrderWorkflowStatus::ERROR_ENRICH_FAILED,
                trim((string) $order->detail_enrich_error),
            );
        }

        if ($missingSell !== null) {
            return $missingSell;
        }

        if ($kpiError) {
            return $this->error(
                MarketplaceChannelOrderWorkflowStatus::ERROR_POST_FAILED,
                trim((string) ($order->post_sell_block_reason ?? '')),
            );
        }

        if ($this->awbFailureStillOpen($order, $workflow)) {
            return $this->error(
                MarketplaceChannelOrderWorkflowStatus::ERROR_AWB_FAILED,
                trim((string) ($order->error_message ?? '')),
            );
        }

        return null;
    }

    /** @return array{status: string, message: string} */
    private function error(string $status, string $message): array
    {
        $message = $message !== '' ? $message : (string) MarketplaceChannelOrderWorkflowStatus::errorLabel($status);

        return ['status' => $status, 'message' => mb_substr($message, 0, 255)];
    }

    /**
     * The stored block reason, without the ones that say "not yet" instead of what to fix: FLEXI waiting,
     * and the shipped gate, which {@see MarketplaceOrderMissingSell} explains per order.
     */
    private function fixableBlockReason(MarketplaceChannelOrder $order): string
    {
        $block = trim((string) ($order->post_sell_block_reason ?? ''));

        return OmnichannelPostSellEligibility::flexiSaleIsWaiting($block) || in_array($block, [
            OmnichannelPostSellEligibility::REJECT_SHIPPED_GATE,
            OmnichannelPostSellEligibility::REJECT_CANCELLED_AFTER_SHIPPED,
        ], true) ? '' : $block;
    }

    private function errorStatusForBlockReason(string $block): string
    {
        $block = strtolower($block);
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

    /**
     * A failed Minta / Unduh stays listed until the AWB succeeds ({@see MarketplaceChannelOrderAwbErrorState})
     * or the order moves on. Its block reason is gone after any later save, so error_status itself is the record.
     */
    private function awbFailureStillOpen(MarketplaceChannelOrder $order, string $workflow): bool
    {
        return (string) ($order->error_status ?? '') === MarketplaceChannelOrderWorkflowStatus::ERROR_AWB_FAILED
            && $workflow === MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS
            && $order->awb_printed_at === null;
    }

    /**
     * "Stok kurang: SKU (pesan 2, tersedia 1)" for lines whose reservation the shelf cannot cover.
     * Empty when nothing is short or "reserve moves quantity" is off.
     */
    private function reservationShortSummary(MarketplaceChannelOrder $order): string
    {
        $lines = app(MarketplaceOnOrderQtyMover::class)->shortLinesForOrder(
            (string) $order->channel,
            (string) $order->order_ref,
        );
        if ($lines === []) {
            return '';
        }

        $fmt = static fn (float $n): string => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        $labels = [];
        foreach (array_slice($lines, 0, 5) as $line) {
            $labels[] = sprintf(
                '%s (pesan %s, tersedia %s)',
                $line['sku'],
                $fmt($line['reserved']),
                $fmt($line['moved'] + $line['available']),
            );
        }

        return 'Stok kurang: '.implode(', ', $labels);
    }

    /**
     * The order detail was read and the order still has no gudang: its marketplace location is not mapped.
     * Such an order reserves nothing and cannot post, and nothing else says so. Before the first detail
     * read the gudang is simply not known yet, and a failed read shows as "Enrich gagal".
     */
    private function missingWarehouseSummary(MarketplaceChannelOrder $order): string
    {
        if ((int) ($order->aria_warehouse_id ?? 0) > 0 || blank($order->detail_enriched_at ?? null)) {
            return '';
        }

        if (! in_array(strtolower((string) $order->channel), [
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        ], true)) {
            return '';
        }

        // FLEXI export shops take their gudang from the FLEXI setup, not from a location map.
        if (app(OmnichannelFlexiSellWarehouseResolver::class)->isFlexiExportOrder($order)) {
            return '';
        }

        $location = trim((string) ($order->platform_location_id ?? ''));
        if ($location === '') {
            $location = trim((string) ($order->platform_warehouse_id ?? ''));
        }

        $what = $location !== '' ? 'lokasi marketplace '.$location : 'lokasi order di marketplace';

        return 'Gudang belum dipetakan: '.$what.' belum terhubung ke gudang Aria.'
            .' Petakan di Omnichannel → Settings → Warehouse mapping; stok lalu direservasi otomatis.';
    }

    private function openPendingLineSummary(MarketplaceChannelOrder $order): string
    {
        if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
            return '';
        }

        $rows = MarketplaceOnOrderPendingLine::query()
            ->where('channel', (string) $order->channel)
            ->where('order_ref', (string) $order->order_ref)
            ->whereNull('resolved_at')
            ->orderBy('id')
            ->limit(5)
            ->get();

        if ($rows->isEmpty()) {
            return '';
        }

        $labels = [];
        foreach ($rows as $row) {
            $sku = trim((string) ($row->seller_sku ?? ''));
            if ($sku === '') {
                $sku = trim((string) ($row->tiktok_shop_sku_id ?? $row->shopee_model_id ?? ''));
            }
            if ($sku === '' && (int) ($row->shopee_item_id ?? 0) > 0) {
                // Shopee listing without variants and without a seller SKU: the product id is all there is.
                $sku = (int) ($row->shopee_model_id ?? 0) > 0
                    ? 'model_id '.(int) $row->shopee_model_id
                    : 'item_id '.(int) $row->shopee_item_id;
            }
            if ($sku !== '') {
                $labels[] = $sku;
            }
        }

        if ($labels === []) {
            return 'SKU belum terhubung — tautkan di tab marketplace pada item.';
        }

        return 'SKU belum terhubung: '.implode(', ', array_unique($labels));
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

    private function workflowAfterNativeSellPosted(MarketplaceChannelOrder $order): string
    {
        // A Shopee return with a posted SELL is done on Current orders: the parcel is handled on Returns.
        if ($this->opsBucket->shopeeReturnWithPostedSell($order)) {
            return MarketplaceChannelOrderWorkflowStatus::COMPLETED;
        }

        $upper = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);
        $statusKey = match (strtolower((string) $order->channel)) {
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE => 'shopee',
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK => strtoupper((string) $order->commerce_platform) === 'TOKOPEDIA'
                ? 'tokopedia'
                : 'tiktok',
            default => null,
        };

        if ($statusKey !== null) {
            $completedStatuses = array_map(
                'strtoupper',
                $this->opsBucket->statusesForBucket($statusKey, MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED),
            );
            if (in_array($upper, $completedStatuses, true)) {
                return MarketplaceChannelOrderWorkflowStatus::COMPLETED;
            }
        }

        return MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT;
    }

    private function prematurePostPickupShouldStaySiapProses(MarketplaceChannelOrder $order): bool
    {
        if ($this->flexiSellWarehouseResolver->isFlexiExportOrder($order)) {
            return false;
        }

        if ($this->nativeSellPosted($order)) {
            return false;
        }

        if ($this->orderEnteredSiapKirim($order)) {
            return false;
        }

        if (! $this->marketplaceStatusIsPostPickup($order)) {
            return false;
        }

        if (! $this->passesActiveSellPostWindow($order)) {
            return false;
        }

        if ($this->sellPostGuard->resolveExistingSellInvoice($order) !== null) {
            return false;
        }

        $block = strtolower(trim((string) ($order->post_sell_block_reason ?? '')));
        if ($block !== '' && (str_contains($block, 'older_than') || str_contains($block, 'duplicate'))) {
            return false;
        }

        return true;
    }

    private function marketplaceStatusIsPostPickup(MarketplaceChannelOrder $order): bool
    {
        $bucket = $this->opsBucket->opsBucketForOrderStatus(
            (string) $order->channel,
            $order->commerce_platform,
            $order->order_status,
            null,
            null,
            null,
            null,
            false,
        );

        // Terminal COMPLETED uses workflow_status completed for fast list counts; only in-transit
        // statuses may stay Siap proses when native SELL is not posted yet (Dec 25 gate).
        return $bucket === MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT;
    }

    /**
     * Only decides which tab lists an unscanned order the marketplace already shipped: Siap Proses while it is
     * recent, Dalam Pengiriman after that. Not a limit on posting its SELL, which has none.
     */
    private function passesActiveSellPostWindow(MarketplaceChannelOrder $order): bool
    {
        $maxDays = (int) config('marketplace.post_sell.max_age_days', 30);
        $anchor = $order->marketplace_ordered_at ?? $order->last_event_at ?? $order->first_received_at;
        if ($anchor === null) {
            return false;
        }

        $earliest = Carbon::now()->subDays($maxDays)->startOfDay();

        return Carbon::parse($anchor)->greaterThanOrEqualTo($earliest);
    }

    private function nativeSellPosted(MarketplaceChannelOrder $order): bool
    {
        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return true;
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'native_marketplace_posted')
            && (bool) ($order->native_marketplace_posted ?? false)) {
            return true;
        }

        return false;
    }

    private function isUnpaidOrder(MarketplaceChannelOrder $order): bool
    {
        $upper = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);

        return $upper === 'UNPAID';
    }

    private function marketplaceAwbScanColumnReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at');
    }

    private function opsBucketColumnReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code');
    }
}
