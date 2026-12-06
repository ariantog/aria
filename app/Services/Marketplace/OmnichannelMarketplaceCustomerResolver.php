<?php

namespace App\Services\Marketplace;

use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Services\Jubelio\JubelioResiScanService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class OmnichannelMarketplaceCustomerResolver
{
    public function __construct(
        private JubelioResiScanService $resiScanService,
    ) {}

    public function customerIdForOrder(MarketplaceChannelOrder $order): int
    {
        $sync = $this->jubelioSyncForOrder($order);
        if ($sync !== null && (int) $sync->customer_id > 0) {
            return (int) $sync->customer_id;
        }

        return $this->customerIdForWarehouse((int) $order->aria_warehouse_id);
    }

    public function jubelioSyncForOrder(MarketplaceChannelOrder $order): ?Jubeliosync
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

    public function customerIdForWarehouse(int $warehouseId): int
    {
        if ($warehouseId <= 0 || ! Schema::hasTable('jubeliosyncs')) {
            return 0;
        }

        $sync = Jubeliosync::query()
            ->where('warehouse_id', $warehouseId)
            ->where('customer_id', '>', 0)
            ->whereMappedJubelioLocation()
            ->orderBy('id')
            ->first();

        if ($sync !== null) {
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
        $rows = Jubeliosync::query()
            ->where('warehouse_id', $warehouseId)
            ->where('customer_id', '>', 0)
            ->orderBy('id')
            ->get();

        if ($marketplaceKey === null) {
            return $rows;
        }

        $filtered = $rows->filter(
            fn (Jubeliosync $sync) => $this->resiScanService->resolveMarketplaceKeyForStore((string) $sync->jubelio_store_name) === $marketplaceKey,
        )->values();

        // Tokopedia ingress rows use channel=tiktok; Jubelio store names are usually TikTok-branded.
        if ($filtered->isEmpty() && $marketplaceKey === 'tokopedia') {
            return $rows->filter(
                fn (Jubeliosync $sync) => $this->resiScanService->resolveMarketplaceKeyForStore((string) $sync->jubelio_store_name) === 'tiktok',
            )->values();
        }

        return $filtered;
    }
}