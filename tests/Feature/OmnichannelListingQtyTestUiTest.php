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
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    foreach (['omnichannel-view', 'omnichannel-settings', 'omnichannel-listing-push'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    config(['marketplace.listing_push.allowlist_item_ids' => []]);
});

function seedListingQtyPilotFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();

    $item = Item::factory()->create([
        'code' => 'PILOT-LIST-QTY',
        'shopee_item_id' => 88020,
        'shopee_model_id' => 99020,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 12,
        'on_order' => 2,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 7020,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Online',
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '7020',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $warehouse->id,
    ]);

    return compact('warehouse', 'item');
}

it('forbids listing qty test without permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    actingAs($user)
        ->post(route('omnichannel.settings.listing-qty-test'), [
            'item_id' => 1,
            'warehouse_id' => 1,
            'mode' => 'set',
            'qty' => 5,
        ])
        ->assertForbidden();
});

it('rejects non allowlisted SKU with clear message', function () {
    $fixture = seedListingQtyPilotFixture();
    config(['marketplace.listing_push.allowlist_item_ids' => [999_999]]);

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-listing-push');

    actingAs($user)
        ->post(route('omnichannel.settings.listing-qty-test'), [
            'item_id' => $fixture['item']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'set',
            'qty' => 7,
        ])
        ->assertRedirect(route('omnichannel.settings.index', ['tab' => 'listing-sync']))
        ->assertSessionHas('error', fn (string $msg) => str_contains($msg, 'MARKETPLACE_STOCK_PUSH_ITEM_IDS'));

    expect(MarketplaceListingStockPush::query()->count())->toBe(0);
});

it('pushes explicit listing qty for pilot SKU and records audit', function () {
    $fixture = seedListingQtyPilotFixture();
    config(['marketplace.listing_push.allowlist_item_ids' => [$fixture['item']->id]]);

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(3);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')->once()->andReturn([
            'ok' => true,
            'http_status' => 200,
            'snippet' => '{"ok":true}',
            'error' => null,
        ]);
    });

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-listing-push');

    actingAs($user)
        ->post(route('omnichannel.settings.listing-qty-test'), [
            'item_id' => $fixture['item']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'set',
            'qty' => 9,
        ])
        ->assertRedirect(route('omnichannel.settings.index', ['tab' => 'listing-sync']))
        ->assertSessionHas('success')
        ->assertSessionHas('listing_qty_test_result');

    $row = MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_SETTINGS_PILOT)
        ->first();

    expect($row)->not->toBeNull()
        ->and($row->requested_qty)->toBe(9)
        ->and($row->outcome)->toBe('success');

    actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'listing-sync']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-listing-qty-test"', false)
        ->assertSee('data-testid="listing-push-row-'.$row->id.'"', false);
});

it('computes add mode from sellable hint', function () {
    $fixture = seedListingQtyPilotFixture();
    config(['marketplace.listing_push.allowlist_item_ids' => [$fixture['item']->id]]);

    $pushedQty = null;

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(1);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) use (&$pushedQty) {
        $mock->shouldReceive('pushLocationStock')->once()
            ->andReturnUsing(function ($item, $location, $qty) use (&$pushedQty) {
                $pushedQty = $qty;

                return ['ok' => true, 'http_status' => 200, 'snippet' => null, 'error' => null];
            });
    });

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-settings');

    actingAs($user)
        ->post(route('omnichannel.settings.listing-qty-test'), [
            'item_id' => $fixture['item']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'add',
            'qty' => 4,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    // physical 12 - on_order 2 - buffer 0 = sellable 10; add 4 => 14
    expect($pushedQty)->toBe(14);
});