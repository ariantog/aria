<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Support\ShopeeAdminOAuthStore;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * FLEXI escrow SELL transaction date = when Indonesia domestic reached COMPLETED (not marketplace order date,
 * and not the day the rupiah escrow finally arrived). Without any domestic trace: the export shop's own push.
 */
class ShopeeFlexiIndonesiaDomesticCompletedAt
{
    public function __construct(
        private ShopeeFlexiIndonesiaCompletedGate $indonesiaGate,
        private ShopeeSyncInvoicePrefix $invoicePrefix,
        private ShopeeAdminOpenApiService $shopeeApi,
    ) {}

    /**
     * Date-only value for transactions.date (Y-m-d).
     */
    public function resolveSellTransactionDate(string $orderSn): Carbon
    {
        $orderSn = $this->indonesiaGate->normalizeOrderSn($orderSn);
        if ($orderSn === '') {
            return Carbon::today();
        }

        $candidates = [
            $this->firstCompletedWebhookAt($orderSn, fromFlexiShop: false),
            $this->primaryShopCompletedUpdateTime($orderSn),
            $this->domesticChannelOrderLastEventAt($orderSn),
            $this->firstCompletedWebhookAt($orderSn, fromFlexiShop: true),
        ];

        foreach ($candidates as $moment) {
            if ($moment instanceof Carbon) {
                return $moment->copy()->startOfDay();
            }
        }

        return Carbon::today();
    }

    public function resolveSellTransactionDateString(string $orderSn): string
    {
        return $this->resolveSellTransactionDate($orderSn)->toDateString();
    }

    private function firstCompletedWebhookAt(string $orderSn, bool $fromFlexiShop): ?Carbon
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return null;
        }

        $flexiShopRefs = $this->flexiExportShopRefs();
        $refs = $this->orderRefCandidates($orderSn);

        $query = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereIn('order_ref', $refs)
            ->whereRaw('UPPER(order_status) = ?', ['COMPLETED'])
            ->orderBy('received_at');

        if ($fromFlexiShop) {
            $query->whereIn('shop_ref', $flexiShopRefs);
        } elseif ($flexiShopRefs !== []) {
            $query->whereNotIn('shop_ref', $flexiShopRefs);
        }

        $receivedAt = $query->value('received_at');

        return $receivedAt instanceof Carbon
            ? $receivedAt
            : ($receivedAt !== null ? Carbon::parse($receivedAt) : null);
    }

    private function primaryShopCompletedUpdateTime(string $orderSn): ?Carbon
    {
        if (! $this->shopeeApi->isConfigured()) {
            return null;
        }

        $primaryShopId = (int) config('services.shopee_admin.primary_shop_id', 0);
        if ($primaryShopId <= 0) {
            $primaryShopId = ShopeeAdminOAuthStore::primaryShopId(
                (array) config('services.shopee_admin.oauth', []),
            );
        }
        if ($primaryShopId <= 0 || ! $this->shopeeApi->hasShopAuthorizationFor($primaryShopId)) {
            return null;
        }

        $detail = $this->shopeeApi->getOrderDetail($orderSn, $primaryShopId);
        if ($detail === null || filled($detail['error'] ?? null)) {
            return null;
        }

        $orderRow = is_array($detail['response']['order_list'][0] ?? null)
            ? $detail['response']['order_list'][0]
            : null;
        if ($orderRow === null) {
            return null;
        }

        if (strtoupper(trim((string) ($orderRow['order_status'] ?? ''))) !== 'COMPLETED') {
            return null;
        }

        $updateTime = $orderRow['update_time'] ?? null;
        if (is_numeric($updateTime) && (int) $updateTime > 0) {
            // In the app's time zone: without it the moment is UTC, and an order completed between 00:00 and
            // 07:00 WIB got the day before as its SELL date.
            return Carbon::createFromTimestamp((int) $updateTime, config('app.timezone'));
        }

        return null;
    }

    private function domesticChannelOrderLastEventAt(string $orderSn): ?Carbon
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return null;
        }

        $refs = $this->orderRefCandidates($orderSn);
        $row = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereIn('order_ref', $refs)
            ->first(['shop_ref', 'order_status', 'last_event_at']);

        if ($row === null) {
            return null;
        }

        $shopId = (int) ($row->shop_ref ?? 0);
        if ($shopId > 0 && $this->invoicePrefix->isFlexiExportShop($shopId)) {
            return null;
        }

        if (strtoupper(trim((string) ($row->order_status ?? ''))) !== 'COMPLETED') {
            return null;
        }

        $lastEvent = $row->last_event_at;

        return $lastEvent instanceof Carbon
            ? $lastEvent
            : ($lastEvent !== null ? Carbon::parse($lastEvent) : null);
    }

    /**
     * @return list<string>
     */
    private function flexiExportShopRefs(): array
    {
        if (! Schema::hasTable('shopee_flexi_shops')) {
            return [];
        }

        return \App\Models\ShopeeFlexiShop::query()
            ->pluck('shop_id')
            ->map(fn ($id) => (string) (int) $id)
            ->filter(fn (string $ref) => $ref !== '' && $ref !== '0')
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function orderRefCandidates(string $orderSn): array
    {
        $domesticPrefix = strtoupper($this->invoicePrefix->prefixForShopId(null));
        $sn = trim($orderSn);

        return array_values(array_unique([
            $sn,
            $domesticPrefix.'-'.$sn,
        ]));
    }
}
