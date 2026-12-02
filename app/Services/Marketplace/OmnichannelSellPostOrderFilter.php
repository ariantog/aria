<?php

namespace App\Services\Marketplace;

use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * List filter for native post-sell state on marketplace_channel_orders (Current orders).
 */
class OmnichannelSellPostOrderFilter
{
    public const FILTER_NATIVE_POSTED = 'native_posted';

    public const FILTER_ELIGIBLE = 'eligible';

    public const FILTER_BLOCKED = 'blocked';

    public const FILTER_LINKED = 'linked';

    /** @var list<string> */
    public const ALLOWED = [
        self::FILTER_NATIVE_POSTED,
        self::FILTER_ELIGIBLE,
        self::FILTER_BLOCKED,
        self::FILTER_LINKED,
    ];

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
    ) {}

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
    public function apply(Builder $query, ?string $sellPost): void
    {
        $sellPost = self::normalize($sellPost);
        if ($sellPost === null) {
            return;
        }

        match ($sellPost) {
            self::FILTER_NATIVE_POSTED => $this->applyNativePosted($query),
            self::FILTER_LINKED => $this->applyLinked($query),
            self::FILTER_ELIGIBLE => $this->applyEligible($query),
            self::FILTER_BLOCKED => $this->applyBlocked($query),
            default => null,
        };
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyNativePosted(Builder $query): void
    {
        $query->where('marketplace_channel_orders.posted_transaction_id', '>', 0)
            ->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('transactions')
                    ->whereColumn('transactions.id', 'marketplace_channel_orders.posted_transaction_id')
                    ->where('transactions.type', Transaction::TYPE_SELL)
                    ->where('transactions.submit_type', Transaction::SUBMIT_TYPE_MARKETPLACE);
            });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyLinked(Builder $query): void
    {
        $query->where(function (Builder $posted): void {
            $posted->whereNull('marketplace_channel_orders.posted_transaction_id')
                ->orWhere('marketplace_channel_orders.posted_transaction_id', '<=', 0);
        });
        $this->whereSellInvoiceExists($query);
    }

    /**
     * Native post-sell cron / batch candidate scope — same as Current orders `sell_post=eligible`.
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainEligibleForPosting(Builder $query): void
    {
        $this->applyEligible($query);
    }

    /**
     * SQL mirror of pending Jubelio SELL queue blocking native post (status = 0).
     *
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    public function constrainNoPendingJubelioSellQueue(Builder $query): void
    {
        if (! Schema::hasTable('jubelioorders')) {
            return;
        }

        $driver = $query->getConnection()->getDriverName();

        $query->whereNotExists(function ($sub) use ($driver): void {
            $sub->selectRaw('1')
                ->from('jubelioorders')
                ->where('jubelioorders.type', 'SELL')
                ->where('jubelioorders.status', 0)
                ->where(function ($inv) use ($driver): void {
                    if ($driver === 'sqlite') {
                        $inv->whereRaw("jubelioorders.invoice = ('SP-' || marketplace_channel_orders.order_ref)")
                            ->orWhereRaw("jubelioorders.invoice = ('TT-' || marketplace_channel_orders.order_ref)");
                    } else {
                        $inv->whereRaw("jubelioorders.invoice = CONCAT('SP-', marketplace_channel_orders.order_ref)")
                            ->orWhereRaw("jubelioorders.invoice = CONCAT('TT-', marketplace_channel_orders.order_ref)");
                    }
                });
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyEligible(Builder $query): void
    {
        $this->applyNotPosted($query);
        $query->where('marketplace_channel_orders.aria_warehouse_id', '>', 0);
        $this->constrainShippedGate($query);
        $this->whereSellInvoiceExists($query, exists: false);
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyBlocked(Builder $query): void
    {
        $this->applyNotPosted($query);
        $this->whereSellInvoiceExists($query, exists: false);
        $query->where(function (Builder $outer): void {
            $outer->where(function (Builder $unmapped): void {
                $unmapped->whereNull('marketplace_channel_orders.aria_warehouse_id')
                    ->orWhere('marketplace_channel_orders.aria_warehouse_id', '<=', 0);
            })->orWhere(function (Builder $notShipped): void {
                $notShipped->whereNot(function (Builder $shipped): void {
                    $this->constrainShippedGate($shipped);
                });
            });
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function applyNotPosted(Builder $query): void
    {
        $query->where(function (Builder $posted): void {
            $posted->whereNull('marketplace_channel_orders.posted_transaction_id')
                ->orWhere('marketplace_channel_orders.posted_transaction_id', '<=', 0);
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function constrainShippedGate(Builder $query): void
    {
        $query->where(function (Builder $outer): void {
            $first = true;
            foreach (
                [
                    MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT,
                    MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
                ] as $bucket
            ) {
                $method = $first ? 'where' : 'orWhere';
                $first = false;
                $outer->{$method}(function (Builder $scoped) use ($bucket): void {
                    $this->opsBucket->applyOpsBucketFilter(
                        $scoped,
                        $bucket,
                        MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
                    );
                });
            }
        });
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    protected function whereSellInvoiceExists(Builder $query, bool $exists = true): void
    {
        $method = $exists ? 'whereExists' : 'whereNotExists';
        $driver = $query->getConnection()->getDriverName();

        $query->{$method}(function ($sub) use ($driver): void {
            $sub->selectRaw('1')
                ->from('transactions')
                ->where('transactions.type', Transaction::TYPE_SELL)
                ->where(function ($inv) use ($driver): void {
                    if ($driver === 'sqlite') {
                        $inv->whereRaw("transactions.invoice = ('SP-' || marketplace_channel_orders.order_ref)")
                            ->orWhereRaw("transactions.invoice = ('TT-' || marketplace_channel_orders.order_ref)");
                    } else {
                        $inv->whereRaw("transactions.invoice = CONCAT('SP-', marketplace_channel_orders.order_ref)")
                            ->orWhereRaw("transactions.invoice = CONCAT('TT-', marketplace_channel_orders.order_ref)");
                    }
                });
        });
    }
}