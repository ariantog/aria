<?php

use App\Models\Addrbook;
use App\Models\Shopeesync;
use App\Models\User;
use App\Services\PermissionGenerator;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
});

it('serves item link panduan pdf for authorized user', function () {
    $user = User::factory()->create(['id' => 9101]);
    $user->givePermissionTo('omnichannel-view');

    $this->actingAs($user)
        ->get(route('omnichannel.item-links.panduan-pdf'))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('denies panduan pdf without item links permission', function () {
    $user = User::factory()->create(['id' => 9102]);

    $this->actingAs($user)
        ->get(route('omnichannel.item-links.panduan-pdf'))
        ->assertForbidden();
});

it('shows unduh panduan pdf button on item links page', function () {
    $user = User::factory()->create(['id' => 9103]);
    $user->givePermissionTo('omnichannel-view');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::factory()->create(['warehouse_id' => $warehouse->id, 'shop_id' => 501]);

    $this->actingAs($user)
        ->get(route('omnichannel.item-links.index', ['warehouse_id' => $warehouse->id]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-item-links-download-panduan-pdf"', false)
        ->assertSee('Unduh panduan item link (PDF)', false);
});