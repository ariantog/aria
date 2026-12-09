<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Support\ShopeeAdminOAuthStore;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * FLEXI export staging MOVE and escrow SELL require Indonesia domestic Shopee COMPLETED
 * (shared order_sn), not export/Malaysia shop status alone.
 *
 * marketplace_channel_orders is unique on (channel, order_ref) — domestic and export share
 * one row; when shop_ref is a FLEXI export shop, resolve Indonesia status via primary shop API.
 */
class ShopeeFlexiIndonesiaCompletedGate
{
    public function __construct(
        private ShopeeSyncInvoicePrefix $invoicePrefix,
        private ShopeeAdminOpenApiService $shopeeApi,
    ) {}

    public function allowsFlexiPosting(string $orderSn, ?bool $domesticCompletedKnown = null): bool
    {
        return $this->evaluate($orderSn, $domesticCompletedKnown)['allowed'];
    }

    public function skipReason(string $orderSn, ?bool $domesticCompletedKnown = null): ?string
    {
        $eval = $this->evaluate($orderSn, $domesticCompletedKnown);

        return $eval['allowed'] ? null : $eval['reason'];
    }

    /**
     * @return array{allowed: bool, reason: ?string}
     */
    private function evaluate(string $orderSn, ?bool $domesticCompletedKnown): array
    {
        if ($domesticCompletedKnown === true) {
            return ['allowed' => true, 'reason' => null];
        }

        $orderSn = $this->normalizeOrderSn($orderSn);
        if ($orderSn === '') {
            return ['allowed' => false, 'reason' => 'ordersn kosong — gate Indonesia domestic COMPLETED.'];
        }

        $dbStatus = $this->domesticStatusFromChannelOrder($orderSn);
        if ($dbStatus === 'COMPLETED') {
            return ['allowed' => true, 'reason' => null];
        }

        if ($dbStatus !== null) {
            return [
                'allowed' => false,
                'reason' => 'Indonesia domestic belum COMPLETED (status: '.$dbStatus.') — FLEXI staging/SELL ditahan.',
            ];
        }

        $apiStatus = $this->primaryShopOrderStatus($orderSn);
        if ($apiStatus === 'COMPLETED') {
            return ['allowed' => true, 'reason' => null];
        }

        if ($apiStatus !== null) {
            return [
                'allowed' => false,
                'reason' => 'Indonesia domestic (primary shop API) belum COMPLETED (status: '.$apiStatus.') — FLEXI staging/SELL ditahan.',
            ];
        }

        return [
            'allowed' => false,
            'reason' => 'Status Indonesia domestic tidak diketahui — FLEXI staging/SELL ditahan hingga COMPLETED.',
        ];
    }

    private function domesticStatusFromChannelOrder(string $orderSn): ?string
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return null;
        }

        $refs = $this->orderRefCandidates($orderSn);
        $row = MarketplaceChannelOrder::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->whereIn('order_ref', $refs)
            ->first(['shop_ref', 'order_status']);

        if ($row === null) {
            return null;
        }

        $shopId = (int) ($row->shop_ref ?? 0);
        if ($shopId > 0 && $this->invoicePrefix->isFlexiExportShop($shopId)) {
            return null;
        }

        $status = strtoupper(trim((string) ($row->order_status ?? '')));

        return $status !== '' ? $status : null;
    }

    private function primaryShopOrderStatus(string $orderSn): ?string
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
            Log::info('FLEXI Indonesia gate — primary shop get_order_detail unavailable', [
                'order_sn' => $orderSn,
                'shop_id' => $primaryShopId,
                'message' => $detail['message'] ?? $detail['error'] ?? null,
            ]);

            return null;
        }

        $orderRow = is_array($detail['response']['order_list'][0] ?? null)
            ? $detail['response']['order_list'][0]
            : null;
        if ($orderRow === null) {
            return null;
        }

        $status = strtoupper(trim((string) ($orderRow['order_status'] ?? '')));

        return $status !== '' ? $status : null;
    }

    public function normalizeOrderSn(string $orderRef): string
    {
        $ref = trim($orderRef);
        if ($ref === '') {
            return '';
        }

        if (preg_match('/^(SP[A-Z]{0,2})-(.+)$/i', $ref, $matches) === 1) {
            $prefix = strtoupper($matches[1]);
            $known = $this->invoicePrefix->allKnownPrefixes();
            if (in_array($prefix, $known, true) && $prefix !== strtoupper($this->invoicePrefix->prefixForShopId(null))) {
                return trim($matches[2]);
            }
            if ($prefix === strtoupper($this->invoicePrefix->prefixForShopId(null))) {
                return trim($matches[2]);
            }
        }

        return $ref;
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