<?php

use App\Models\Item;
use App\Services\PermissionGenerator;
use App\Support\PermissionGrouper;
use Spatie\Permission\Models\Permission;

test('permission generator registers cost-view on Item module', function () {
    Permission::query()->where('name', 'cost-view')->where('guard_name', 'web')->delete();

    app(PermissionGenerator::class)->generateForModule('Item');

    expect(Permission::query()->where('name', 'cost-view')->where('guard_name', 'web')->exists())->toBeTrue();
});

test('cost-view permission groups under Items in role matrix', function () {
    expect(PermissionGrouper::resolveGroup(Item::getPermissions()['cost-view']))->toBe('Items');
});