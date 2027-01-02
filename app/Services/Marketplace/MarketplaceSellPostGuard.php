<?php

namespace App\Services\Marketplace;

use App\Models\Jubelioorder;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Jubelio\JubelioResiScanService;
use App\Services\Jubelio\JubelioSellInvoiceGuard;
use App\Support\PageLookupMemo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Mutual exclusion between omnichannel native SELL post and Jubelio inbound sell cron during cutover.
 */
class MarketplaceSellPostGuard
{
    /** {@see PageLookupMemo} group: transactions.id => the SELL row, or null. */
    private const MEMO_POSTED_SELL = 'posted_sell_txn';

    public function __construct(
        private JubelioSellInvoiceGuard $sellInvoiceGuard,
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        private JubelioResiScanService $resiScanService,
        private OmnichannelJubelioCutoverGate $jubelioCutoverGate,
        private OmnichannelMarketplaceCustomerResolver $marketplaceCustomerResolver,
    ) {}

    public function invoiceTaken(string $invoice, ?int $exceptJubelioOrderId = null): bool
    {
        if ($invoice === '') {
            return false;
        }

        if ($this->sellInvoiceGuard->matchingSellInvoiceInTransactions($invoice) !== null) {
            return true;
        }

        // Jubelio SUCCESS without a matching SELL transaction does not reserve the invoice.
        return false;
    }

    public function nativeAlreadyPosted(MarketplaceChannelOrder $order): bool
    {
        if ($this->verifiedPostedSellTransactionId($order) !== null) {
            return true;
        }

        return $this->resolveExistingSellInvoice($order) !== null;
    }

    /**
     * posted_transaction_id is only authoritative when it points at an existing SELL row for this order.
     */
    public function verifiedPostedSellTransactionId(MarketplaceChannelOrder $order): ?int
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            return null;
        }

        $postedId = (int) ($order->posted_transaction_id ?? 0);
        if ($postedId <= 0) {
            return null;
        }

        $transaction = $this->postedSellTransaction($postedId);

        if ($transaction === null) {
            return null;
        }

        $candidates = $this->sellInvoiceCandidates($order);
        if ($candidates === []) {
            return $postedId;
        }

        $txnInvoice = trim((string) ($transaction->invoice ?? ''));
        if ($txnInvoice === '') {
            return $postedId;
        }

        foreach ($candidates as $candidate) {
            $matched = $this->sellInvoiceGuard->matchingSellInvoiceInTransactions($candidate);
            if ($matched !== null && $matched === $txnInvoice) {
                return $postedId;
            }
            if ($candidate === $txnInvoice) {
                return $postedId;
            }
        }

        $bareOrderRef = trim((string) $order->order_ref);
        if ($bareOrderRef !== '' && $txnInvoice === $bareOrderRef) {
            return $postedId;
        }

        return null;
    }

    /**
     * The SELL a posted_transaction_id points at; null when that row is gone or is not a SELL.
     */
    public function postedSellTransaction(int $postedId): ?Transaction
    {
        if ($postedId <= 0) {
            return null;
        }

        return PageLookupMemo::remember(self::MEMO_POSTED_SELL.':'.$postedId, static fn (): ?Transaction => Transaction::query()
            ->whereKey($postedId)
            ->where('type', Transaction::TYPE_SELL)
            ->first());
    }

    /**
     * For a list page: reads the posted SELL of all its orders in one query, so
     * {@see postedSellTransaction()} asks nothing more while the page renders.
     *
     * @param  iterable<MarketplaceChannelOrder>  $orders
     */
    public function primePostedSellTransactions(iterable $orders): void
    {
        if (! PageLookupMemo::active()) {
            return;
        }

        $ids = [];
        foreach ($orders as $order) {
            $postedId = (int) ($order->posted_transaction_id ?? 0);
            if ($postedId > 0) {
                $ids[$postedId] = null;
            }
        }
        if ($ids === []) {
            return;
        }

        $found = Transaction::query()
            ->whereIn('id', array_keys($ids))
            ->where('type', Transaction::TYPE_SELL)
            ->get()
            ->keyBy('id')
            ->all();

        PageLookupMemo::prime(self::MEMO_POSTED_SELL, $found + $ids);
    }

    /**
     * Clear posted_transaction_id when it no longer resolves to a SELL transaction for this order.
     */
    public function clearStalePostedTransactionId(MarketplaceChannelOrder $order): bool
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            return false;
        }

        $postedId = (int) ($order->posted_transaction_id ?? 0);
        if ($postedId <= 0) {
            return false;
        }

        if ($this->verifiedPostedSellTransactionId($order) !== null) {
            return false;
        }

        $order->forceFill([
            'posted_transaction_id' => 0,
        ])->save();

        return true;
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
        $candidates = $this->sellInvoiceCandidates($order);
        $existing = $this->sellInvoiceGuard->sellInvoicesInTransactions($candidates);
        foreach ($candidates as $invoice) {
            if ($existing[trim($invoice)] ?? false) {
                return $invoice;
            }
        }

        return $this->findPrefixedSellInvoiceInTransactions($order);
    }

    /**
     * List-page batch: one transactions scan per candidate invoice set (avoids per-row exists()).
     *
     * @param  iterable<int, MarketplaceChannelOrder>  $orders
     * @return array<int, string|null> channel order id => linked sell invoice, or null
     */
    public function batchResolveExistingSellInvoicesForOrders(iterable $orders): array
    {
        $result = [];
        $candidateToOrderIds = [];
        $allCandidates = [];
        /** @var array<int, MarketplaceChannelOrder> $tiktokUnresolved */
        $tiktokUnresolved = [];

        foreach ($orders as $order) {
            $orderId = (int) $order->id;
            if ((int) ($order->posted_transaction_id ?? 0) > 0) {
                $result[$orderId] = null;

                continue;
            }

            $result[$orderId] = null;
            foreach ($this->sellInvoiceCandidates($order) as $invoice) {
                $invoice = trim($invoice);
                if ($invoice === '') {
                    continue;
                }
                $allCandidates[$invoice] = $invoice;
                $candidateToOrderIds[$invoice][] = $orderId;
            }

            if (strtolower((string) $order->channel) === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
                $tiktokUnresolved[$orderId] = $order;
            }
        }

        if ($allCandidates !== []) {
            foreach (array_chunk(array_values($allCandidates), 200) as $chunk) {
                Transaction::query()
                    ->where('type', Transaction::TYPE_SELL)
                    ->whereIn('invoice', $chunk)
                    ->pluck('invoice')
                    ->each(function (mixed $invoice) use (&$result, $candidateToOrderIds): void {
                        $invoice = (string) $invoice;
                        foreach ($candidateToOrderIds[$invoice] ?? [] as $orderId) {
                            if ($result[$orderId] === null) {
                                $result[$orderId] = $invoice;
                            }
                        }
                    });
            }
        }

        $tiktokStillUnresolved = [];
        foreach ($tiktokUnresolved as $orderId => $order) {
            if (($result[$orderId] ?? null) === null) {
                $tiktokStillUnresolved[$orderId] = $order;
            }
        }

        if ($tiktokStillUnresolved !== []) {
            $prefixed = $this->batchFindPrefixedSellInvoicesInTransactions(array_values($tiktokStillUnresolved));
            foreach ($prefixed as $orderId => $invoice) {
                if (($result[$orderId] ?? null) === null) {
                    $result[$orderId] = $invoice;
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<MarketplaceChannelOrder>  $orders
     * @return array<int, string> channel order id => invoice
     */
    private function batchFindPrefixedSellInvoicesInTransactions(array $orders): array
    {
        $orders = array_values(array_filter($orders, static function (MarketplaceChannelOrder $order): bool {
            return trim((string) $order->order_ref) !== '';
        }));

        if ($orders === []) {
            return [];
        }

        $rows = Transaction::query()
            ->where('type', Transaction::TYPE_SELL)
            ->where(function ($query) use ($orders): void {
                foreach ($orders as $order) {
                    $orderRef = trim((string) $order->order_ref);
                    $query->orWhere('invoice', $orderRef);
                    $prefixes = ['TT'];
                    if (strtoupper((string) ($order->commerce_platform ?? '')) === 'TOKOPEDIA') {
                        $prefixes[] = 'TP';
                    }
                    foreach ($prefixes as $prefix) {
                        $base = $prefix.'-'.$orderRef;
                        $query->orWhere('invoice', $base)
                            ->orWhere('invoice', 'like', $base.'-%');
                    }
                }
            })
            ->orderByDesc('id')
            ->get(['id', 'invoice']);

        $mapped = [];
        foreach ($orders as $order) {
            $orderId = (int) $order->id;
            $orderRef = trim((string) $order->order_ref);
            $prefixes = ['TT'];
            if (strtoupper((string) ($order->commerce_platform ?? '')) === 'TOKOPEDIA') {
                $prefixes[] = 'TP';
            }

            foreach ($rows as $row) {
                $invoice = (string) $row->invoice;
                if ($invoice === $orderRef) {
                    $mapped[$orderId] = $invoice;

                    break;
                }
                foreach ($prefixes as $prefix) {
                    $base = $prefix.'-'.$orderRef;
                    if ($invoice === $base || str_starts_with($invoice, $base.'-')) {
                        $mapped[$orderId] = $invoice;

                        break 2;
                    }
                }
            }
        }

        return $mapped;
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

        $key = 'prefixed_sell:'.implode('+', $prefixes).':'.$orderRef;
        $invoice = PageLookupMemo::remember($key, static fn () => Transaction::query()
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
            ->value('invoice'));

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

        return PageLookupMemo::rememberMany('jubelio_blocks', $invoices, $this->lookupJubelioQueueBlocks(...));
    }

    /**
     * @param  list<string>  $invoices
     * @return array<string, bool>
     */
    private function lookupJubelioQueueBlocks(array $invoices): array
    {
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

        $stopFeedingQueue = $this->jubelioCutoverGate->stopFeedingJubelioQueue();

        $blocked = [];
        foreach ($invoices as $invoice) {
            $hasTransaction = isset($txnInvoices[$invoice]);
            $nativeInvoice = $stopFeedingQueue && $this->jubelioCutoverGate->isNativeMarketplaceInvoice($invoice);
            $blocked[$invoice] = $rowsByInvoice
                ->get($invoice, collect())
                ->contains(function (Jubelioorder $row) use ($hasTransaction, $nativeInvoice): bool {
                    if ($this->isJubelioDeferredToNative($row)) {
                        return false;
                    }
                    if ((int) $row->status === 0) {
                        return ! $nativeInvoice;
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
            $postedId = (int) $channelOrder->posted_transaction_id;

            return Transaction::query()
                ->whereKey($postedId)
                ->where('type', Transaction::TYPE_SELL)
                ->exists();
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
            $jubelioStoreId = $this->resolveJubelioStoreIdForOrder($order);

            return $this->resiScanService->formatInvoice($marketplaceKey, $orderRef, $jubelioStoreId);
        }

        return $orderRef;
    }

    private function resolveJubelioStoreIdForOrder(MarketplaceChannelOrder $order): ?int
    {
        $sync = $this->marketplaceCustomerResolver->jubelioSyncForOrderInvoiceSuffix($order);
        if ($sync === null) {
            return null;
        }

        $storeId = (int) ($sync->jubelio_store_id ?? 0);

        return $storeId > 0 ? $storeId : null;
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

        if ($transactionId === null) {
            if ($invoice !== '' && $this->jubelioCutoverGate->isNativeMarketplaceInvoice($invoice)) {
                return $this->finishJubelioSellDeferredToOmnichannel($order, $runCount, $executedByUserId);
            }

            $message = JubelioOrderSyncStatus::MESSAGE_DUPLICATE_CLAIM_WITHOUT_TXN;
            $order->update([
                'run_count' => $runCount,
                'error_type' => JubelioOrderSyncStatus::ERROR_DUPLICATE,
                'error' => $message,
                'stock_error_items' => null,
                'status' => 2,
                'execute_by' => $executedByUserId ?? 0,
            ]);

            return [
                'success' => false,
                'message' => $message,
                'transaction_id' => null,
            ];
        }

        $message = "Transaksi sudah ada (SELL #{$transactionId}).";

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

    public function isGhostJubelioSellSuccess(Jubelioorder $order): bool
    {
        if ($order->type !== 'SELL' || (int) $order->status !== 2) {
            return false;
        }
        if ((int) $order->error_type !== JubelioOrderSyncStatus::SUCCESS) {
            return false;
        }
        $invoice = trim((string) ($order->invoice ?? ''));
        if ($invoice === '') {
            return false;
        }
        if ($this->existingSellTransactionId($invoice) !== null) {
            return false;
        }

        return $this->errorClaimsDuplicateTransaction((string) ($order->error ?? ''));
    }

    public function findGhostJubelioSellForInvoice(string $invoice): ?Jubelioorder
    {
        $invoice = trim($invoice);
        if ($invoice === '') {
            return null;
        }

        return Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('invoice', $invoice)
            ->orderByDesc('id')
            ->get()
            ->first(fn (Jubelioorder $row): bool => $this->isGhostJubelioSellSuccess($row));
    }

    /**
     * Reset a ghost SUCCESS row so cron or native post can proceed.
     */
    public function resetGhostJubelioSellSuccess(Jubelioorder $order): bool
    {
        if (! $this->isGhostJubelioSellSuccess($order)) {
            return false;
        }

        $order->update([
            'status' => 0,
            'error_type' => 0,
            'error' => null,
            'stock_error_items' => null,
            'run_count' => 0,
            'execute_by' => null,
        ]);

        return true;
    }

    /**
     * @return int Rows reset to pending
     */
    public function reconcileGhostJubelioSellSuccess(int $limit = 500): int
    {
        if ($limit <= 0) {
            return 0;
        }

        $updated = 0;

        Jubelioorder::query()
            ->where('type', 'SELL')
            ->where('status', 2)
            ->where('error_type', JubelioOrderSyncStatus::SUCCESS)
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (Jubelioorder $jubelioOrder) use (&$updated): void {
                if ($this->resetGhostJubelioSellSuccess($jubelioOrder)) {
                    $updated++;
                }
            });

        return $updated;
    }

    private function errorClaimsDuplicateTransaction(string $error): bool
    {
        $error = mb_strtolower(trim($error));
        if ($error === '') {
            return false;
        }

        return str_contains($error, 'transaksi sudah ada')
            || str_contains($error, 'transaction sudah ada');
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

        $query->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (MarketplaceChannelOrder $order) use (&$updated): void {
                if ($this->clearStalePostedTransactionId($order)) {
                    $order->refresh();
                    $updated++;
                }

                $existingInvoice = $this->resolveExistingSellInvoice($order);
                if ($existingInvoice === null) {
                    return;
                }

                $this->reconcileNativeSkipBecauseInvoiceExists($order, $existingInvoice);
                $updated++;
            });

        $stalePostedQuery = MarketplaceChannelOrder::query()
            ->whereIn('channel', $eligibility->allowedChannels())
            ->where('posted_transaction_id', '>', 0);

        $stalePostedQuery->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (MarketplaceChannelOrder $order) use (&$updated): void {
                if ($this->clearStalePostedTransactionId($order)) {
                    $updated++;
                }
            });

        return $updated;
    }

    /**
     * Backfill posted_transaction_id and mark matching Jubelio SELL queue rows success when txn already exists.
     */
    public function reconcileNativeSkipBecauseInvoiceExists(MarketplaceChannelOrder $order, string $invoice): void
    {
        $transactionId = $this->existingSellTransactionId($invoice);
        if ($transactionId === null) {
            return;
        }

        $this->backfillChannelOrderPosted($order, $transactionId);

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
