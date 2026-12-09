<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Shopeesync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeListingStockReader;
use App\Services\Shopee\ShopeeListingStockWriter;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('ItemMarketplaceStockSync');
    foreach (['item-marketplace-stock-sync-view', 'item-marketplace-stock-sync-push'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    Permission::firstOrCreate(['name' => 'items-list', 'guard_name' => 'web']);
});

function seedItemMarketplaceSyncFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH MP SYNC']);

    $item = Item::factory()->create([
        'code' => 'MP-SYNC-SKU',
        'shopee_item_id' => 88099,
        'shopee_model_id' => 99099,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 15,
        'on_order' => 3,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 7099,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Online',
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '7099',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $warehouse->id,
    ]);

    return compact('warehouse', 'item');
}

it('forbids marketplace sync tab without view permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('items-list');

    $item = Item::factory()->create();

    actingAs($user)
        ->get(route('items.marketplace-sync', $item))
        ->assertForbidden();
});

it('forbids marketplace sync push without push permission', function () {
    $fixture = seedItemMarketplaceSyncFixture();

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo(['items-list', 'item-marketplace-stock-sync-view']);

    actingAs($user)
        ->post(route('items.marketplace-sync.push', $fixture['item']), [
            'warehouse_id' => $fixture['warehouse']->id,
        ])
        ->assertForbidden();
});

it('shows sync to mp tab on item show when view permission is granted', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo(['items-list', 'item-marketplace-stock-sync-view']);

    $item = Item::factory()->create(['code' => 'TAB-MP-SYNC']);

    actingAs($user)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertSee('Sync to MP', false);
});

it('renders marketplace sync page and pushes sellable qty', function () {
    $fixture = seedItemMarketplaceSyncFixture();

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('locationSellable')->andReturn(4);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')->once()->andReturn([
            'ok' => true,
            'http_status' => 200,
            'snippet' => '{"ok":true}',
            'error' => null,
        ]);
    });

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo([
        'items-list',
        'item-marketplace-stock-sync-view',
        'item-marketplace-stock-sync-push',
    ]);

    actingAs($user)
        ->get(route('items.marketplace-sync', $fixture['item']))
        ->assertOk()
        ->assertSee('data-testid="item-marketplace-sync-page"', false)
        ->assertSee('Push current qty to MP', false)
        ->assertSee('WH MP SYNC', false);

    actingAs($user)
        ->post(route('items.marketplace-sync.push', $fixture['item']), [
            'warehouse_id' => $fixture['warehouse']->id,
        ])
        ->assertRedirect(route('items.marketplace-sync', $fixture['item']))
        ->assertSessionHas('success');

    $audit = MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_ITEM_MANUAL)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->outcome)->toBe('success')
        ->and($audit->requested_qty)->toBe(12);
});

it('generates item marketplace stock sync permissions', function () {
    app(PermissionGenerator::class)->generateForModule('ItemMarketplaceStockSync');

    expect(Permission::query()->where('name', 'item-marketplace-stock-sync-view')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'item-marketplace-stock-sync-push')->exists())->toBeTrue();
});