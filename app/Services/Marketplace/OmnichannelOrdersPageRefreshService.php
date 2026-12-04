<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ops-triggered refresh for Current orders list page (pagination scope only).
 * Shopee uses the same get_order_detail path as shadow compare refresh ({@see ShopeeOrderShadowRecorder::recordFromPush}).
 */
class OmnichannelOrdersPageRefreshService
{
    public function __construct(
        private MarketplaceChannelOrderWarehousePersist $warehousePersist,
        private MarketplaceChannelOrderDetailEnricher $detailEnricher,
        private ShopeeOrderShadowRecorder $shopeeShadowRecorder,
        private MarketplaceChannelOrderDataCompleteness $dataCompleteness,
    ) {}

    /**
     * @param  EloquentCollection<int, MarketplaceChannelOrder>|Collection<int, MarketplaceChannelOrder>  $orders
     * @return array{refreshed: int, errors: int}
     */
    /**
     * @return array{refreshed: int, errors: int, skipped_complete: int}
     */
    public function refresh(EloquentCollection|Collection $orders, bool $refreshAll = false): array
    {
        $refreshed = 0;
        $errors = 0;
        $skippedComplete = 0;

        foreach ($orders as $order) {
            if (! $refreshAll && $this->dataCompleteness->isDataComplete($order)) {
                $skippedComplete++;

                continue;
            }
            try {
                $this->refreshOne($order);
                $refreshed++;
            } catch (Throwable $e) {
                $errors++;
                Log::warning('Omnichannel orders page refresh failed for row', [
                    'order_id' => $order->id,
                    'channel' => $order->channel,
                    'order_ref' => $order->order_ref,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return [
            'refreshed' => $refreshed,
            'errors' => $errors,
            'skipped_complete' => $skippedComplete,
        ];
    }

    public function refreshOne(MarketplaceChannelOrder $order): void
    {
        $channel = strtolower((string) $order->channel);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $this->refreshShopeeShadowFromApi($order);
        }

        $this->warehousePersist->hydrateListPage(collect([$order]));
        $order->refresh();

        $this->detailEnricher->enrichOrder($order, forceRefresh: true);
        $order->refresh();
    }

    /**
     * Same API entry as POST /omnichannel/shopee/{ordersn}/refresh (shadow compare).
     */
    public function refreshShopeeShadowFromApi(MarketplaceChannelOrder $order): void
    {
        if (! Schema::hasTable('marketplace_order_shadows')) {
            return;
        }

        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return;
        }

        $shopId = $this->shopRefToPositiveInt($order->shop_ref);

        $shadow = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('external_order_sn', $orderRef)
            ->first();

        $this->shopeeShadowRecorder->recordFromPush(
            $shopId ?? $shadow?->shop_id,
            $orderRef,
            $shadow?->channel_status ?? $order->order_status,
            (int) ($shadow?->last_push_code ?? 3),
        );
    }

    private function shopRefToPositiveInt(?string $shopRef): ?int
    {
        $shopRef = trim((string) $shopRef);
        if ($shopRef === '' || ! ctype_digit($shopRef)) {
            return null;
        }

        $id = (int) $shopRef;

        return $id > 0 ? $id : null;
    }
}