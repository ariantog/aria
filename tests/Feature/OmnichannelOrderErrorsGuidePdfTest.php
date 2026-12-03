<?php

use App\Models\User;
use App\Services\PermissionGenerator;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('serves order errors panduan pdf for authorized user', function () {
    $user = User::factory()->create(['id' => 9211]);
    $user->givePermissionTo('omnichannel-view');

    $this->actingAs($user)
        ->get(route('omnichannel.orders.errors-panduan-pdf'))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('denies order errors panduan pdf without permission', function () {
    $user = User::factory()->create(['id' => 9212]);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.errors-panduan-pdf'))
        ->assertForbidden();
});

it('shows download errors panduan link on current orders view', function () {
    $user = User::factory()->create(['id' => 9213]);
    $user->givePermissionTo('omnichannel-view');

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-download-errors-panduan-pdf"', false)
        ->assertSee('Unduh panduan error SKU &amp; stok (PDF)', false);
});