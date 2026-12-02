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

it('forbids listing qty push page without permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    actingAs($user)
        ->get(route('omnichannel.listing-qty-push.index'))
        ->assertForbidden();
});

it('forbids listing qty test without permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    actingAs($user)
        ->post(route('omnichannel.listing-qty-push.store'), [
            'item_id' => 1,
            'warehouse_id' => 1,
            'mode' => 'set',
            'qty' => 5,
        ])
        ->assertForbidden();
});

it('pushes linked SKU even when allowlist excludes item', function () {
    $fixture = seedListingQtyPilotFixture();
    config(['marketplace.listing_push.allowlist_item_ids' => [999_999]]);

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

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-listing-push');

    actingAs($user)
        ->post(route('omnichannel.listing-qty-push.store'), [
            'item_id' => $fixture['item']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'set',
            'qty' => 9,
        ])
        ->assertRedirect(route('omnichannel.listing-qty-push.index'))
        ->assertSessionHas('success');

    expect(MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_SETTINGS_PILOT)
        ->where('outcome', 'success')
        ->exists())->toBeTrue();
});

it('rejects SKU without marketplace link', function () {
    $fixture = seedListingQtyPilotFixture();
    $fixture['item']->update(['shopee_item_id' => 0, 'shopee_model_id' => 0]);

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-listing-push');

    actingAs($user)
        ->post(route('omnichannel.listing-qty-push.store'), [
            'item_id' => $fixture['item']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'set',
            'qty' => 5,
        ])
        ->assertRedirect(route('omnichannel.listing-qty-push.index'))
        ->assertSessionHas('error', fn (string $msg) => str_contains($msg, 'belum punya link marketplace'));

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

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-listing-push');

    actingAs($user)
        ->post(route('omnichannel.listing-qty-push.store'), [
            'item_id' => $fixture['item']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'set',
            'qty' => 9,
        ])
        ->assertRedirect(route('omnichannel.listing-qty-push.index'))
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
        ->get(route('omnichannel.listing-qty-push.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-listing-qty-push-page"', false)
        ->assertSee('data-testid="listing-qty-test-form"', false);

    actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'listing-sync']))
        ->assertOk()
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

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-settings');

    actingAs($user)
        ->post(route('omnichannel.listing-qty-push.store'), [
            'item_id' => $fixture['item']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'add',
            'qty' => 4,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($pushedQty)->toBe(14);
});

it('listing qty item search requires permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    actingAs($user)
        ->get(route('omnichannel.listing-qty-push.item-search', ['search' => 'PILOT']))
        ->assertForbidden();
});

it('shows listing qty push page without allowlist env', function () {
    seedListingQtyPilotFixture();
    config(['marketplace.listing_push.allowlist_item_ids' => []]);

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-listing-push');

    actingAs($user)
        ->get(route('omnichannel.listing-qty-push.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-listing-qty-push-page"', false)
        ->assertSee('data-testid="listing-qty-test-form"', false)
        ->assertSee('data-testid="listing-qty-item-id"', false)
        ->assertSee('name="item_id"', false);
});

it('rejects listing qty push when item_id is missing', function () {
    $fixture = seedListingQtyPilotFixture();

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-listing-push');

    actingAs($user)
        ->post(route('omnichannel.listing-qty-push.store'), [
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'set',
            'qty' => 5,
        ])
        ->assertSessionHasErrors(['item_id']);

    expect(MarketplaceListingStockPush::query()->count())->toBe(0);
});

it('settings listing sync tab links to dedicated page', function () {
    seedListingQtyPilotFixture();

    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-settings');

    actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'listing-sync']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-listing-qty-test-link"', false)
        ->assertSee(route('omnichannel.listing-qty-push.index'), false)
        ->assertDontSee('data-testid="listing-qty-test-form"', false);
});

it('generates omnichannel-listing-push permission', function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    expect(Permission::query()->where('name', 'omnichannel-listing-push')->exists())->toBeTrue();
});

it('settings pilot listing push bypasses idempotent success skip', function () {
    $fixture = seedListingQtyPilotFixture();

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(1);
    });

    MarketplaceListingStockPush::query()->create([
        'item_id' => $fixture['item']->id,
        'channel' => 'shopee',
        'shop_ref' => '7020',
        'platform_location_id' => 'IDZ',
        'trigger' => MarketplaceListingStockPusher::TRIGGER_SETTINGS_PILOT,
        'idempotency_key' => 'pilot-idem-existing',
        'requested_qty' => 1,
        'outcome' => 'success',
        'pushed_at' => now(),
    ]);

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
    $user->givePermissionTo('omnichannel-listing-push');

    actingAs($user)
        ->post(route('omnichannel.listing-qty-push.store'), [
            'item_id' => $fixture['item']->id,
            'warehouse_id' => $fixture['warehouse']->id,
            'mode' => 'add',
            'qty' => 1,
        ])
        ->assertRedirect(route('omnichannel.listing-qty-push.index'))
        ->assertSessionHas('success');
});