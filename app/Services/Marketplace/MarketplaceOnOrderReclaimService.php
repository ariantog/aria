<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderMove;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWebhookEvent;
use App\Models\OmnichannelSetting;
use App\Models\WarehouseItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Repair for orders hit before {@see MarketplaceOnOrderCompletedRelease} learned to wait for the SELL: they
 * completed (or were cancelled after shipping) without a SELL, their reservation was deleted and the
 * units went back into warehouse_item.quantity although the parcel is gone.
 *
 * The correction puts the reservation back, in the order's own gudang, through the model events
 * ({@see MarketplaceOnOrderQtyMover}): quantity goes down again and the SELL posted later consumes the
 * row, so the units still leave quantity exactly once. Orders that have a reservation or a SELL are
 * never candidates, so a second run changes nothing.
 */
class MarketplaceOnOrderReclaimService
{
    public const PROOF_CONVERTED = 'converted';

    public const PROOF_ARRIVED_AFTER = 'arrived_after_start';

    public function __construct(
        private MarketplaceSellPostGuard $sellPostGuard,
        private MarketplaceOnOrderCancelRelease $cancelRelease,
        private OmnichannelPostSellEligibility $sellEligibility,
        private OmnichannelFlexiSellWarehouseResolver $flexiSellWarehouseResolver,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private MarketplaceOnOrderLedgerSync $ledgerSync,
        private OmnichannelPostSellOrderFlagsRefresher $flagsRefresher,
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

    /**
     * What `omnichannel:on-order-qty-convert --execute` wrote down: units it took out of quantity per
     * order, and the leftover rows it deleted with the units those rows still held.
     *
     * @return array{started_at: ?Carbon, units_by_order: array<string, float>, items_by_order: array<string, array<int, array{sku: string, qty: float}>>, stale_rows: int, stale_units: float}
     */
    public function conversionLog(): array
    {
        $log = ['started_at' => null, 'units_by_order' => [], 'items_by_order' => [], 'stale_rows' => 0, 'stale_units' => 0.0];
        $disk = Storage::disk('local');

        foreach ($disk->files(OmnichannelOnOrderQtyConversionService::LOG_DIR) as $path) {
            if (preg_match('/convert-(\d{8}-\d{6})-[0-9a-f]+\.csv$/', $path, $m) !== 1) {
                continue;
            }

            $at = Carbon::createFromFormat('Ymd-His', $m[1]);
            if ($log['started_at'] === null || $at->lt($log['started_at'])) {
                $log['started_at'] = $at;
            }

            $lines = preg_split('/\R/', trim((string) $disk->get($path))) ?: [];
            $header = str_getcsv((string) array_shift($lines));
            foreach ($lines as $line) {
                $values = str_getcsv($line);
                if (count($values) !== count($header)) {
                    continue;
                }

                $row = array_combine($header, $values);
                if (($row['event'] ?? '') === 'stale_cleaned') {
                    $log['stale_rows']++;
                    $log['stale_units'] += (float) ($row['moved_before'] ?? 0);
                } elseif ((float) ($row['units'] ?? 0) > MarketplaceOnOrderQtyMover::EPSILON) {
                    $key = $this->orderKey((string) $row['channel'], (string) $row['order_ref']);
                    $log['units_by_order'][$key] = ($log['units_by_order'][$key] ?? 0.0) + (float) $row['units'];
                    // The reserved qty, not added up: a second run logs the same reservation again.
                    $log['items_by_order'][$key][(int) $row['item_id']] = [
                        'sku' => (string) $row['sku'],
                        'qty' => (float) $row['reserved_qty'],
                    ];
                }
            }
        }

        return $log;
    }

    /**
     * When reservations started to take units out of quantity: the old switch turned on, or the first
     * conversion run, whichever is earlier.
     */
    public function ruleStartedAt(): ?Carbon
    {
        $starts = array_filter([$this->conversionLog()['started_at'], $this->switchTurnedOnAt()]);

        return $starts === [] ? null : min($starts);
    }

    private function switchTurnedOnAt(): ?Carbon
    {
        if (! Schema::hasTable('omnichannel_settings')) {
            return null;
        }

        $row = OmnichannelSetting::query()
            ->where('key', OmnichannelSettingStore::KEY_ON_ORDER_MOVES_QTY)
            ->where('value', '1')
            ->first();

        return $row?->updated_at !== null ? Carbon::parse($row->updated_at) : null;
    }

    /**
     * @param  list<string>  $orderRefs  Only these orders (empty = all)
     * @return list<array{order: MarketplaceChannelOrder, proof: ?string, skip: ?string, lines: list<array{item_id: int, sku: string, qty: float, would_take: float}>}>
     */
    public function plan(Carbon $since, array $orderRefs = []): array
    {
        $log = $this->conversionLog();
        $converted = $log['units_by_order'];
        $convertedRefs = array_map(static fn (string $key): string => explode('|', $key, 2)[1], array_keys($converted));
        $shelf = [];
        $plan = [];

        MarketplaceChannelOrder::query()
            ->whereIn('order_status', ['COMPLETED', 'TO_RETURN', 'CANCEL', 'CANCELLED', 'CANCELED'])
            ->when($orderRefs !== [], fn ($q) => $q->whereIn('order_ref', $orderRefs))
            ->where(function ($q) use ($since, $convertedRefs): void {
                $q->where('last_event_at', '>=', $since);
                foreach (array_chunk($convertedRefs, 500) as $refs) {
                    $q->orWhereIn('order_ref', $refs);
                }
            })
            ->whereNotExists(function ($q): void {
                $q->from('marketplace_on_order_reservations as r')
                    ->whereColumn('r.channel', 'marketplace_channel_orders.channel')
                    ->whereColumn('r.order_ref', 'marketplace_channel_orders.order_ref');
            })
            ->chunkById(200, function ($orders) use ($since, $log, $orderRefs, &$shelf, &$plan): void {
                foreach ($orders as $order) {
                    $row = $this->planOrder($order, $since, $log, in_array((string) $order->order_ref, $orderRefs, true), $shelf);
                    if ($row !== null) {
                        $plan[] = $row;
                    }
                }
            });

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $log  {@see conversionLog()}
     * @param  bool  $named  The user asked for this order by number
     * @param  array<string, float>  $shelf  Simulated quantity per gudang + item, shared by all planned orders
     * @return array{order: MarketplaceChannelOrder, proof: ?string, skip: ?string, lines: list<array{item_id: int, sku: string, qty: float, would_take: float}>}|null Null: this order cannot have been hit
     */
    private function planOrder(MarketplaceChannelOrder $order, Carbon $since, array $log, bool $named, array &$shelf): ?array
    {
        $cancelled = $this->sellEligibility->orderIsCancelled($order);
        // FLEXI never reserves; an order with a SELL is done; a cancel before shipping gave back correctly.
        if ($this->flexiSellWarehouseResolver->flexiShopIdForOrder($order) > 0
            || $this->sellPostGuard->nativeAlreadyPosted($order)
            || ($cancelled && ! $this->cancelRelease->shouldSkipCancelRelease($order))) {
            return null;
        }

        $row = ['order' => $order, 'proof' => $this->proof($order, $since, $log['units_by_order']), 'skip' => null, 'lines' => []];
        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($row['proof'] === null) {
            $row['skip'] = 'Tidak ada bukti unitnya pernah diambil dari qty';
        } elseif (filled($order->ops_manually_finished_at ?? null)) {
            $row['skip'] = 'Ditandai selesai manual, cek sendiri';
        } elseif ($warehouseId <= 0) {
            $row['skip'] = 'Gudang Aria belum dipetakan';
        } elseif (! Addrbook::withTrashed()->whereKey($warehouseId)->where('type', Addrbook::TYPE_WAREHOUSE)->exists()) {
            $row['skip'] = 'Bukan gudang fisik';
        }
        if ($row['skip'] !== null) {
            return $row;
        }

        // TikTok pushes carry no item lines, but the conversion wrote down what the order had reserved.
        $items = $this->reservableQtyByItem($order)
            ?: ($log['items_by_order'][$this->orderKey((string) $order->channel, (string) $order->order_ref)] ?? []);
        if ($cancelled && ! $named) {
            // Aria can only tell that the marketplace called it shipped, not that the parcel is really gone.
            $row['skip'] = 'Order batal: pastikan paketnya memang sudah keluar gudang, lalu jalankan dengan --order='.$order->order_ref;
            foreach ($items as $itemId => $line) {
                $row['lines'][] = ['item_id' => $itemId, 'sku' => $line['sku'], 'qty' => $line['qty'], 'would_take' => 0.0];
            }

            return $row;
        }

        foreach ($items as $itemId => $line) {
            $key = $warehouseId.':'.$itemId;
            $shelf[$key] ??= max(0.0, (float) WarehouseItem::query()
                ->where('warehouse_id', $warehouseId)
                ->where('item_id', $itemId)
                ->value('quantity'));
            $take = round(min($line['qty'], $shelf[$key]), 2);
            $shelf[$key] -= $take;
            $row['lines'][] = ['item_id' => $itemId, 'sku' => $line['sku'], 'qty' => $line['qty'], 'would_take' => $take];
        }
        if ($row['lines'] === []) {
            $row['skip'] = 'Baris item tidak ditemukan / SKU belum tertaut';
        }

        return $row;
    }

    /**
     * Put the reservation back. Everything is checked again under the order lock: a SELL or a
     * reservation that appeared since the plan means there is nothing left to correct.
     *
     * @param  array{order: MarketplaceChannelOrder, lines: list<array{item_id: int, sku: string, qty: float, would_take: float}>}  $planned
     * @return float|null Units taken out of quantity; null = nothing to correct any more
     */
    public function reclaim(array $planned): ?float
    {
        $taken = DB::transaction(function () use ($planned): ?float {
            $order = MarketplaceChannelOrder::query()->whereKey($planned['order']->id)->lockForUpdate()->first();
            if ($order === null
                || $this->sellPostGuard->nativeAlreadyPosted($order)
                || $this->cancelRelease->hasActiveReservations((string) $order->channel, (string) $order->order_ref)) {
                return null;
            }

            $taken = 0.0;
            foreach ($planned['lines'] as $line) {
                $reservation = MarketplaceOnOrderMoveHistory::within(
                    MarketplaceOnOrderMove::REASON_CORRECTION,
                    fn () => MarketplaceOnOrderReservation::query()->create([
                        'channel' => strtolower((string) $order->channel),
                        'order_ref' => (string) $order->order_ref,
                        'warehouse_id' => (int) $order->aria_warehouse_id,
                        'item_id' => $line['item_id'],
                        'qty' => $line['qty'],
                    ]),
                );
                $taken += (float) $reservation->fresh()->qty_moved;
                $this->ledgerSync->syncPair((int) $order->aria_warehouse_id, $line['item_id']);
            }

            return $taken;
        });

        if ($taken !== null) {
            Log::info('Omnichannel on_order reclaim: units of a shipped order taken out of quantity again', [
                'channel' => $planned['order']->channel,
                'order_ref' => $planned['order']->order_ref,
                'warehouse_id' => (int) $planned['order']->aria_warehouse_id,
                'units' => $taken,
            ]);
            $this->flagsRefresher->refreshOrder($planned['order']->fresh());
        }

        return $taken;
    }

    /**
     * Proof that this order's units had been taken out of quantity, so losing the reservation put them back.
     *
     * @param  array<string, float>  $converted
     */
    private function proof(MarketplaceChannelOrder $order, Carbon $since, array $converted): ?string
    {
        if (isset($converted[$this->orderKey((string) $order->channel, (string) $order->order_ref)])) {
            return self::PROOF_CONVERTED;
        }

        if (! Schema::hasTable('marketplace_webhook_events')) {
            return null;
        }

        // Reservations are made on the first "ready to pack" push. Not first_received_at: an old order
        // imported later as COMPLETED never reserved anything.
        $channel = strtolower((string) $order->channel);
        $reservedAt = MarketplaceWebhookEvent::query()
            ->where('channel', $channel)
            ->where('order_ref', (string) $order->order_ref)
            ->whereIn('order_status', array_merge(
                $this->opsBucket->statusesForBucket($channel, MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED),
                $this->opsBucket->statusesForBucket($channel, MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP),
            ))
            ->min('received_at');

        return $reservedAt !== null && Carbon::parse($reservedAt)->gte($since) ? self::PROOF_ARRIVED_AFTER : null;
    }

    /**
     * Same line source and SKU lookup as a reservation on arrival; one SKU on two lines is added up.
     *
     * @return array<int, array{sku: string, qty: float}>
     */
    private function reservableQtyByItem(MarketplaceChannelOrder $order): array
    {
        $byItem = [];
        foreach ($this->lineResolver->persistedLinesForOrder($order, includeOnOrderFallbacks: false) as $line) {
            $item = $this->itemMatcher->resolveItemForOnOrderReservation((string) $order->channel, $line);
            $qty = (float) ($line['qty'] ?? 0);
            if (! $item instanceof Item || ! $item->tracksInventory() || $qty <= 0) {
                continue;
            }

            $byItem[(int) $item->id] ??= ['sku' => (string) $item->code, 'qty' => 0.0];
            $byItem[(int) $item->id]['qty'] += $qty;
        }

        return $byItem;
    }

    private function orderKey(string $channel, string $orderRef): string
    {
        return strtolower(trim($channel)).'|'.trim($orderRef);
    }
}
