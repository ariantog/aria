<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Shopeesync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\OmnichannelReturnShopeeListingCorrector;
use App\Services\Shopee\ShopeeListingStockReader;
use App\Services\Shopee\ShopeeListingStockWriter;
beforeEach(function () {
    config([
        'marketplace.listing_push.allowlist_item_ids' => [],
        'marketplace.listing_push.return_listing_sync' => false,
    ]);
});

function seedReadbackPilot(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();

    $item = Item::factory()->create([
        'code' => 'RB-PILOT-M',
        'shopee_item_id' => 88002,
        'shopee_model_id' => 99002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 12,
        'on_order' => 2,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 7002,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Online',
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '7002',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $warehouse->id,
    ]);

    return compact('warehouse', 'item');
}

it('persists shopee qty before and after on return listing correct', function () {
    $fixture = seedReadbackPilot();
    config([
        'marketplace.listing_push.allowlist_item_ids' => [$fixture['item']->id],
        'marketplace.listing_push.return_listing_sync' => true,
    ]);

    $readCalls = 0;
    $this->mock(ShopeeListingStockReader::class, function ($mock) use (&$readCalls) {
        $mock->shouldReceive('locationSellable')
            ->andReturnUsing(function () use (&$readCalls) {
                $readCalls++;

                return $readCalls === 1 ? 18 : 10;
            });
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->once()
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $payload = [
        'code' => 3,
        'shop_id' => 7002,
        'data' => [
            'ordersn' => 'RB-ORD-1',
            'status' => 'TO_RETURN',
            'item_list' => [
                ['model_sku' => 'RB-PILOT-M', 'model_quantity_purchased' => 1],
            ],
        ],
    ];

    app(OmnichannelReturnShopeeListingCorrector::class)->applyFromPush($payload);

    $row = MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_WEBHOPEE_CORRECT)
        ->first();

    expect($row)->not->toBeNull()
        ->and($row->marketplace_qty_before)->toBe(18)
        ->and($row->requested_qty)->toBe(10)
        ->and($row->marketplace_qty_after)->toBe(10)
        ->and($row->shopee_push_code)->toBe(3)
        ->and($row->read_at)->not->toBeNull();
});

it('shopee listing stock reader delegates to stock api snapshot', function () {
    $fixture = seedReadbackPilot();

    $this->mock(\App\Services\Shopee\ShopeeStockApiService::class, function ($mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('stockSnapshotForItem')
            ->once()
            ->andReturn(['sellable' => 7, 'reserved' => 1]);
    });

    $qty = app(ShopeeListingStockReader::class)->locationSellable($fixture['item'], 'IDZ');

    expect($qty)->toBe(7);
});