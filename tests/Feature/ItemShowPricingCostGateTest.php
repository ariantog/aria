<?php

use App\Models\Item;
use App\Models\ReadonlyExport;
use App\Models\User;
use Spatie\Permission\Models\Permission;

test('item show hides base and cny cost without cost-view permission', function () {
    Permission::findOrCreate(Item::getPermissions()['view'], 'web');

    $viewer = User::factory()->create(['id' => 50]);
    $viewer->givePermissionTo(Item::getPermissions()['view']);

    $item = Item::factory()->create([
        'cost' => 42_000,
        'reseller_price' => 72_000,
        'price' => 149_000,
    ]);

    $this->actingAs($viewer)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertDontSee('data-testid="item-show-base-cost"', false)
        ->assertDontSee('data-testid="item-show-cost-cny"', false)
        ->assertSee('data-testid="item-show-reseller-price"', false)
        ->assertSee('Reseller:', false);
});

test('item show shows costs for superadmin user id 1', function () {
    Permission::findOrCreate(Item::getPermissions()['view'], 'web');

    $superadmin = User::query()->find(1) ?? User::factory()->create(['id' => 1, 'username' => 'superadmin']);
    if (! $superadmin->hasPermissionTo(Item::getPermissions()['view'])) {
        $superadmin->givePermissionTo(Item::getPermissions()['view']);
    }

    $item = Item::factory()->create([
        'cost' => 42_000,
        'reseller_price' => 72_000,
        'price' => 149_000,
    ]);

    $this->actingAs($superadmin)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertSee('data-testid="item-show-base-cost"', false)
        ->assertSee('42', false)
        ->assertSee('data-testid="item-show-reseller-price"', false);
});

test('item show shows costs when user has cost-view permission', function () {
    Permission::findOrCreate(Item::getPermissions()['view'], 'web');
    Permission::findOrCreate(ReadonlyExport::getPermissions()['cost-view'], 'web');

    $analyst = User::factory()->create(['id' => 51]);
    $analyst->givePermissionTo([Item::getPermissions()['view'], ReadonlyExport::getPermissions()['cost-view']]);

    $item = Item::factory()->create([
        'cost' => 42_000,
        'price' => 149_000,
    ]);

    $this->actingAs($analyst)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertSee('data-testid="item-show-base-cost"', false);
});