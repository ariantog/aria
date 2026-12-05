<?php

use App\Models\Addrbook;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\OmnichannelUserWarehouseScope;
use App\Services\PermissionGenerator;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    app(PermissionGenerator::class)->generateForModule('User');

    if (! User::query()->whereKey(User::SUPERADMIN_ID)->exists()) {
        User::factory()->create(['id' => User::SUPERADMIN_ID]);
    }
});

function seedWarehouseScopedOrders(Addrbook $whA, Addrbook $whB): void
{
    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SCOPE-WH-A',
        'shop_ref' => 'shop-scope',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $whA->id,
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SCOPE-WH-B',
        'shop_ref' => 'shop-scope',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $whB->id,
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SCOPE-UNMAPPED',
        'shop_ref' => 'shop-scope',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);
}

it('limits scoped users to allowed aria_warehouse_id rows', function () {
    $whA = Addrbook::factory()->warehouse()->create(['name' => 'Scope A']);
    $whB = Addrbook::factory()->warehouse()->create(['name' => 'Scope B']);
    seedWarehouseScopedOrders($whA, $whB);

    $viewer = User::factory()->create([
        'all_omnichannel_warehouses' => false,
    ]);
    $viewer->omnichannelWarehouses()->sync([$whA->id]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'date_from' => now()->subDays(30)->format('Y-m-d'),
        'date_to' => now()->format('Y-m-d'),
    ]));

    $refs = $inbox->ordersQuery($filters, $viewer)->pluck('order_ref')->all();

    expect($refs)->toContain('SCOPE-WH-A')
        ->not->toContain('SCOPE-WH-B')
        ->not->toContain('SCOPE-UNMAPPED');
});

it('shows unmapped orders to scoped users when shop_ref maps to an allowed warehouse', function () {
    $whA = Addrbook::factory()->warehouse()->create();
    $whB = Addrbook::factory()->warehouse()->create();

    \App\Models\Shopeesync::factory()->create([
        'warehouse_id' => $whA->id,
        'shop_id' => 50101,
    ]);

    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SCOPE-UNMAPPED-SHOP',
        'shop_ref' => '50101',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SCOPE-UNMAPPED-OTHER-SHOP',
        'shop_ref' => '99999',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);

    $viewer = User::factory()->create(['all_omnichannel_warehouses' => false]);
    $viewer->omnichannelWarehouses()->sync([$whA->id]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'date_from' => now()->subDays(30)->format('Y-m-d'),
        'date_to' => now()->format('Y-m-d'),
    ]));

    $refs = $inbox->ordersQuery($filters, $viewer)->pluck('order_ref')->all();

    expect($refs)->toContain('SCOPE-UNMAPPED-SHOP')
        ->not->toContain('SCOPE-UNMAPPED-OTHER-SHOP');
});

it('shows unmapped orders only to all-warehouse viewers when shop has no mapping', function () {
    $whA = Addrbook::factory()->warehouse()->create();
    $whB = Addrbook::factory()->warehouse()->create();
    seedWarehouseScopedOrders($whA, $whB);

    $allViewer = User::factory()->create(['all_omnichannel_warehouses' => true]);
    $scopedViewer = User::factory()->create(['all_omnichannel_warehouses' => false]);
    $scopedViewer->omnichannelWarehouses()->sync([$whA->id]);

    $scope = app(OmnichannelUserWarehouseScope::class);
    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'date_from' => now()->subDays(30)->format('Y-m-d'),
        'date_to' => now()->format('Y-m-d'),
    ]));

    $allRefs = $inbox->ordersQuery($filters, $allViewer)->pluck('order_ref')->all();
    $scopedRefs = $inbox->ordersQuery($filters, $scopedViewer)->pluck('order_ref')->all();

    expect($allRefs)->toContain('SCOPE-UNMAPPED');
    expect($scopedRefs)->not->toContain('SCOPE-UNMAPPED');
    expect($scope->seesAllWarehousesIncludingUnmapped($allViewer))->toBeTrue();
    expect($scope->seesAllWarehousesIncludingUnmapped($scopedViewer))->toBeFalse();
});

it('applies the same warehouse scope to stats queries', function () {
    $whA = Addrbook::factory()->warehouse()->create();
    $whB = Addrbook::factory()->warehouse()->create();
    seedWarehouseScopedOrders($whA, $whB);

    $viewer = User::factory()->create(['all_omnichannel_warehouses' => false]);
    $viewer->omnichannelWarehouses()->sync([$whA->id]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'date_from' => now()->subDays(30)->format('Y-m-d'),
        'date_to' => now()->format('Y-m-d'),
    ]));

    expect($inbox->ordersQueryForStats($filters, $viewer)->count())->toBe(1);
    expect($inbox->ordersQueryForStats($filters)->count())->toBe(3);
});

it('filters warehouse dropdown options for scoped omnichannel users', function () {
    $whA = Addrbook::factory()->warehouse()->create(['name' => 'Dropdown A']);
    $whB = Addrbook::factory()->warehouse()->create(['name' => 'Dropdown B']);

    \App\Models\MarketplaceWarehouseSync::query()->create([
        'channel' => 'shopee',
        'shop_ref' => '1',
        'platform_warehouse_id' => 'pw-a',
        'platform_location_id' => '',
        'platform_warehouse_name' => 'P A',
        'warehouse_id' => $whA->id,
    ]);
    \App\Models\MarketplaceWarehouseSync::query()->create([
        'channel' => 'shopee',
        'shop_ref' => '2',
        'platform_warehouse_id' => 'pw-b',
        'platform_location_id' => '',
        'platform_warehouse_name' => 'P B',
        'warehouse_id' => $whB->id,
    ]);

    $viewer = User::factory()->create(['all_omnichannel_warehouses' => false]);
    $viewer->omnichannelWarehouses()->sync([$whA->id]);

    Permission::findOrCreate('omnichannel-orders', 'web');
    $viewer->givePermissionTo('omnichannel-orders');

    $this->actingAs($viewer)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('Dropdown A', false)
        ->assertDontSee('Dropdown B', false);
});

it('persists omnichannel warehouse scope from user edit form', function () {
    $editor = User::factory()->create();
    $editor->givePermissionTo([
        Permission::findOrCreate('users-edit', 'web'),
        Permission::findOrCreate('users-omnichannel-warehouses-edit', 'web'),
    ]);

    $whA = Addrbook::factory()->warehouse()->create();
    $whB = Addrbook::factory()->warehouse()->create();

    \App\Models\MarketplaceWarehouseSync::query()->create([
        'channel' => 'shopee',
        'shop_ref' => '99',
        'platform_warehouse_id' => 'pw',
        'platform_location_id' => '',
        'platform_warehouse_name' => 'P',
        'warehouse_id' => $whA->id,
    ]);

    $target = User::factory()->create(['all_omnichannel_warehouses' => true]);

    $this->actingAs($editor)
        ->put(route('users.update', $target), [
            'name' => $target->name,
            'username' => $target->username,
            'role' => $target->roles()->first()?->name ?? \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'staff', 'guard_name' => 'web'])->name,
            'location_id' => '',
            'active' => 1,
            'all_omnichannel_warehouses' => 0,
            'omnichannel_warehouse_ids' => [$whA->id],
        ])
        ->assertRedirect(route('users.index'));

    $target->refresh();
    expect($target->all_omnichannel_warehouses)->toBeFalse();
    expect($target->omnichannelWarehouses()->pluck('warehouse_id')->all())->toBe([$whA->id]);
});

it('shows omnichannel warehouse assignment on user edit when editor may assign', function () {
    $editor = User::factory()->create();
    $editor->givePermissionTo([
        Permission::findOrCreate('users-edit', 'web'),
        Permission::findOrCreate('omnichannel-orders-scope-edit', 'web'),
    ]);

    $target = User::factory()->create();

    $this->actingAs($editor)
        ->get(route('users.edit', $target))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-warehouse-assignment"', false);
});