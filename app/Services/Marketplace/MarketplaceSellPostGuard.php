<?php

namespace App\Services\Marketplace;

use App\Models\Jubelioorder;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Jubelio\JubelioResiScanService;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Carbon;

/**
 * Mutual exclusion between omnichannel native SELL post and Jubelio inbound sell cron during cutover.
 */
class MarketplaceSellPostGuard
{
    public function __construct(
        private JubelioSellInvoiceGuard $sellInvoiceGuard,
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        private JubelioResiScanService $resiScanService,
        private OmnichannelJubelioCutoverGate $jubelioCutoverGate,
    ) {}

    public function invoiceTaken(string $invoice, ?int $exceptJubelioOrderId = null): bool
    {
        if ($invoice === '') {
            return false;
        }

        if ($this->sellInvoiceGuard->matchingSellInvoiceInTransactions($invoice) !== null) {
            return true;
        }

        return Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('invoice', $invoice)
            ->when($exceptJubelioOrderId !== null, fn ($q) => $q->where('id', '!=', $exceptJubelioOrderId))
            ->where('status', 2)
            ->where('error_type', JubelioOrderSyncStatus::SUCCESS)
            ->exists();
    }

    public function nativeAlreadyPosted(MarketplaceChannelOrder $order): bool
    {
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')
            && (int) ($order->posted_transaction_id ?? 0) > 0) {
            return true;
        }

        return $this->resolveExistingSellInvoice($order) !== null;
    }

    /**
     * @return list<string>
     */
    public function sellInvoiceCandidates(MarketplaceChannelOrder $order): array
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return [];
        }

        $channel = strtolower((string) $order->channel);
        $candidates = [];

        $canonical = $this->resolveNativeInvoice($order);
        if ($canonical !== '') {
            $candidates[] = $canonical;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            foreach ($this->shopeeInvoicePrefix->allKnownPrefixes() as $prefix) {
                $prefix = strtoupper((string) $prefix);
                if ($prefix === '') {
                    continue;
                }
                $invoice = $prefix.'-'.$orderRef;
                if (! in_array($invoice, $candidates, true)) {
                    $candidates[] = $invoice;
                }
            }
        } elseif ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $prefix = strtoupper((string) ($order->commerce_platform ?? '')) === 'TOKOPEDIA' ? 'TP' : 'TT';
            $bare = $prefix.'-'.$orderRef;
            if (! in_array($bare, $candidates, true)) {
                $candidates[] = $bare;
            }
        }

        return $candidates;
    }

    public function resolveExistingSellInvoice(MarketplaceChannelOrder $order): ?string
    {
        foreach ($this->sellInvoiceCandidates($order) as $invoice) {
            if ($this->sellInvoiceGuard->sellInvoiceInTransactions($invoice)) {
                return $invoice;
            }
        }

        return $this->findPrefixedSellInvoiceInTransactions($order);
    }

    /**
     * Match Jubelio/production invoices such as TT-{order_ref}-{store_suffix} and TP- for Tokopedia.
     */
    public function findPrefixedSellInvoiceInTransactions(MarketplaceChannelOrder $order): ?string
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return null;
        }

        $channel = strtolower((string) $order->channel);
        if ($channel !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return null;
        }

        $prefixes = ['TT'];
        if (strtoupper((string) ($order->commerce_platform ?? '')) === 'TOKOPEDIA') {
            $prefixes[] = 'TP';
        }

        $invoice = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where(function ($query) use ($orderRef, $prefixes): void {
                $query->where('invoice', $orderRef);
                foreach ($prefixes as $prefix) {
                    $base = $prefix.'-'.$orderRef;
                    $query->orWhere('invoice', $base)
                        ->orWhere('invoice', 'like', $base.'-%');
                }
            })
            ->orderByDesc('id')
            ->value('invoice');

        return filled($invoice) ? (string) $invoice : null;
    }

    public function existingSellTransactionIdForOrder(MarketplaceChannelOrder $order): ?int
    {
        $invoice = $this->resolveExistingSellInvoice($order);
        if ($invoice === null) {
            return null;
        }

        return $this->existingSellTransactionId($invoice);
    }

    public function jubelioQueueBlocksNative(string $invoice, ?string $orderRef = null): bool
    {
        if ($invoice === '') {
            return false;
        }

        return $this->jubelioQueueBlocksNativeMap([$invoice])[$invoice] ?? false;
    }

    /**
     * @param  list<string>  $invoices
     * @return array<string, bool>
     */
    public function jubelioQueueBlocksNativeMap(array $invoices): array
    {
        $invoices = array_values(array_unique(array_filter(array_map(
            static fn ($invoice) => trim((string) $invoice),
            $invoices,
        ))));

        if ($invoices === []) {
            return [];
        }

        $txnInvoices = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->whereIn('invoice', $invoices)
            ->pluck('invoice')
            ->flip()
            ->all();

        $rowsByInvoice = Jubelioorder::query()
            ->where('type', 'SELL')
            ->whereIn('invoice', $invoices)
            ->get()
            ->groupBy(static fn (Jubelioorder $row) => (string) $row->invoice);

        $blocked = [];
        foreach ($invoices as $invoice) {
            $hasTransaction = isset($txnInvoices[$invoice]);
            $blocked[$invoice] = $rowsByInvoice
                ->get($invoice, collect())
                ->contains(function (Jubelioorder $row) use ($hasTransaction): bool {
                    if ($this->isJubelioDeferredToNative($row)) {
                        return false;
                    }
                    if ((int) $row->status === 0) {
                        return true;
                    }

                    return $row->isSuccessful() && $hasTransaction;
                });
        }

        return $blocked;
    }

    /**
     * Row finished by Jubelio cron hand-off to native omnichannel (not a posted sell).
     */
    public function isJubelioDeferredToNative(Jubelioorder $order): bool
    {
        if ($order->type !== 'SELL') {
            return false;
        }

        $message = trim((string) ($order->error ?? ''));
        if ($message === '' || ! str_contains($message, JubelioOrderSyncStatus::MESSAGE_NATIVE_SELL_DEFERRED)) {
            return false;
        }

        if ((int) $order->error_type === JubelioOrderSyncStatus::ERROR_SKIPPED) {
            return true;
        }

        if ($order->isSuccessful()) {
            $invoice = trim((string) ($order->invoice ?? ''));

            return $invoice === '' || ! $this->sellInvoiceGuard->sellInvoiceInTransactions($invoice);
        }

        return false;
    }

    public function shouldSkipNativePost(MarketplaceChannelOrder $order, string $invoice): bool
    {
        return $this->nativeAlreadyPosted($order)
            || $this->jubelioQueueBlocksNative($invoice, $order->order_ref)
            || $this->invoiceTaken($invoice);
    }

    public function jubelioBlockedByNativePost(string $invoice): bool
    {
        if ($invoice === '') {
            return false;
        }

        $channelOrder = $this->findChannelOrderByInvoice($invoice);
        if ($channelOrder !== null
            && Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')
            && (int) ($channelOrder->posted_transaction_id ?? 0) > 0) {
            return true;
        }

        return Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $invoice)
            ->where('submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE)
            ->exists();
    }

    public function findChannelOrderByInvoice(string $invoice): ?MarketplaceChannelOrder
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return null;
        }

        $invoice = trim($invoice);
        if ($invoice === '') {
            return null;
        }

        if (preg_match('/^(TT|TP)-(\d+)(?:-\d+)?$/i', $invoice, $matches) === 1) {
            $orderRef = $matches[2];

            return MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
                ->where('order_ref', $orderRef)
                ->orderByDesc('id')
                ->first();
        }

        if (preg_match('/^([A-Za-z]{2,10})-(.+)$/u', $invoice, $matches)) {
            $orderRef = $matches[2];

            return MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $orderRef)
                ->orderByDesc('id')
                ->first();
        }

        return MarketplaceChannelOrder::query()
            ->where('order_ref', $invoice)
            ->orderByDesc('id')
            ->first();
    }

    public function resolveNativeInvoice(MarketplaceChannelOrder $order): string
    {
        return $this->resolveCanonicalSellInvoice($order);
    }

    /**
     * Canonical SELL invoice for new native writes — matches Jubelio resi scan (`config/jubelio_resi_scan`).
     * TikTok / Tokopedia: `{TT|TP}-{order_ref}` with optional `-{jubelio_store_id}` when jubeliosync maps the order gudang.
     * Without a mapped store id, invoice stays bare (JubelioResiScanService::appendJubelioStoreIdIfConfigured).
     */
    public function resolveCanonicalSellInvoice(MarketplaceChannelOrder $order): string
    {
        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $shopId = is_numeric((string) $order->shop_ref) ? (int) $order->shop_ref : null;

            return $this->shopeeInvoicePrefix->invoiceForOrderSn($shopId, $orderRef);
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $marketplaceKey = strtoupper((string) ($order->commerce_platform ?? '')) === 'TOKOPEDIA'
                ? 'tokopedia'
                : 'tiktok';
            $jubelioStoreId = $this->resolveJubelioStoreIdForWarehouse((int) ($order->aria_warehouse_id ?? 0));

            return $this->resiScanService->formatInvoice($marketplaceKey, $orderRef, $jubelioStoreId);
        }

        return $orderRef;
    }

    private function resolveJubelioStoreIdForWarehouse(int $warehouseId): ?int
    {
        if ($warehouseId <= 0 || ! Schema::hasTable('jubeliosyncs')) {
            return null;
        }

        $storeId = Jubeliosync::query()
            ->where('warehouse_id', $warehouseId)
            ->value('jubelio_store_id');

        if ($storeId === null || (int) $storeId <= 0) {
            return null;
        }

        return (int) $storeId;
    }

    public function existingSellTransactionId(string $invoice): ?int
    {
        if ($invoice === '') {
            return null;
        }

        $matchedInvoice = $this->sellInvoiceGuard->matchingSellInvoiceInTransactions($invoice);
        if ($matchedInvoice === null) {
            return null;
        }

        $id = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where('invoice', $matchedInvoice)
            ->orderByDesc('id')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function backfillChannelOrderPosted(MarketplaceChannelOrder $order, int $transactionId): void
    {
        if ($transactionId <= 0
            || ! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            return;
        }

        if ((int) ($order->posted_transaction_id ?? 0) > 0) {
            return;
        }

        $order->forceFill([
            'posted_transaction_id' => $transactionId,
            'posted_at' => $order->posted_at ?? Carbon::now(),
        ])->save();
    }

    /**
     * Jubelio cron defers to omnichannel native posting — finish queue row without creating a transaction.
     *
     * @return array{success: bool, message: string, transaction_id: ?int}
     */
    public function finishJubelioSellDeferredToOmnichannel(
        Jubelioorder $order,
        int $runCount,
        ?int $executedByUserId,
    ): array {
        $message = JubelioOrderSyncStatus::MESSAGE_NATIVE_SELL_DEFERRED;

        $order->update([
            'run_count' => $runCount,
            'error_type' => JubelioOrderSyncStatus::ERROR_SKIPPED,
            'error' => $message,
            'stock_error_items' => null,
            'status' => 2,
            'execute_by' => $executedByUserId ?? 0,
        ]);

        return [
            'success' => true,
            'message' => $message,
            'transaction_id' => null,
        ];
    }

    /**
     * Defer Jubelio-blocked native invoices only (pending native-invoice jubelioorders SELL per {@see jubelioQueueBlocksNative}).
     * Batch slice: newest channel orders first, capped per tick; `--invoice` defers one row when blocked.
     *
     * @return int Jubelio queue rows finished (deferred or reconciled to existing SELL)
     */
    public function reconcilePendingJubelioNativeMarketplaceDefers(
        int $limit = 200,
        ?string $onlyInvoice = null,
        ?int $executedByUserId = null,
    ): int {
        if ($limit <= 0) {
            return 0;
        }

        $onlyInvoice = $onlyInvoice !== null ? trim($onlyInvoice) : null;
        if ($onlyInvoice === '') {
            $onlyInvoice = null;
        }

        if ($onlyInvoice !== null) {
            if (! $this->jubelioCutoverGate->isNativeMarketplaceInvoice($onlyInvoice)
                || ! $this->jubelioQueueBlocksNative($onlyInvoice)) {
                return 0;
            }

            return $this->deferNativeJubelioQueueForInvoice($onlyInvoice, $executedByUserId);
        }

        $updated = 0;
        foreach ($this->jubelioBlockedNativeInvoiceSlice($limit) as $invoice) {
            $updated += $this->deferNativeJubelioQueueForInvoice($invoice, $executedByUserId);
        }

        return $updated;
    }

    /**
     * @return list<string>
     */
    private function jubelioBlockedNativeInvoiceSlice(int $limit): array
    {
        $limit = max(1, $limit);
        $invoices = $this->jubelioBlockedNativeInvoicesFromChannelOrders($limit);
        if ($invoices !== []) {
            return $invoices;
        }

        return $this->jubelioBlockedNativeInvoicesFromPendingQueue($limit);
    }

    /**
     * @return list<string>
     */
    private function jubelioBlockedNativeInvoicesFromChannelOrders(int $limit): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return [];
        }

        $channels = config('marketplace.post_sell.channels', ['shopee', 'tiktok']);
        if (! is_array($channels) || $channels === []) {
            $channels = ['shopee'];
        }
        $channels = array_values(array_unique(array_map('strtolower', $channels)));

        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', $channels)
            ->whereNotNull('expected_sell_invoice')
            ->where('expected_sell_invoice', '!=', '')
            ->where(function ($posted): void {
                $posted->whereNull('posted_transaction_id')
                    ->orWhere('posted_transaction_id', '<=', 0);
            });

        if (Schema::hasTable('jubelioorders')) {
            $query->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('jubelioorders')
                    ->whereColumn('jubelioorders.invoice', 'marketplace_channel_orders.expected_sell_invoice')
                    ->where('jubelioorders.type', 'SELL')
                    ->where('jubelioorders.status', 0);
            });
        }

        $seen = [];
        $invoices = [];

        $query
            ->orderByDesc('last_event_at')
            ->orderByDesc('id')
            ->limit(max($limit * 3, $limit))
            ->get(['expected_sell_invoice', 'order_ref'])
            ->each(function (MarketplaceChannelOrder $order) use (&$seen, &$invoices, $limit): void {
                if (count($invoices) >= $limit) {
                    return;
                }

                $invoice = trim((string) ($order->expected_sell_invoice ?? ''));
                if ($invoice === '' || isset($seen[$invoice])) {
                    return;
                }
                $seen[$invoice] = true;

                if (! $this->jubelioCutoverGate->isNativeMarketplaceInvoice($invoice)) {
                    return;
                }
                if (! $this->jubelioQueueBlocksNative($invoice, $order->order_ref)) {
                    return;
                }

                $invoices[] = $invoice;
            });

        return $invoices;
    }

    /**
     * @return list<string>
     */
    private function jubelioBlockedNativeInvoicesFromPendingQueue(int $limit): array
    {
        $seen = [];
        $invoices = [];

        Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('status', 0)
            ->whereNotNull('invoice')
            ->where('invoice', '!=', '')
            ->orderByDesc('id')
            ->limit(max($limit * 5, $limit))
            ->get()
            ->each(function (Jubelioorder $jubelioOrder) use (&$seen, &$invoices, $limit): void {
                if (count($invoices) >= $limit) {
                    return;
                }

                $invoice = trim((string) ($jubelioOrder->invoice ?? ''));
                if ($invoice === '' || isset($seen[$invoice])) {
                    return;
                }
                $seen[$invoice] = true;

                if (! $this->jubelioCutoverGate->isNativeMarketplaceInvoice($invoice)) {
                    return;
                }
                if (! $this->jubelioQueueBlocksNative($invoice)) {
                    return;
                }

                $invoices[] = $invoice;
            });

        return $invoices;
    }

    private function deferNativeJubelioQueueForInvoice(string $invoice, ?int $executedByUserId = null): int
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return 0;
        }

        $updated = 0;

        Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('status', 0)
            ->where('invoice', $invoice)
            ->orderBy('id')
            ->get()
            ->each(function (Jubelioorder $jubelioOrder) use (&$updated, $executedByUserId, $invoice): void {
                if ($this->isJubelioDeferredToNative($jubelioOrder)) {
                    return;
                }

                $runCount = (int) $jubelioOrder->run_count + 1;

                $matchedInvoice = $this->sellInvoiceGuard->matchingSellInvoiceInTransactions($invoice);
                if ($matchedInvoice !== null) {
                    $this->finishJubelioSellOnExistingInvoice(
                        $jubelioOrder,
                        $runCount,
                        $executedByUserId,
                        $matchedInvoice,
                    );
                    $updated++;

                    return;
                }

                $this->finishJubelioSellDeferredToOmnichannel(
                    $jubelioOrder,
                    $runCount,
                    $executedByUserId,
                );
                $updated++;
            });

        if ($updated > 0) {
            $this->refreshNativeChannelOrderFlagsForDeferredInvoice($invoice);
        }

        return $updated;
    }

    private function refreshNativeChannelOrderFlagsForDeferredInvoice(string $invoice): void
    {
        $channelOrder = $this->findChannelOrderByInvoice($invoice);
        if ($channelOrder === null) {
            return;
        }

        app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($channelOrder->fresh());
    }

    public function reconcileMisclassifiedNativeDeferSuccess(int $limit = 500): int
    {
        if ($limit <= 0) {
            return 0;
        }

        $updated = 0;

        Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('status', 2)
            ->where('error_type', JubelioOrderSyncStatus::SUCCESS)
            ->where('error', 'like', '%'.JubelioOrderSyncStatus::MESSAGE_NATIVE_SELL_DEFERRED.'%')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (Jubelioorder $jubelioOrder) use (&$updated): void {
                $invoice = trim((string) ($jubelioOrder->invoice ?? ''));
                if ($invoice !== '' && $this->sellInvoiceGuard->sellInvoiceInTransactions($invoice)) {
                    return;
                }

                $jubelioOrder->update([
                    'error_type' => JubelioOrderSyncStatus::ERROR_SKIPPED,
                ]);
                $updated++;
            });

        return $updated;
    }

    /**
     * When a SELL invoice already exists, mark the Jubelio queue row finished and backfill native channel order.
     *
     * @return array{success: bool, message: string, transaction_id: ?int}
     */
    public function finishJubelioSellOnExistingInvoice(
        Jubelioorder $order,
        int $runCount,
        ?int $executedByUserId,
        ?string $invoice = null,
    ): array {
        $invoice = trim((string) ($invoice ?? $order->invoice ?? ''));
        $transactionId = $invoice !== '' ? $this->existingSellTransactionId($invoice) : null;

        if ($invoice !== '') {
            $channelOrder = $this->findChannelOrderByInvoice($invoice);
            if ($channelOrder !== null && $transactionId !== null) {
                $this->backfillChannelOrderPosted($channelOrder, $transactionId);
            }
        }

        $message = $transactionId !== null
            ? "Transaksi sudah ada (SELL #{$transactionId})."
            : 'Transaksi sudah ada.';

        $order->update([
            'run_count' => $runCount,
            'error_type' => JubelioOrderSyncStatus::SUCCESS,
            'error' => $message,
            'stock_error_items' => null,
            'status' => 2,
            'execute_by' => $executedByUserId ?? 0,
        ]);

        return [
            'success' => true,
            'message' => $message,
            'transaction_id' => $transactionId,
        ];
    }

    /**
     * Lightweight cron pass: finish pending or error-duplicate Jubelio SELL rows when invoice is already in transactions.
     *
     * @return int Rows updated
     */
    public function reconcileJubelioQueueSellsWithExistingTransactions(int $limit = 500): int
    {
        if ($limit <= 0) {
            return 0;
        }

        $updated = 0;

        Jubelioorder::query()
            ->where('type', 'SELL')
            ->where(function ($query): void {
                $query->where('status', 0)
                    ->orWhere(function ($duplicate): void {
                        $duplicate->where('status', 2)
                            ->where('error_type', JubelioOrderSyncStatus::ERROR_DUPLICATE);
                    });
            })
            ->whereNotNull('invoice')
            ->where('invoice', '!=', '')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (Jubelioorder $jubelioOrder) use (&$updated): void {
                $invoice = trim((string) $jubelioOrder->invoice);
                if ($invoice === '') {
                    return;
                }

                $matchedInvoice = $this->sellInvoiceGuard->matchingSellInvoiceInTransactions($invoice);
                if ($matchedInvoice === null) {
                    return;
                }

                $this->finishJubelioSellOnExistingInvoice(
                    $jubelioOrder,
                    (int) $jubelioOrder->run_count,
                    null,
                    $matchedInvoice,
                );
                $updated++;
            });

        return $updated;
    }

    /**
     * Lightweight cron pass: link native channel orders when a SELL invoice already exists in transactions.
     *
     * @return int Rows updated (posted_transaction_id backfilled)
     */
    public function reconcileNativeChannelOrdersWithExistingTransactions(
        OmnichannelPostSellEligibility $eligibility,
        OmnichannelPostSellStatsScope $scope,
        int $limit = 500,
    ): int {
        if ($limit <= 0 || ! Schema::hasTable('marketplace_channel_orders')) {
            return 0;
        }

        $updated = 0;

        $query = MarketplaceChannelOrder::query()
            ->whereIn('channel', $eligibility->allowedChannels())
            ->where(function ($posted): void {
                $posted->whereNull('posted_transaction_id')
                    ->orWhere('posted_transaction_id', '<=', 0);
            });

        $scope->constrainRollingWindow($query);

        $query->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (MarketplaceChannelOrder $order) use ($scope, &$updated): void {
                if (! $scope->orderInScope($order)) {
                    return;
                }

                $existingInvoice = $this->resolveExistingSellInvoice($order);
                if ($existingInvoice === null) {
                    return;
                }

                $this->reconcileNativeSkipBecauseInvoiceExists($order, $existingInvoice);
                $updated++;
            });

        return $updated;
    }

    /**
     * Backfill posted_transaction_id and mark matching Jubelio SELL queue rows success when txn already exists.
     */
    public function reconcileNativeSkipBecauseInvoiceExists(MarketplaceChannelOrder $order, string $invoice): void
    {
        $transactionId = $this->existingSellTransactionId($invoice);
        if ($transactionId !== null) {
            $this->backfillChannelOrderPosted($order, $transactionId);
        }

        Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('invoice', $invoice)
            ->where(function ($query): void {
                $query->where('status', 0)
                    ->orWhere('error_type', JubelioOrderSyncStatus::ERROR_DUPLICATE);
            })
            ->each(function (Jubelioorder $jubelioOrder) use ($invoice): void {
                $this->finishJubelioSellOnExistingInvoice(
                    $jubelioOrder,
                    (int) $jubelioOrder->run_count,
                    null,
                    $invoice,
                );
            });
    }
}