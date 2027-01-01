<?php

namespace App\Models;

use App\Support\PageLookupMemo;
use Illuminate\Database\Eloquent\Model;

class MarketplaceOrderShadow extends Model
{
    public const CHANNEL_SHOPEE = 'shopee';

    public const COMPARE_PENDING = 'pending';

    public const COMPARE_MATCHED = 'matched';

    public const COMPARE_MISMATCH = 'mismatch';

    public const COMPARE_JUBELIO_MISSING = 'jubelio_missing';

    /** Post-cutover native marketplace sell — no jubelioorders row expected. */
    public const COMPARE_NATIVE_ONLY = 'native_only';

    public const LINE_COMPARE_MATCHED = 'matched';

    public const LINE_COMPARE_MISMATCH = 'mismatch';

    public const LINE_COMPARE_UNAVAILABLE = 'unavailable';

    public const LINE_COMPARE_SKIPPED = 'skipped';

    protected $fillable = [
        'channel',
        'shop_id',
        'external_order_sn',
        'channel_status',
        'last_push_code',
        'compare_status',
        'jubelio_invoice',
        'jubelio_order_status',
        'jubelio_order_id',
        'channel_payload',
        'line_summary',
        'jubelio_line_summary',
        'line_compare_status',
        'compare_note',
        'last_event_at',
    ];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'last_push_code' => 'integer',
            'jubelio_order_id' => 'integer',
            'channel_payload' => 'array',
            'line_summary' => 'array',
            'jubelio_line_summary' => 'array',
            'last_event_at' => 'datetime',
        ];
    }

    public static function forOrder(string $channel, string $orderRef): ?self
    {
        return PageLookupMemo::remember("order_shadow:{$channel}:{$orderRef}", static fn (): ?self => self::query()
            ->where('channel', $channel)
            ->where('external_order_sn', $orderRef)
            ->first());
    }

    public function detailLoaded(): bool
    {
        if (! is_array($this->channel_payload)) {
            return false;
        }

        $orderRow = $this->channel_payload['response']['order_list'][0] ?? null;

        return is_array($orderRow);
    }

    public function detailFresh(): bool
    {
        if (! $this->detailLoaded()) {
            return false;
        }

        $ttl = (int) config('services.shopee_push.shadow_detail_ttl_seconds', 300);
        if ($ttl <= 0) {
            return true;
        }

        return $this->updated_at !== null && $this->updated_at->greaterThan(now()->subSeconds($ttl));
    }
}
