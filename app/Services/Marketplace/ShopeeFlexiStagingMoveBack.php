<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Undo of {@see ShopeeFlexiStagingMovePoster}: brings an order's units back from the FLEXI gudang to the
 * gudang they came from when the order is cancelled / returned and has no SELL (ari, 2026-12-31).
 *
 * - Cancelled while the parcel is still in the warehouse: automatic, right after the cancel push.
 * - Already shipped, then cancelled / returned: treated as a return, only on Returns → Verify.
 *
 * Always the exact lines of the order's own FLEXI-STG-* MOVE, posted once as FLEXI-BACK-*. Never
 * touches on_order. Keyed on the MOVE, not on shop_ref: the unified row may carry either shop.
 *
 * Staff also bring units back by hand, as a MOVE out of the FLEXI gudang with the same FLEXI-STG-* number.
 * Those units are back already: {@see linesOf} leaves them out, or another order's units would be taken.
 */
class ShopeeFlexiStagingMoveBack
{
    public const INVOICE_PREFIX = 'FLEXI-BACK-';

    /** Shopee statuses that prove the courier has (had) the parcel. */
    private const SHIPPED_STATUSES = ['SHIPPED', 'TO_CONFIRM_RECEIVE', 'TO_RETURN', 'COMPLETED'];

    public function __construct(
        private ShopeeFlexiStagingMovePoster $movePoster,
        private ShopeeFlexiStagingMovePostSync $postSync,
        private OmnichannelFlexiStagingMovePostSyncSettings $postSyncSettings,
        private OmnichannelOnOrderListingSyncSettings $listingSyncSettings,
        private MarketplaceSellPostGuard $sellPostGuard,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
        private OmnichannelReturnMarketplaceQtyAligner $returnQtyAligner,
        private OmnichannelReturnLineExclusions $lineExclusions,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
    ) {}

    public static function invoiceFor(string $orderRef): string
    {
        return self::INVOICE_PREFIX.ShopeeFlexiStagingMovePoster::orderSlug($orderRef);
    }

    public static function movedBack(string $orderRef): bool
    {
        return trim($orderRef) !== '' && Transaction::query()
            ->where('type', Transaction::TYPE_MOVE)
            ->where('invoice', self::invoiceFor($orderRef))
            ->exists();
    }

    /**
     * The order's own MOVE into the FLEXI gudang while its units are still there: not moved back (by Aria or
     * by hand), not sold.
     */
    public function openMove(MarketplaceChannelOrder $order): ?Transaction
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '' || strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return null;
        }

        $move = Transaction::query()
            ->where('type', Transaction::TYPE_MOVE)
            ->where('invoice', ShopeeFlexiStagingMovePoster::moveInvoice($orderRef))
            ->orderBy('id')
            ->first();

        if ($move === null
            || self::movedBack($orderRef)
            || $this->sellPostGuard->nativeAlreadyPosted($order)
            || $this->linesOf($move) === []) {
            return null;
        }

        return $move;
    }

    public function isCancelled(MarketplaceChannelOrder $order): bool
    {
        return $this->statusPresenter->isTerminalCancelledStatus(
            (string) $order->channel,
            MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status),
        );
    }

    /**
     * Same "left the warehouse" signals as ordinary orders (scan, Sudah diserahkan kurir), plus Shopee
     * having reported the parcel as shipped: FLEXI orders often ship without a scan in Aria.
     *
     * @return string|null Why the parcel counts as gone; null = still in the warehouse
     */
    public function leftWarehouseReason(MarketplaceChannelOrder $order, ?string $previousStatus = null): ?string
    {
        if (filled($order->ready_to_ship_cleared_at ?? null)) {
            return 'sudah diserahkan kurir';
        }
        if (filled($order->awb_scanned_at ?? null)) {
            return 'AWB sudah discan';
        }
        if (filled($order->ops_manually_finished_at ?? null)) {
            return 'ditandai selesai manual';
        }

        $previous = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($previousStatus);
        if (in_array($previous, self::SHIPPED_STATUSES, true)) {
            return 'status Shopee '.$previous;
        }

        $shipped = Schema::hasTable('marketplace_webhook_events')
            ? MarketplaceWebhookEvent::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', (string) $order->order_ref)
                ->whereIn('order_status', self::SHIPPED_STATUSES)
                ->value('order_status')
            : null;

        return $shipped !== null ? 'status Shopee '.$shipped : null;
    }

    /**
     * Cancel push / reconcile: give the units back at once when the parcel never left. Never throws, a
     * failed move back must not break the webhook; the order then stays open on the Returns page and in
     * omnichannel:flexi-move-back-cancelled.
     *
     * @return array{posted: bool, move_id: int|null, held: ?string, error: ?string}
     */
    public function afterCancel(MarketplaceChannelOrder $order, ?string $previousStatus = null): array
    {
        $result = ['posted' => false, 'move_id' => null, 'held' => null, 'error' => null];

        try {
            if (! $this->isCancelled($order) || $this->openMove($order) === null) {
                return $result;
            }

            $result['held'] = $this->leftWarehouseReason($order, $previousStatus);
            if ($result['held'] !== null) {
                return $result;
            }

            $result = array_merge($result, $this->post($order));
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        if ($result['error'] !== null) {
            Log::warning('FLEXI move back after cancel failed', [
                'order_ref' => $order->order_ref,
                'message' => $result['error'],
            ]);

            return $result;
        }

        $this->syncListings((int) $result['move_id'], (string) $order->order_ref);

        return $result;
    }

    /**
     * Returns → Verify can bring this order's units back: shipped or cancelled, nothing sold, full return.
     * A partial return still needs a SELL for the units the buyer keeps, so it takes the normal route.
     */
    public function canBringBackOnVerify(MarketplaceChannelOrder $order): bool
    {
        $status = MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey($order->order_status);
        $cancelled = $this->isCancelled($order);
        if (! $cancelled && $status !== 'TO_RETURN') {
            return false;
        }

        $move = $this->openMove($order);
        if ($move === null) {
            return false;
        }

        return $cancelled || $this->returnCoversMove($order, $move);
    }

    /**
     * No listing push here: stock sync after a verified return stays a manual button (PR #1497).
     *
     * @return array{posted: bool, move_id: int|null, error: ?string}|null null = not a FLEXI move-back case
     */
    public function onReturnVerified(MarketplaceChannelOrder $order): ?array
    {
        if (! $this->canBringBackOnVerify($order)) {
            return null;
        }

        try {
            $exceptItemIds = $this->excludedItemIds($order);

            return DB::transaction(function () use ($order, $exceptItemIds): array {
                $result = $this->post($order, $exceptItemIds);
                if ($result['posted']) {
                    // Same marker as a posted RETURN: the row leaves the Returns queue.
                    $order->forceFill([
                        'posted_return_transaction_id' => $result['move_id'],
                        'posted_return_at' => now(),
                    ])->save();
                }

                return $result;
            });
        } catch (Throwable $e) {
            Log::warning('FLEXI move back on return verify failed', [
                'order_ref' => $order->order_ref,
                'message' => $e->getMessage(),
            ]);

            return ['posted' => false, 'move_id' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Units the FLEXI gudang cannot cover (another order or a manual move took them).
     */
    public function stagingShortage(Transaction $move): ?string
    {
        return $this->shortage((int) $move->receiver_id, $this->linesOf($move));
    }

    /**
     * @param  list<int>  $exceptItemIds  Lines ops excluded on the Returns page: they stay where they are
     * @return array{posted: bool, move_id: int|null, error: ?string}
     */
    private function post(MarketplaceChannelOrder $order, array $exceptItemIds = []): array
    {
        $openMoveId = $this->openMove($order)?->id;

        return DB::transaction(function () use ($order, $openMoveId, $exceptItemIds): array {
            // Two cancel pushes (or a push and Verify) at once: the second waits on this lock. Both reads
            // lock, so they see the other's committed FLEXI-BACK-* instead of an older snapshot.
            $move = $openMoveId !== null
                ? Transaction::query()->whereKey($openMoveId)->lockForUpdate()->first()
                : null;
            $back = Transaction::query()
                ->where('type', Transaction::TYPE_MOVE)
                ->where('invoice', self::invoiceFor((string) $order->order_ref))
                ->lockForUpdate()
                ->first(['id']);
            if ($move === null || $back !== null) {
                return ['posted' => false, 'move_id' => null, 'error' => 'Unit FLEXI sudah dikembalikan atau sudah terjual.'];
            }

            $lines = array_values(array_filter(
                $this->linesOf($move),
                static fn (array $line): bool => ! in_array($line['itemId'], $exceptItemIds, true),
            ));
            if ($lines === []) {
                return ['posted' => false, 'move_id' => null, 'error' => 'Tidak ada baris untuk dikembalikan dari gudang FLEXI.'];
            }

            $shortage = $this->shortage((int) $move->receiver_id, $lines);
            if ($shortage !== null) {
                return ['posted' => false, 'move_id' => null, 'error' => $shortage];
            }

            $orderRef = (string) $order->order_ref;

            return [
                'posted' => true,
                'move_id' => $this->movePoster->createMoveTransaction(
                    (int) $move->receiver_id,
                    (int) $move->sender_id,
                    self::invoiceFor($orderRef),
                    'Shopee FLEXI kembali ke gudang asal ('.$orderRef.')',
                    $lines,
                ),
                'error' => null,
            ];
        });
    }

    /**
     * The MOVE's lines that are still in the FLEXI gudang, so without the units staff moved out by hand.
     *
     * @return list<array{itemId: int, quantity: float, price: float, subtotal: float}>
     */
    private function linesOf(Transaction $move): array
    {
        $movedOut = $this->movedOutByHand($move);
        $lines = [];

        foreach (TransactionDetail::query()->where('transaction_id', $move->id)->orderBy('id')->get() as $detail) {
            $itemId = (int) $detail->item_id;
            $moved = (float) $detail->quantity;
            if ($itemId <= 0 || $moved <= 0) {
                continue;
            }

            $gone = min($moved, max(0.0, $movedOut[$itemId] ?? 0.0));
            if ($gone > 0) {
                $movedOut[$itemId] -= $gone;
            }
            if ($moved > $gone) {
                $lines[] = [
                    'itemId' => $itemId,
                    'quantity' => $moved - $gone,
                    'price' => (float) $detail->price,
                    'subtotal' => (float) $detail->total * ($moved - $gone) / $moved,
                ];
            }
        }

        return $lines;
    }

    /**
     * Net units per item that other MOVEs with this order's FLEXI-STG-* number took out of the FLEXI gudang
     * (a hand-typed MOVE back in counts against one out).
     *
     * @return array<int, float>
     */
    private function movedOutByHand(Transaction $move): array
    {
        $flexiId = (int) $move->receiver_id;
        $moves = Transaction::query()
            ->where('type', Transaction::TYPE_MOVE)
            ->where('invoice', $move->invoice)
            ->whereKeyNot($move->id)
            ->where(fn ($query) => $query->where('sender_id', $flexiId)->orWhere('receiver_id', $flexiId))
            ->pluck('sender_id', 'id');
        if ($moves->isEmpty()) {
            return [];
        }

        $movedOut = [];
        foreach (TransactionDetail::query()->whereIn('transaction_id', $moves->keys())->get() as $detail) {
            $itemId = (int) $detail->item_id;
            $sign = (int) $moves[$detail->transaction_id] === $flexiId ? 1 : -1;
            $movedOut[$itemId] = ($movedOut[$itemId] ?? 0.0) + $sign * (float) $detail->quantity;
        }

        return $movedOut;
    }

    /**
     * @param  list<array{itemId: int, quantity: float}>  $lines
     */
    private function shortage(int $warehouseId, array $lines): ?string
    {
        $needed = [];
        foreach ($lines as $line) {
            $needed[$line['itemId']] = ($needed[$line['itemId']] ?? 0.0) + $line['quantity'];
        }

        $available = WarehouseItem::query()
            ->with('item:id,code')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('item_id', array_keys($needed))
            ->get()
            ->keyBy('item_id');

        $short = [];
        foreach ($needed as $itemId => $qty) {
            $row = $available->get($itemId);
            $have = (float) ($row?->quantity ?? 0);
            if ($qty > $have) {
                $short[] = ($row?->item?->code ?? '#'.$itemId)." (ada: {$have}, perlu: {$qty})";
            }
        }

        return $short === [] ? null : 'Stok gudang FLEXI tidak cukup untuk dikembalikan: '.implode(', ', $short);
    }

    private function returnCoversMove(MarketplaceChannelOrder $order, Transaction $move): bool
    {
        $returned = $this->returnQtyAligner->explicitReturnOverlay($order);
        if ($returned === null) {
            return true;
        }

        $moved = [];
        foreach ($this->linesOf($move) as $line) {
            $moved[$line['itemId']] = ($moved[$line['itemId']] ?? 0.0) + $line['quantity'];
        }
        foreach ($moved as $itemId => $qty) {
            if ((float) ($returned['by_item_id'][$itemId] ?? 0) < $qty) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<int>
     */
    private function excludedItemIds(MarketplaceChannelOrder $order): array
    {
        $excluded = $this->lineExclusions->excludedKeys($order);
        if ($excluded === []) {
            return [];
        }

        $channel = (string) $order->channel;
        $ids = [];
        foreach ($this->lineResolver->persistedLinesForOrder($order) as $line) {
            if (! in_array($this->lineExclusions->lineKey($channel, $line), $excluded, true)) {
                continue;
            }
            foreach ($this->itemMatcher->match($channel, [$line], (string) ($order->shop_ref ?? ''))['items'] as $item) {
                $ids[] = (int) $item['itemId'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * TikTok / Tokopedia (and Jubelio when that switch is on) get the new number, under the same switches
     * as the MOVE into the FLEXI gudang. Never Shopee: Shopee FLEXI syncs its own stock.
     */
    private function syncListings(int $moveBackId, string $orderRef): void
    {
        try {
            $trigger = MarketplaceListingStockPusher::TRIGGER_FLEXI_STAGING_MOVE_BACK;
            $this->postSync->afterSuccessfulMove($moveBackId, $orderRef, $trigger);

            if ($this->listingSyncSettings->flexiEnabled() && ! $this->postSyncSettings->tiktokEnabled()) {
                $this->postSync->pushTikTokListingsAtReceiver($moveBackId, $orderRef, $trigger);
            }
        } catch (Throwable $e) {
            Log::warning('FLEXI move back listing sync failed', [
                'order_ref' => $orderRef,
                'move_id' => $moveBackId,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
