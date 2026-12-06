<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Shopeesync;
use App\Models\TiktokShopSync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeItemAutoLinkService;
use App\Services\Shopee\ShopeeStockApiService;
use Mockery\MockInterface;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    app(PermissionGenerator::class)->generateForModule('TikTokShop');
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('lists shopee-unlinked items with stock in a mapped warehouse', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('shopee-stock-sync');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH Unlinked Test']);
    Shopeesync::factory()->create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 12345,
    ]);

    $unlinked = Item::factory()->create([
        'code' => 'UNLINKED-SHOPEE-01',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);
    $linked = Item::factory()->create([
        'code' => 'LINKED-SHOPEE-01',
        'shopee_item_id' => 9001,
        'shopee_model_id' => 8001,
    ]);

    foreach ([$unlinked, $linked] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
            'quantity' => 3,
        ]);
    }

    $service = app(MarketplaceUnlinkedItemsService::class);
    $page = $service->paginate([
        'warehouse_id' => $warehouse->id,
        'channel' => 'shopee',
        'stock_only' => true,
    ], 50);

    $codes = collect($page->items())->pluck('code')->all();

    expect($codes)->toContain('UNLINKED-SHOPEE-01')
        ->and($codes)->not->toContain('LINKED-SHOPEE-01');
});

it('includes warehouse on_order for the selected warehouse on item links rows', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::factory()->create(['warehouse_id' => $warehouse->id, 'shop_id' => 42]);

    $item = Item::factory()->create([
        'code' => 'ON-ORDER-UNLINKED',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 10,
        'on_order' => 3,
    ]);

    $service = app(MarketplaceUnlinkedItemsService::class);
    $page = $service->paginate([
        'warehouse_id' => $warehouse->id,
        'channel' => 'shopee',
        'stock_only' => true,
    ], 50);

    $row = collect($page->items())->firstWhere('code', 'ON-ORDER-UNLINKED');

    expect($row)->not->toBeNull()
        ->and($row['warehouse_on_order'])->toBe(3.0);
});

it('renders on order column on omnichannel item links page', function () {
    $user = User::factory()->create(['id' => 806]);
    $user->givePermissionTo('omnichannel-view');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::factory()->create(['warehouse_id' => $warehouse->id, 'shop_id' => 78]);

    $item = Item::factory()->create([
        'code' => 'UI-ON-ORDER-LINK',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 5,
        'on_order' => 2,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.item-links.index', ['warehouse_id' => $warehouse->id]))
        ->assertOk()
        ->assertSee('UI-ON-ORDER-LINK', false)
        ->assertSee('data-testid="omnichannel-item-links-on-order-'.$item->id.'"', false)
        ->assertSee('>2<', false);
});

it('excludes zero-qty rows when stock_only is enabled', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::factory()->create(['warehouse_id' => $warehouse->id, 'shop_id' => 99]);

    $item = Item::factory()->create([
        'code' => 'ZERO-QTY-UNLINKED',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 0,
    ]);

    $service = app(MarketplaceUnlinkedItemsService::class);

    $withStockOnly = $service->paginate([
        'warehouse_id' => $warehouse->id,
        'channel' => 'shopee',
        'stock_only' => true,
    ], 50);
    expect(collect($withStockOnly->items())->pluck('code')->all())->not->toContain('ZERO-QTY-UNLINKED');

    $catalog = $service->paginate([
        'warehouse_id' => $warehouse->id,
        'channel' => 'shopee',
        'stock_only' => false,
    ], 50);
    expect(collect($catalog->items())->pluck('code')->all())->toContain('ZERO-QTY-UNLINKED');
});

it('renders omnichannel item links page', function () {
    $user = User::factory()->create(['id' => 802]);
    $user->givePermissionTo('omnichannel-view');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::factory()->create(['warehouse_id' => $warehouse->id, 'shop_id' => 77]);

    $this->actingAs($user)
        ->get(route('omnichannel.item-links.index', ['warehouse_id' => $warehouse->id]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-item-links-title"', false)
        ->assertSee('data-testid="omnichannel-item-links-table"', false)
        ->assertDontSee('data-testid="omnichannel-shopee-auto-link-hub"', false);
});

it('shows shopee auto-link hub on item links when sync is allowed', function () {
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_03_100000_install_shopee_stock_tables.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_05_100000_install_shopee_item_link_auto_tables.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_05_140000_add_catalog_scan_offset_to_shopee_item_link_runners.php']);

    $user = User::factory()->create(['id' => 803]);
    $user->givePermissionTo('shopee-stock-sync');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::factory()->create(['warehouse_id' => $warehouse->id, 'shop_id' => 88]);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
    });

    $this->actingAs($user)
        ->get(route('omnichannel.item-links.index', ['warehouse_id' => $warehouse->id]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-shopee-auto-link-hub"', false)
        ->assertSee('data-testid="omnichannel-shopee-auto-link-run-batch-form"', false)
        ->assertSee('data-testid="omnichannel-shopee-auto-link-eligible"', false);
});

it('shows tiktok auto-link hub on item links when item link is allowed', function () {
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_24_120000_add_tiktok_shop_item_link_columns_to_items.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_22_160000_install_tiktok_shop_syncs_table.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_29_100000_install_tiktok_shop_item_link_auto_tables.php']);

    app(\App\Services\PermissionGenerator::class)->generateForModule('TikTokShop');

    $user = User::factory()->create(['id' => 805]);
    $user->givePermissionTo('tiktok-shop-item-link');

    $warehouse = Addrbook::factory()->warehouse()->create();
    TiktokShopSync::query()->create([
        'shop_ref' => 'hub-shop-ref',
        'shop_cipher' => 'cipher',
        'shop_name' => 'Hub shop',
        'warehouse_id' => $warehouse->id,
    ]);

    config(['tiktok_shop.driver' => 'mock']);

    $this->actingAs($user)
        ->get(route('omnichannel.item-links.index', ['warehouse_id' => $warehouse->id, 'channel' => 'tiktok']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tiktok-auto-link-hub"', false)
        ->assertSee('data-testid="omnichannel-tiktok-auto-link-run-batch-form"', false)
        ->assertSee('data-testid="omnichannel-tiktok-auto-link-eligible"', false);
});

it('accepts manual batch from item links hub route', function () {
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_03_100000_install_shopee_stock_tables.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_05_100000_install_shopee_item_link_auto_tables.php']);

    $user = User::factory()->create(['id' => 804]);
    $user->givePermissionTo('shopee-stock-sync');

    $this->mock(ShopeeItemAutoLinkService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isEnabled')->andReturn(true);
        $mock->shouldReceive('processBatch')->once()->with(12)->andReturn([
            'processed' => 12,
            'linked' => 3,
            'remaining_budget' => 180,
        ]);
    });

    $this->actingAs($user)
        ->from(route('omnichannel.item-links.index'))
        ->post(route('shopee.auto-link.run-batch'), ['limit' => 12])
        ->assertRedirect(route('omnichannel.item-links.index'))
        ->assertSessionHas('success');
});

it('detects missing shopee and tiktok fields', function () {
    $item = Item::factory()->make([
        'shopee_item_id' => 10,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => 'prod',
        'tiktok_shop_sku_id' => null,
    ]);

    expect(MarketplaceUnlinkedItemsService::isShopeeUnlinked($item))->toBeTrue()
        ->and(MarketplaceUnlinkedItemsService::missingShopeeFields($item))->toBe(['shopee_model_id'])
        ->and(MarketplaceUnlinkedItemsService::isTikTokUnlinked($item))->toBeTrue()
        ->and(MarketplaceUnlinkedItemsService::missingTikTokFields($item))->toBe(['tiktok_shop_sku_id']);
});