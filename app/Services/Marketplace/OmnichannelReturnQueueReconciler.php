<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Link an existing RETURN transaction or dismiss a marketplace return row without posting stock.
 */
class OmnichannelReturnQueueReconciler
{
    public function __construct(
        private OmnichannelPostReturnEligibility $eligibility,
        private MarketplaceReturnPostGuard $returnPostGuard,
        private OmnichannelMarketplaceReturnWorkflow $workflow,
    ) {}

    public function dismissColumnsReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'return_dismissed_at');
    }

    public function detectExistingReturnTransactionId(MarketplaceChannelOrder $order): ?int
    {
        $sellInvoice = $this->eligibility->resolveLinkedSellInvoice($order);
        if ($sellInvoice === '') {
            return null;
        }

        $returnInvoice = $this->eligibility->resolveReturnInvoice($order);

        $transactionId = $this->returnPostGuard->existingReturnForSellTransactionId($sellInvoice);
        if ($transactionId !== null) {
            return $transactionId;
        }

        return $this->returnPostGuard->existingReturnTransactionId($returnInvoice);
    }

    /**
     * One RETURN lookup for a paginated returns index page (avoids per-row transaction queries).
     *
     * @param  iterable<MarketplaceChannelOrder>|Collection<int, MarketplaceChannelOrder>  $orders
     * @return array<int, int> marketplace_channel_orders.id => transactions.id
     */
    public function detectExistingReturnTransactionIdsForOrders(iterable $orders): array
    {
        $sellInvoiceByOrderId = [];
        $returnInvoices = [];

        foreach ($orders as $order) {
            $sellInvoice = $this->eligibility->resolveSellInvoice($order);
            if ($sellInvoice === '') {
                continue;
            }

            $sellInvoiceByOrderId[(int) $order->id] = $sellInvoice;
            $returnInvoices[] = $this->eligibility->resolveReturnInvoice($order);
            $returnInvoices[] = $sellInvoice;
            $returnInvoices[] = 'SR-'.$sellInvoice;
            $returnInvoices[] = $this->returnPostGuard->resolveReturnInvoice($sellInvoice);
        }

        if ($sellInvoiceByOrderId === []) {
            return [];
        }

        $returnInvoices = array_values(array_unique(array_filter(
            $returnInvoices,
            static fn (string $invoice): bool => $invoice !== '',
        )));
        $sellInvoices = array_values(array_unique($sellInvoiceByOrderId));

        $rows = Transaction::query()
            ->where('type', Transaction::TYPE_RETURN)
            ->where(function ($match) use ($returnInvoices, $sellInvoices) {
                if ($returnInvoices !== []) {
                    $match->whereIn('invoice', $returnInvoices);
                }
                if ($sellInvoices !== []) {
                    if ($returnInvoices !== []) {
                        $match->orWhereIn('description', $sellInvoices);
                    } else {
                        $match->whereIn('description', $sellInvoices);
                    }
                }
            })
            ->orderByDesc('id')
            ->get(['id', 'invoice', 'description']);

        $txnBySellInvoice = [];
        $txnByReturnInvoice = [];

        foreach ($rows as $row) {
            $txnId = (int) $row->id;
            $desc = trim((string) ($row->description ?? ''));
            if ($desc !== '' && ! isset($txnBySellInvoice[$desc])) {
                $txnBySellInvoice[$desc] = $txnId;
            }

            $inv = trim((string) ($row->invoice ?? ''));
            if ($inv !== '' && ! isset($txnByReturnInvoice[$inv])) {
                $txnByReturnInvoice[$inv] = $txnId;
            }
        }

        $mapped = [];
        foreach ($sellInvoiceByOrderId as $orderId => $sellInvoice) {
            $txnId = $txnBySellInvoice[$sellInvoice]
                ?? $txnByReturnInvoice[$this->returnPostGuard->resolveReturnInvoice($sellInvoice)]
                ?? $txnByReturnInvoice['SR-'.$sellInvoice]
                ?? $txnByReturnInvoice[$sellInvoice]
                ?? null;

            if ($txnId !== null) {
                $mapped[$orderId] = $txnId;
            }
        }

        return $mapped;
    }

    public function isDismissed(MarketplaceChannelOrder $order): bool
    {
        if (! $this->dismissColumnsReady()) {
            return false;
        }

        return $order->return_dismissed_at !== null;
    }

    public function linkedSellExists(MarketplaceChannelOrder $order): bool
    {
        return $this->returnPostGuard->linkedSellExistsForOrder(
            $order,
            $this->eligibility->resolveSellInvoice($order),
        );
    }

    public function canDismissWithoutSell(MarketplaceChannelOrder $order): bool
    {
        if (! $this->dismissColumnsReady()) {
            return false;
        }

        if ((int) ($order->posted_return_transaction_id ?? 0) > 0 || $this->isDismissed($order)) {
            return false;
        }

        if ($this->linkedSellExists($order)) {
            return false;
        }

        return $this->eligibility->passesReturnGate($order);
    }

    /**
     * @throws \RuntimeException
     */
    public function linkExistingReturn(MarketplaceChannelOrder $order): int
    {
        if ((int) ($order->posted_return_transaction_id ?? 0) > 0) {
            throw new \RuntimeException('Return sudah ditandai diposting.');
        }

        if ($this->isDismissed($order)) {
            throw new \RuntimeException('Baris return sudah di-skip.');
        }

        $sellInvoice = $this->eligibility->resolveLinkedSellInvoice($order);
        $transactionId = $this->detectExistingReturnTransactionId($order);
        if ($transactionId === null) {
            throw new \RuntimeException('Transaksi RETURN untuk invoice jual tidak ditemukan.');
        }

        if (! $this->returnPostGuard->linkedSellExistsForOrder($order, $sellInvoice)) {
            throw new \RuntimeException('Invoice jual tidak ditemukan di Aria.');
        }

        $this->returnPostGuard->backfillChannelOrderReturnPosted($order, $transactionId);

        $returnInvoice = $this->eligibility->resolveReturnInvoice($order);
        $this->returnPostGuard->reconcileNativeSkipBecauseReturnExists($order->fresh(), $sellInvoice, $returnInvoice);

        return $transactionId;
    }

    /**
     * @throws \RuntimeException
     */
    public function dismiss(MarketplaceChannelOrder $order, User $user, ?string $note = null, bool $allowFromVerified = false): void
    {
        if (! $this->dismissColumnsReady()) {
            throw new \RuntimeException('Kolom skip retur belum dimigrasi.');
        }

        if ((int) ($order->posted_return_transaction_id ?? 0) > 0) {
            throw new \RuntimeException('Return sudah diposting — tidak bisa di-skip.');
        }

        if ($order->return_dismissed_at !== null) {
            return;
        }

        $noSell = ! $this->linkedSellExists($order);

        if (! $noSell && ! $allowFromVerified && $this->workflow->isPhysicallyVerified($order)) {
            throw new \RuntimeException('Sudah diverifikasi — gunakan Post atau tandai sudah diposting, bukan skip.');
        }

        $order->forceFill([
            'return_dismissed_at' => Carbon::now(),
            'return_dismissed_by' => (int) $user->id,
            'return_dismiss_note' => filled($note) ? mb_substr(trim($note), 0, 255) : null,
        ])->save();
    }

    /**
     * Puts a skipped row back in the queue ("Batalkan skip"): a skip is only a mark, nothing was posted, so
     * taking it away changes no stock. Needed when the row was skipped before its parcel arrived.
     *
     * @throws \RuntimeException
     */
    public function undismiss(MarketplaceChannelOrder $order): void
    {
        if (! $this->dismissColumnsReady()) {
            throw new \RuntimeException('Kolom skip retur belum dimigrasi.');
        }

        if ((int) ($order->posted_return_transaction_id ?? 0) > 0) {
            throw new \RuntimeException('Return sudah diposting.');
        }

        if ($order->return_dismissed_at === null) {
            return;
        }

        $order->forceFill([
            'return_dismissed_at' => null,
            // NOT NULL column: 0 is "nobody", as before the first skip.
            'return_dismissed_by' => 0,
            'return_dismiss_note' => null,
        ])->save();
    }

    /**
     * @return array{scanned: int, linked: int, dismissed: int, skipped: int, errors: list<string>}
     */
    public function reconcileBatch(bool $apply, ?int $limit = null): array
    {
        $stats = [
            'scanned' => 0,
            'linked' => 0,
            'dismissed' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        $query = $this->workflow->listQuery([
            'status' => OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION,
            'channel' => 'all',
        ]);

        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        foreach ($query->cursor() as $order) {
            $stats['scanned']++;

            if ((int) ($order->posted_return_transaction_id ?? 0) > 0) {
                $stats['skipped']++;

                continue;
            }

            if ($this->isDismissed($order)) {
                $stats['skipped']++;

                continue;
            }

            $transactionId = $this->detectExistingReturnTransactionId($order);

            if ($transactionId !== null) {
                if ($apply) {
                    try {
                        $this->linkExistingReturn($order);
                        $stats['linked']++;
                    } catch (\Throwable $e) {
                        $stats['errors'][] = $order->order_ref.': '.$e->getMessage();
                    }
                } else {
                    $stats['linked']++;
                }

                continue;
            }

            $stats['skipped']++;
        }

        return $stats;
    }
}
