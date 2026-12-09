<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Shopeesync;
use App\Models\TiktokShopSync;
use App\Services\ItemAvailabilityService;
use App\Services\Shopee\ShopeeListingStockReader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Item "Sync to MP" tab — Aria physical rows vs marketplace listing qty per mapped gudang.
 */
class ItemMarketplaceSyncPresenter
{
    public function __construct(
        private MarketplaceListingSellableCalculator $sellable,
        private MarketplaceListingPushTargetResolver $targets,
        private TransactionMarketplaceListingItemChannels $itemChannels,
        private ShopeeListingStockReader $shopeeReader,
        private ItemAvailabilityService $availability,
    ) {}

    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     safety_buffer: int,
     *     shopee_api_ready: bool,
     *     has_any_mapping: bool,
     *     has_any_pushable: bool,
     * }
     */
    public function present(Item $item): array
    {
        $item->loadMissing([
            'warehouseItems' => fn ($q) => $q
                ->forWarehouseAddrbooks(withTrashed: true)
                ->orderBy('warehouse_id'),
        ]);

        $physicalByWarehouse = $this->availability
            ->partitionWarehouseItems($item->warehouseItems)['physical']
            ->keyBy('warehouse_id');
        $mappedWarehouseIds = $this->mappedWarehouseIds();
        $warehouseIds = collect($physicalByWarehouse->keys())
            ->merge($mappedWarehouseIds)
            ->unique()
            ->sort()
            ->values();

        $names = Addrbook::query()
            ->whereIn('id', $warehouseIds->all())
            ->pluck('name', 'id');

        $rows = [];
        $hasAnyMapping = false;
        $hasAnyPushable = false;

        foreach ($warehouseIds as $warehouseId) {
            $warehouseId = (int) $warehouseId;
            $physical = $physicalByWarehouse->get($warehouseId);
            $qty = (int) ($physical->quantity ?? 0);
            $onOrder = (int) ($physical->on_order ?? 0);
            $listingSellable = $this->sellable->listingQtyForWarehouseItem((int) $item->id, $warehouseId);

            $targets = $this->targets->targetsForWarehouse($warehouseId);
            $hasMapping = $targets !== [];
            $hasAnyMapping = $hasAnyMapping || $hasMapping;

            $pushableChannels = $this->itemChannels->pushableChannelsForItem($item, $warehouseId);
            $canPushRow = $pushableChannels !== [];
            $hasAnyPushable = $hasAnyPushable || $canPushRow;

            $marketplace = $this->marketplaceColumnsForTargets($item, $targets);

            $rows[] = [
                'warehouse_id' => $warehouseId,
                'warehouse_name' => (string) ($names[$warehouseId] ?? ('Gudang #'.$warehouseId)),
                'aria_qty' => $qty,
                'aria_on_order' => $onOrder,
                'listing_sellable' => $listingSellable,
                'has_mapping' => $hasMapping,
                'can_push' => $canPushRow,
                'not_linked_reason' => $hasMapping && ! $canPushRow
                    ? $this->itemChannels->notLinkedReason($item, $warehouseId)
                    : null,
                'marketplace' => $marketplace,
            ];
        }

        return [
            'rows' => $rows,
            'safety_buffer' => $this->sellable->safetyBuffer(),
            'shopee_api_ready' => $this->shopeeReader->isReady(),
            'has_any_mapping' => $hasAnyMapping,
            'has_any_pushable' => $hasAnyPushable,
        ];
    }

    /**
     * @return list<int>
     */
    private function mappedWarehouseIds(): array
    {
        $mapped = [];
        if (Schema::hasTable('marketplace_warehouse_syncs')) {
            $mapped = MarketplaceWarehouseSync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }
        if ($mapped === [] && Schema::hasTable('shopee_syncs')) {
            $mapped = Shopeesync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }
        if ($mapped === [] && Schema::hasTable('tiktok_shop_syncs')) {
            $mapped = TiktokShopSync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }

        return array_values(array_unique($mapped));
    }

    /**
     * @param  list<array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}>  $targets
     * @return list<array<string, mixed>>
     */
    private function marketplaceColumnsForTargets(Item $item, array $targets): array
    {
        $columns = [];

        foreach ($targets as $target) {
            $channel = strtolower((string) ($target['channel'] ?? ''));
            $shopRef = (string) ($target['shop_ref'] ?? '');
            $locationId = (string) ($target['platform_location_id'] ?? '');
            $platformWh = (string) ($target['platform_warehouse_id'] ?? '');
            $commerce = trim((string) ($target['commerce_platform'] ?? ''));

            $label = strtoupper($channel);
            if ($commerce !== '') {
                $label .= ' ('.$commerce.')';
            }
            if ($shopRef !== '') {
                $label .= ' · shop '.$shopRef;
            }

            $linked = $this->itemChannels->itemLinkedOnChannel($item, $channel);
            $listingQty = null;
            $fetchFailed = false;
            $fetchNote = null;

            if ($linked && $channel === MarketplaceWarehouseSync::CHANNEL_SHOPEE) {
                if ($locationId === '') {
                    $fetchNote = 'location_id kosong pada mapping';
                } elseif (! $this->shopeeReader->isReady()) {
                    $fetchFailed = true;
                    $fetchNote = 'Shopee STOCK CHECKER belum authorize';
                } else {
                    $listingQty = $this->shopeeReader->locationSellable($item, $locationId);
                    if ($listingQty === null) {
                        $fetchFailed = true;
                        $fetchNote = 'Stok Shopee tidak ditemukan';
                    }
                }
            } elseif ($linked && $channel === MarketplaceWarehouseSync::CHANNEL_TIKTOK) {
                $fetchNote = 'Baca stok TikTok belum tersedia — bandingkan setelah push';
            } elseif (! $linked) {
                $fetchNote = 'SKU belum link '.$channel;
            }

            $columns[] = [
                'channel' => $channel,
                'label' => $label,
                'location_id' => $locationId,
                'platform_warehouse_id' => $platformWh,
                'linked' => $linked,
                'listing_qty' => $listingQty,
                'fetch_failed' => $fetchFailed,
                'fetch_note' => $fetchNote,
            ];
        }

        return $columns;
    }
}