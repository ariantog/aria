<?php

use App\Models\User;
use App\Services\PermissionGenerator;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('serves stock post panel panduan pdf for authorized user', function () {
    $user = User::factory()->create(['id' => 9201]);
    $user->givePermissionTo('omnichannel-view');

    $this->actingAs($user)
        ->get(route('omnichannel.orders.stock-post-panduan-pdf'))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('denies stock post panel panduan pdf without permission', function () {
    $user = User::factory()->create(['id' => 9202]);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.stock-post-panduan-pdf'))
        ->assertForbidden();
});

it('shows download panduan link on current orders view', function () {
    $user = User::factory()->create(['id' => 9203]);
    $user->givePermissionTo('omnichannel-view');

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-download-stock-post-panduan-pdf"', false)
        ->assertSee('Unduh panduan Stock &amp; post (PDF)', false);
});