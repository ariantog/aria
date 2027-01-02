<?php

namespace App\Services\Marketplace;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * List filter for two-step AWB document state on Current orders.
 */
class OmnichannelAwbStateOrderFilter
{
    public const READY = 'ready';

    public const PENDING = 'pending';

    public const NOT_REQUESTED = 'none';

    public const PRINTED = 'printed';

    /** @var list<string> */
    public const ALLOWED = [
        self::READY,
        self::PENDING,
        self::NOT_REQUESTED,
        self::PRINTED,
    ];

    public static function columnsAvailable(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')
            && Schema::hasColumn('marketplace_channel_orders', 'awb_document_requested_at');
    }

    public static function normalize(?string $value): ?string
    {
        $filter = strtolower(trim((string) $value));
        if ($filter === '') {
            return null;
        }

        return in_array($filter, self::ALLOWED, true) ? $filter : null;
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function apply(Builder $query, ?string $awbState): void
    {
        $awbState = self::normalize($awbState);
        if ($awbState === null || ! self::columnsAvailable()) {
            return;
        }

        match ($awbState) {
            self::READY => $query->whereNotNull('awb_document_ready_at'),
            self::PENDING => $query->whereNotNull('awb_document_requested_at')
                ->whereNull('awb_document_ready_at'),
            self::NOT_REQUESTED => $this->applyNotRequested($query),
            self::PRINTED => $this->applyPrinted($query),
            default => null,
        };
    }

    /**
     * Only orders that can still need an AWB. Without this the filter also listed every finished order from
     * before staff used Minta AWB in Aria: 5,500 of November alone, next to 30 open ones (ari, 2027-01-02).
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyNotRequested(Builder $query): void
    {
        $query->whereNull('awb_document_requested_at')
            ->where(fn (Builder $q) => $q->whereNull('order_status')
                ->orWhereNotIn('order_status', MarketplaceOrderStatusCheck::FINISHED_STATUSES));

        if (Schema::hasColumn('marketplace_channel_orders', 'ops_manually_finished_at')) {
            $query->whereNull('ops_manually_finished_at');
        }
        if (Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            $query->where('posted_transaction_id', '<=', 0);
        }
        if (Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice')) {
            $query->where('has_sell_invoice', false);
        }
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applyPrinted(Builder $query): void
    {
        if (! Schema::hasColumn('marketplace_channel_orders', 'awb_printed_at')) {
            return;
        }

        $query->whereNotNull('awb_printed_at');
    }
}
