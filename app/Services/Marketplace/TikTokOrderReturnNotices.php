<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderReturn;
use App\Models\MarketplaceWebhookEvent;
use App\Support\PageLookupMemo;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Returns a buyer opens after delivery on TikTok Shop / Tokopedia.
 *
 * TikTok keeps such an order at COMPLETED and reports the return in notices of its own: webhook type 12
 * (`order_id`, `return_id`, `return_type`, `return_status`, `return_role`, `update_time`). Get Order Detail
 * shows nothing of it, so these notices are the only way Aria learns that a parcel is coming back. Each
 * return is kept in `marketplace_order_returns` with its last status; the Returns page lists the order in
 * "Menunggu verifikasi" while a return that brings goods back is not cancelled or rejected. Nothing here
 * touches the SELL or the stock: the units come back only at Verify.
 *
 * Webhook type 2 (reverse status update) repeats the same return with numeric codes and is not read.
 */
class TikTokOrderReturnNotices
{
    public const TABLE = 'marketplace_order_returns';

    /** TikTok webhook type "return status change". */
    public const WEBHOOK_TYPE = 12;

    /** The buyer keeps the goods: money only, no parcel comes back to the gudang. */
    public const TYPE_REFUND_ONLY = 'REFUND';

    /**
     * A status that ends like this closed the return without a parcel: the buyer withdrew the request or it
     * was rejected (`RETURN_OR_REFUND_REQUEST_CANCEL`, `REFUND_OR_RETURN_REQUEST_REJECT`, and the
     * `REPLACEMENT_REQUEST_*` twins). `REJECT_RECEIVE_PACKAGE` does not end like this on purpose: the parcel
     * did arrive.
     *
     * @var list<string>
     */
    private const CLOSED_STATUS_SUFFIXES = ['CANCEL', 'CANCELLED', 'CANCELED', 'REJECT', 'REJECTED'];

    /**
     * How far along a status is, for two notices that carry the same `update_time` (TikTok sends
     * `..._COMPLETE` and `..._SUCCESS` in the same second). Seen on production: the first three and the two
     * finished ones; the rest are from TikTok's documentation.
     *
     * @var array<string, int>
     */
    private const STAGE_RANK = [
        'RETURN_OR_REFUND_REQUEST_PENDING' => 10,
        'REPLACEMENT_REQUEST_PENDING' => 10,
        'AWAITING_BUYER_RESPONSE' => 15,
        'AWAITING_BUYER_SHIP' => 20,
        'BUYER_SHIPPED_ITEM' => 30,
        'REJECT_RECEIVE_PACKAGE' => 40,
        'RETURN_OR_REFUND_REQUEST_SUCCESS' => 50,
        'REPLACEMENT_REQUEST_REFUND_SUCCESS' => 50,
        'RETURN_OR_REFUND_REQUEST_COMPLETE' => 60,
        'REPLACEMENT_REQUEST_COMPLETE' => 60,
    ];

    /** @var array<string, string> */
    private const STATUS_LABELS = [
        'RETURN_OR_REFUND_REQUEST_PENDING' => 'Pembeli minta retur, menunggu keputusan',
        'AWAITING_BUYER_RESPONSE' => 'Menunggu jawaban pembeli',
        'AWAITING_BUYER_SHIP' => 'Disetujui, menunggu pembeli kirim barang',
        'BUYER_SHIPPED_ITEM' => 'Barang sudah dikirim pembeli',
        'REJECT_RECEIVE_PACKAGE' => 'Paket retur ditolak seller',
        'RETURN_OR_REFUND_REQUEST_SUCCESS' => 'Retur selesai, dana dikembalikan',
        'RETURN_OR_REFUND_REQUEST_COMPLETE' => 'Retur selesai, dana dikembalikan',
        'RETURN_OR_REFUND_REQUEST_CANCEL' => 'Retur dibatalkan',
        'REFUND_OR_RETURN_REQUEST_REJECT' => 'Retur ditolak',
        'REPLACEMENT_REQUEST_PENDING' => 'Pembeli minta tukar barang, menunggu keputusan',
        'REPLACEMENT_REQUEST_REFUND_SUCCESS' => 'Tukar barang diganti refund',
        'REPLACEMENT_REQUEST_COMPLETE' => 'Tukar barang selesai',
        'REPLACEMENT_REQUEST_CANCEL' => 'Tukar barang dibatalkan',
        'REPLACEMENT_REQUEST_REJECT' => 'Tukar barang ditolak',
    ];

    /** @var array<string, string> */
    private const TYPE_LABELS = [
        'RETURN_AND_REFUND' => 'Retur barang',
        'REFUND' => 'Refund tanpa retur barang',
        'REPLACEMENT' => 'Tukar barang',
    ];

    public function tableReady(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * The return fields of a type 12 webhook body, or null when the body is something else.
     *
     * @param  array<string, mixed>  $payload
     * @return array{order_ref: string, return_ref: string, status: ?string, type: ?string, role: ?string, at: ?CarbonInterface}|null
     */
    public static function noticeFromPayload(array $payload): ?array
    {
        if ((string) ($payload['type'] ?? '') !== (string) self::WEBHOOK_TYPE) {
            return null;
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $orderRef = self::text($data['order_id'] ?? null);
        $returnRef = self::text($data['return_id'] ?? null);
        if ($orderRef === null || $returnRef === null) {
            return null;
        }

        $updateTime = $data['update_time'] ?? null;

        return [
            'order_ref' => $orderRef,
            'return_ref' => $returnRef,
            'status' => self::upper($data['return_status'] ?? null),
            'type' => self::upper($data['return_type'] ?? null),
            'role' => self::upper($data['return_role'] ?? null),
            'at' => is_numeric($updateTime) && (int) $updateTime > 0
                ? Carbon::createFromTimestamp((int) $updateTime, config('app.timezone'))
                : null,
        ];
    }

    /**
     * Keeps what one return notice says, unless a newer notice for the same return is already stored.
     *
     * @param  array<string, mixed>  $payload  the webhook body
     */
    public function recordFromWebhookPayload(array $payload): ?MarketplaceOrderReturn
    {
        $notice = self::noticeFromPayload($payload);
        if ($notice === null || ! $this->tableReady()) {
            return null;
        }

        $key = [
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'return_ref' => $notice['return_ref'],
        ];
        $values = [
            'order_ref' => $notice['order_ref'],
            'return_type' => $notice['type'],
            'return_status' => $notice['status'],
            'return_role' => $notice['role'],
            'marketplace_updated_at' => $notice['at'],
        ];

        // Two notices of one return can be handled at the same moment: the unique key lets one of them create.
        $created = MarketplaceOrderReturn::query()->createOrFirst($key, $values);
        if ($created->wasRecentlyCreated) {
            return $created;
        }

        return DB::transaction(function () use ($created, $notice, $values): MarketplaceOrderReturn {
            $row = MarketplaceOrderReturn::query()->whereKey($created->getKey())->lockForUpdate()->first() ?? $created;

            if (self::replaces($row->return_status, $row->marketplace_updated_at, $notice['status'], $notice['at'])) {
                // A later notice never takes away the type an earlier one gave.
                $values['return_type'] ??= $row->return_type;
                $row->fill($values)->save();
            }

            return $row;
        });
    }

    /**
     * True when a notice is newer than what is stored. Notices can arrive out of order; `update_time` decides,
     * and inside the same second the status that is further along.
     */
    public static function replaces(
        ?string $storedStatus,
        ?CarbonInterface $storedAt,
        ?string $status,
        ?CarbonInterface $at,
    ): bool {
        if ($storedAt !== null && $at !== null) {
            if ($at->gt($storedAt)) {
                return true;
            }
            if ($at->lt($storedAt)) {
                return false;
            }
        }

        $storedRank = self::STAGE_RANK[(string) $storedStatus] ?? null;
        $rank = self::STAGE_RANK[(string) $status] ?? null;

        return $storedRank === null || $rank === null || $rank >= $storedRank;
    }

    /**
     * Reads the order's stored return notices again, oldest first. For orders whose notices arrived before
     * this table existed, and for "Ambil data terbaru".
     *
     * @return int notices read
     */
    public function syncOrderFromStoredNotices(string $orderRef): int
    {
        $orderRef = trim($orderRef);
        if ($orderRef === '' || ! $this->tableReady() || ! Schema::hasTable('marketplace_webhook_events')) {
            return 0;
        }

        $read = 0;
        foreach ($this->storedNoticePayloads($orderRef) as $payload) {
            if ($this->recordFromWebhookPayload($payload) !== null) {
                $read++;
            }
        }

        return $read;
    }

    /**
     * What the order's stored notices add up to, without writing anything: one entry per return.
     *
     * @return array<string, array{order_ref: string, return_ref: string, status: ?string, type: ?string, role: ?string, at: ?CarbonInterface}>
     */
    public function foldStoredNotices(string $orderRef): array
    {
        $returns = [];
        foreach ($this->storedNoticePayloads(trim($orderRef)) as $payload) {
            $notice = self::noticeFromPayload($payload);
            if ($notice === null) {
                continue;
            }

            $current = $returns[$notice['return_ref']] ?? null;
            if ($current !== null && ! self::replaces($current['status'], $current['at'], $notice['status'], $notice['at'])) {
                continue;
            }

            $notice['type'] ??= $current['type'] ?? null;
            $returns[$notice['return_ref']] = $notice;
        }

        return $returns;
    }

    /**
     * @return list<array<string, mixed>> webhook bodies, oldest first
     */
    private function storedNoticePayloads(string $orderRef): array
    {
        if ($orderRef === '' || ! Schema::hasTable('marketplace_webhook_events')) {
            return [];
        }

        return MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->where('event_type', (string) self::WEBHOOK_TYPE)
            ->orderBy('received_at')
            ->orderBy('id')
            ->get(['id', 'payload'])
            ->map(static fn (MarketplaceWebhookEvent $event): array => is_array($event->payload) ? $event->payload : [])
            ->all();
    }

    /**
     * A parcel is expected back (or already came back): the return is not money-only and was not cancelled
     * or rejected. A finished return still counts, because the stock comes back only at Verify.
     */
    public static function bringsGoodsBack(?string $type, ?string $status): bool
    {
        return strtoupper(trim((string) $type)) !== self::TYPE_REFUND_ONLY
            && ! self::closedWithoutParcel($status);
    }

    public static function closedWithoutParcel(?string $status): bool
    {
        $status = strtoupper(trim((string) $status));
        foreach (self::CLOSED_STATUS_SUFFIXES as $suffix) {
            if (str_ends_with($status, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * SQL twin of {@see bringsGoodsBack()}, as the body of a whereExists on the orders table.
     */
    public function applyGoodsReturnExists(QueryBuilder $sub, string $ordersTable = 'marketplace_channel_orders'): void
    {
        $returns = self::TABLE;

        $sub->selectRaw('1')
            ->from($returns)
            ->whereColumn($returns.'.order_ref', $ordersTable.'.order_ref')
            ->where($returns.'.channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where(function (QueryBuilder $type) use ($returns): void {
                $type->whereNull($returns.'.return_type')
                    ->orWhere($returns.'.return_type', '!=', self::TYPE_REFUND_ONLY);
            })
            ->where(function (QueryBuilder $status) use ($returns): void {
                $status->whereNull($returns.'.return_status')
                    ->orWhere(function (QueryBuilder $open) use ($returns): void {
                        foreach (self::CLOSED_STATUS_SUFFIXES as $suffix) {
                            $open->where($returns.'.return_status', 'not like', '%'.$suffix);
                        }
                    });
            });
    }

    public function orderHasGoodsReturn(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return false;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return false;
        }

        return $this->goodsReturnByOrderRef([$orderRef])[$orderRef] ?? false;
    }

    /**
     * One query for a whole list page; {@see orderHasGoodsReturn()} then answers from it.
     *
     * @param  iterable<MarketplaceChannelOrder>  $orders
     */
    public function primeForOrders(iterable $orders): void
    {
        $this->goodsReturnByOrderRef($this->tikTokOrderRefs($orders));
    }

    /**
     * @param  list<string>  $orderRefs
     * @return array<string, bool>
     */
    private function goodsReturnByOrderRef(array $orderRefs): array
    {
        if ($orderRefs === []) {
            return [];
        }

        return PageLookupMemo::rememberMany('tiktok_goods_return', $orderRefs, function (array $refs): array {
            $answers = array_fill_keys($refs, false);
            foreach ($this->rowsForOrderRefs($refs) as $row) {
                if (self::bringsGoodsBack($row->return_type, $row->return_status)) {
                    $answers[(string) $row->order_ref] = true;
                }
            }

            return $answers;
        });
    }

    /**
     * What to show for each order: the return that brings goods back when there is one, else the newest.
     *
     * @param  iterable<MarketplaceChannelOrder>  $orders
     * @return array<int, array{return_ref: string, status: ?string, status_label: string, type: ?string, type_label: ?string, updated_at: ?CarbonInterface, brings_goods_back: bool, returns: int}> by order id
     */
    public function displayForOrders(iterable $orders): array
    {
        $idsByRef = [];
        foreach ($orders as $order) {
            if (strtolower((string) $order->channel) === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
                && trim((string) $order->order_ref) !== '') {
                $idsByRef[trim((string) $order->order_ref)] = (int) $order->id;
            }
        }

        $byRef = [];
        foreach ($this->rowsForOrderRefs(array_map('strval', array_keys($idsByRef))) as $row) {
            $byRef[(string) $row->order_ref][] = $row;
        }

        $display = [];
        foreach ($byRef as $orderRef => $rows) {
            usort($rows, static function (MarketplaceOrderReturn $a, MarketplaceOrderReturn $b): int {
                $goods = self::bringsGoodsBack($b->return_type, $b->return_status)
                    <=> self::bringsGoodsBack($a->return_type, $a->return_status);

                return $goods !== 0
                    ? $goods
                    : [$b->marketplace_updated_at?->getTimestamp() ?? 0, $b->id] <=> [$a->marketplace_updated_at?->getTimestamp() ?? 0, $a->id];
            });
            $row = $rows[0];

            $display[$idsByRef[$orderRef]] = [
                'return_ref' => (string) $row->return_ref,
                'status' => $row->return_status,
                'status_label' => self::statusLabel($row->return_status),
                'type' => $row->return_type,
                'type_label' => self::typeLabel($row->return_type),
                'updated_at' => $row->marketplace_updated_at,
                'brings_goods_back' => self::bringsGoodsBack($row->return_type, $row->return_status),
                'returns' => count($rows),
            ];
        }

        return $display;
    }

    /**
     * @return array{return_ref: string, status: ?string, status_label: string, type: ?string, type_label: ?string, updated_at: ?CarbonInterface, brings_goods_back: bool, returns: int}|null
     */
    public function displayForOrder(MarketplaceChannelOrder $order): ?array
    {
        return $this->displayForOrders([$order])[(int) $order->id] ?? null;
    }

    public static function statusLabel(?string $status): string
    {
        $status = strtoupper(trim((string) $status));

        return self::STATUS_LABELS[$status] ?? ($status !== '' ? $status : 'Status belum diketahui');
    }

    public static function typeLabel(?string $type): ?string
    {
        $type = strtoupper(trim((string) $type));

        return $type === '' ? null : (self::TYPE_LABELS[$type] ?? $type);
    }

    /**
     * @param  list<string>  $orderRefs
     * @return \Illuminate\Support\Collection<int, MarketplaceOrderReturn>
     */
    private function rowsForOrderRefs(array $orderRefs): \Illuminate\Support\Collection
    {
        if ($orderRefs === [] || ! $this->tableReady()) {
            return collect();
        }

        return MarketplaceOrderReturn::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->whereIn('order_ref', $orderRefs)
            ->get();
    }

    /**
     * @param  iterable<MarketplaceChannelOrder>  $orders
     * @return list<string>
     */
    private function tikTokOrderRefs(iterable $orders): array
    {
        $refs = [];
        foreach ($orders as $order) {
            $orderRef = trim((string) $order->order_ref);
            if ($orderRef !== '' && strtolower((string) $order->channel) === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
                $refs[$orderRef] = true;
            }
        }

        return array_map('strval', array_keys($refs));
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private static function upper(mixed $value): ?string
    {
        $value = self::text($value);

        return $value !== null ? strtoupper($value) : null;
    }
}
