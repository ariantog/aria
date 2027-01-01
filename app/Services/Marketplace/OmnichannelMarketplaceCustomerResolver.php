<?php

namespace App\Services\Marketplace;

use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWarehouseSync;
use App\Services\Jubelio\JubelioResiScanService;
use App\Support\PageLookupMemo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class OmnichannelMarketplaceCustomerResolver
{
    public function __construct(
        private JubelioResiScanService $resiScanService,
    ) {}

    public function customerIdForOrder(MarketplaceChannelOrder $order): int
    {
        $nativeShop = $this->nativeCustomerIdForShop($order);
        if ($nativeShop > 0) {
            return $nativeShop;
        }

        $channelKey = $this->warehouseSyncChannelForOrder($order);
        if ($channelKey !== null) {
            $nativeWarehouse = $this->nativeCustomerIdForWarehouse(
                (int) $order->aria_warehouse_id,
                $channelKey,
            );
            if ($nativeWarehouse > 0) {
                return $nativeWarehouse;
            }
        }

        if (! $this->jubelioCustomerFallbackEnabled()) {
            return 0;
        }

        $sync = $this->jubelioSyncForOrder($order);
        if ($sync !== null && (int) $sync->customer_id > 0) {
            Log::notice('Omnichannel post-sell customer resolved via jubeliosyncs fallback (shop mapping missing)', [
                'order_ref' => (string) $order->order_ref,
                'channel' => (string) $order->channel,
                'shop_ref' => (string) $order->shop_ref,
                'warehouse_id' => (int) $order->aria_warehouse_id,
            ]);

            return (int) $sync->customer_id;
        }

        return $this->customerIdForWarehouse((int) $order->aria_warehouse_id);
    }

    /**
     * Same customer as an ordinary order of that FLEXI shop, else the jubeliosyncs customer of the original gudang.
     */
    public function customerIdForFlexiOrder(MarketplaceChannelOrder $order, int $flexiShopId, int $warehouseId): int
    {
        $flexiOrder = clone $order;
        $flexiOrder->shop_ref = (string) $flexiShopId;
        $flexiOrder->aria_warehouse_id = $warehouseId;
        $customerId = $this->customerIdForOrder($flexiOrder);

        return $customerId > 0 ? $customerId : $this->flexiJubelioCustomerId($warehouseId);
    }

    public function flexiJubelioCustomerId(int $warehouseId): int
    {
        if ($warehouseId <= 0 || ! Schema::hasTable('jubeliosyncs')) {
            return 0;
        }

        $syncs = static fn () => Jubeliosync::query()
            ->where('warehouse_id', $warehouseId)
            ->where('customer_id', '>', 0)
            ->orderBy('id');

        return (int) ($syncs()->whereMappedJubelioLocation()->value('customer_id') ?? $syncs()->value('customer_id'));
    }

    /**
     * Channel customer for marketplace shop_ref (native marketplace_warehouse_syncs).
     */
    public function nativeCustomerIdForShop(MarketplaceChannelOrder $order): int
    {
        $shopRef = trim((string) $order->shop_ref);
        $channelKey = $this->warehouseSyncChannelForOrder($order);
        if ($shopRef === '' || $channelKey === null || ! Schema::hasTable('marketplace_warehouse_syncs')) {
            return 0;
        }

        if (! Schema::hasColumn('marketplace_warehouse_syncs', 'customer_id')) {
            return 0;
        }

        return PageLookupMemo::remember("shop_customer:{$channelKey}:{$shopRef}", static fn (): int => (int) MarketplaceWarehouseSync::query()
            ->where('channel', $channelKey)
            ->where('shop_ref', $shopRef)
            ->where('customer_id', '>', 0)
            ->orderBy('id')
            ->value('customer_id'));
    }

    public function nativeCustomerIdForWarehouse(int $warehouseId, ?string $channelKey = null): int
    {
        if ($warehouseId <= 0 || ! Schema::hasTable('marketplace_warehouse_syncs')) {
            return 0;
        }

        if (! Schema::hasColumn('marketplace_warehouse_syncs', 'customer_id')) {
            return 0;
        }

        $query = MarketplaceWarehouseSync::query()
            ->where('warehouse_id', $warehouseId)
            ->where('customer_id', '>', 0);

        if ($channelKey !== null && $channelKey !== '') {
            $query->where('channel', $channelKey);
        }

        $customerId = $query->orderBy('id')->value('customer_id');

        return $customerId !== null ? (int) $customerId : 0;
    }

    public function jubelioSyncForOrder(MarketplaceChannelOrder $order): ?Jubeliosync
    {
        if (! $this->jubelioCustomerFallbackEnabled()) {
            return $this->jubelioSyncForOrderInvoiceSuffix($order);
        }

        $warehouseId = (int) $order->aria_warehouse_id;
        if ($warehouseId <= 0 || ! Schema::hasTable('jubeliosyncs')) {
            return null;
        }

        $marketplaceKey = $this->marketplaceKeyForOrder($order);
        $candidates = $this->jubelioSyncCandidates($warehouseId, $marketplaceKey);
        if ($candidates->isEmpty()) {
            return null;
        }

        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        $mapped = $candidates
            ->filter(fn (Jubeliosync $sync) => (int) $sync->jubelio_location_id !== 0)
            ->sortBy('id')
            ->first();

        return $mapped ?? $candidates->sortBy('id')->first();
    }

    /**
     * Jubelio store row for invoice suffix only (independent of customer fallback flag).
     */
    public function jubelioSyncForOrderInvoiceSuffix(MarketplaceChannelOrder $order): ?Jubeliosync
    {
        $warehouseId = (int) $order->aria_warehouse_id;
        if ($warehouseId <= 0 || ! Schema::hasTable('jubeliosyncs')) {
            return null;
        }

        $marketplaceKey = $this->marketplaceKeyForOrder($order);
        $candidates = $this->jubelioSyncCandidates($warehouseId, $marketplaceKey);
        if ($candidates->isEmpty()) {
            return null;
        }

        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        $mapped = $candidates
            ->filter(fn (Jubeliosync $sync) => (int) $sync->jubelio_location_id !== 0)
            ->sortBy('id')
            ->first();

        return $mapped ?? $candidates->sortBy('id')->first();
    }

    public function marketplaceKeyForOrder(MarketplaceChannelOrder $order): ?string
    {
        $channel = strtolower((string) $order->channel);
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return 'shopee';
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return strtoupper(trim((string) ($order->commerce_platform ?? ''))) === 'TOKOPEDIA'
                ? 'tokopedia'
                : 'tiktok';
        }

        return null;
    }

    public function warehouseSyncChannelForOrder(MarketplaceChannelOrder $order): ?string
    {
        $channel = strtolower((string) $order->channel);
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return MarketplaceWarehouseSync::CHANNEL_SHOPEE;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return MarketplaceWarehouseSync::CHANNEL_TIKTOK;
        }

        return null;
    }

    public function customerIdForWarehouse(int $warehouseId): int
    {
        $native = $this->nativeCustomerIdForWarehouse($warehouseId);
        if ($native > 0) {
            return $native;
        }

        if (! $this->jubelioCustomerFallbackEnabled() || ! Schema::hasTable('jubeliosyncs')) {
            return 0;
        }

        $sync = Jubeliosync::query()
            ->where('warehouse_id', $warehouseId)
            ->where('customer_id', '>', 0)
            ->whereMappedJubelioLocation()
            ->orderBy('id')
            ->first();

        if ($sync !== null) {
            Log::notice('Omnichannel customer resolved via jubeliosyncs warehouse fallback', [
                'warehouse_id' => $warehouseId,
            ]);

            return (int) $sync->customer_id;
        }

        $fallback = Jubeliosync::query()
            ->where('warehouse_id', $warehouseId)
            ->where('customer_id', '>', 0)
            ->orderBy('id')
            ->first();

        return $fallback !== null ? (int) $fallback->customer_id : 0;
    }

    /**
     * @return Collection<int, Jubeliosync>
     */
    private function jubelioSyncCandidates(int $warehouseId, ?string $marketplaceKey): Collection
    {
        $rows = PageLookupMemo::remember('jubelio_stores:'.$warehouseId, static fn (): Collection => Jubeliosync::query()
            ->where('warehouse_id', $warehouseId)
            ->where('customer_id', '>', 0)
            ->orderBy('id')
            ->get());

        if ($marketplaceKey === null) {
            return $rows;
        }

        $filtered = $rows->filter(
            fn (Jubeliosync $sync) => $this->resiScanService->resolveMarketplaceKeyForStore((string) $sync->jubelio_store_name) === $marketplaceKey,
        )->values();

        if ($filtered->isNotEmpty()) {
            return $filtered;
        }

        // Tokopedia ingress uses TikTok channel rows; production Jubelio store names are TikTok-branded.
        if ($marketplaceKey === 'tokopedia') {
            return $rows->filter(
                fn (Jubeliosync $sync) => $this->resiScanService->resolveMarketplaceKeyForStore((string) $sync->jubelio_store_name) === 'tiktok',
            )->values();
        }

        return $filtered;
    }

    private function jubelioCustomerFallbackEnabled(): bool
    {
        return (bool) config('marketplace.post_sell.fallback_jubelio_customer', false);
    }
}
