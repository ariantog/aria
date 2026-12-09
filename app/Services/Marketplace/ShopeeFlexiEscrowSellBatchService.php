<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\ShopeeFlexiShop;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Catch-up batch: scan marketplace_channel_orders for FLEXI shops at COMPLETED without native SELL,
 * then delegate to {@see ShopeeFlexiEscrowSellPoster::postIfEligible} (escrow + staging gates).
 */
class ShopeeFlexiEscrowSellBatchService
{
    public function __construct(
        private ShopeeFlexiEscrowSellPoster $poster,
    ) {}

    /**
     * @return array{
     *   candidates: int,
     *   processed: int,
     *   posted: int,
     *   skipped: int,
     *   errors: int,
     *   error_samples: list<string>,
     * }
     */
    public function run(?int $onlyShopId = null, ?int $maxProcess = null): array
    {
        $summary = [
            'candidates' => 0,
            'processed' => 0,
            'posted' => 0,
            'skipped' => 0,
            'errors' => 0,
            'error_samples' => [],
        ];

        if (! $this->poster->enabled()) {
            return $summary;
        }

        $flexiShopIds = $this->flexiShopIds($onlyShopId);
        if ($flexiShopIds === [] || ! Schema::hasTable('marketplace_channel_orders')) {
            return $summary;
        }

        $maxDays = (int) config('marketplace.post_sell.max_age_days', 30);
        $earliest = Carbon::now()->subDays($maxDays)->startOfDay();
        $batchCap = max(1, $maxProcess ?? (int) config('marketplace.post_sell.batch_size', 25));

        $shopRefs = array_map(static fn (int $id): string => (string) $id, $flexiShopIds);

        $orders = $this->candidateQuery($shopRefs, $earliest)
            ->orderByDesc('last_event_at')
            ->limit($batchCap)
            ->get(['id', 'shop_ref', 'order_ref']);

        $summary['candidates'] = $orders->count();

        foreach ($orders as $order) {
            $shopId = (int) $order->shop_ref;
            $orderRef = trim((string) $order->order_ref);
            if ($shopId <= 0 || $orderRef === '') {
                continue;
            }

            $summary['processed']++;
            $result = $this->poster->postIfEligible($shopId, $orderRef);

            if ($result['posted'] ?? false) {
                $summary['posted']++;
            } elseif (($result['error'] ?? null) !== null) {
                $summary['errors']++;
                if (count($summary['error_samples']) < 5) {
                    $summary['error_samples'][] = "{$orderRef}: {$result['error']}";
                }
            } else {
                $summary['skipped']++;
            }
        }

        if ($summary['processed'] > 0) {
            Log::info('Shopee FLEXI escrow sell batch finished', $summary);
        }

        return $summary;
    }

    /**
     * @return list<int>
     */
    private function flexiShopIds(?int $onlyShopId): array
    {
        if (! Schema::hasTable('shopee_flexi_shops')) {
            return [];
        }

        $query = ShopeeFlexiShop::query()->where('shop_id', '>', 0);
        if ($onlyShopId !== null && $onlyShopId > 0) {
            $query->where('shop_id', $onlyShopId);
        }

        return $query->orderBy('shop_id')->pluck('shop_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<string>  $shopRefs
     *
     * @return Builder<MarketplaceChannelOrder>
     */
    private function candidateQuery(array $shopRefs, Carbon $earliest): Builder
    {
        $query = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereIn('shop_ref', $shopRefs)
            ->where(function (Builder $status): void {
                $status->whereRaw('UPPER(order_status) = ?', ['COMPLETED']);
                if (Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
                    $status->orWhere(
                        'ops_bucket_code',
                        MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
                    );
                }
            })
            ->where(function (Builder $unposted): void {
                $unposted->whereNull('posted_transaction_id')
                    ->orWhere('posted_transaction_id', '<=', 0);
            })
            ->where(function (Builder $window) use ($earliest): void {
                $window->where('last_event_at', '>=', $earliest)
                    ->orWhere('marketplace_ordered_at', '>=', $earliest)
                    ->orWhere('first_received_at', '>=', $earliest);
            });

        if (Schema::hasColumn('marketplace_channel_orders', 'has_sell_invoice')) {
            $query->where(function (Builder $noInvoice): void {
                $noInvoice->whereNull('has_sell_invoice')
                    ->orWhere('has_sell_invoice', false);
            });
        }

        if (Schema::hasColumn('marketplace_channel_orders', 'flexi_escrow_post_blocked_at')) {
            $query->whereNull('flexi_escrow_post_blocked_at');
        }

        return $query;
    }
}