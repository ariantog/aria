<?php

use App\Models\User;
use App\Services\PermissionGenerator;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('serves cutover checklist panduan pdf for authorized user', function () {
    $user = User::factory()->create(['id' => 9201]);
    $user->givePermissionTo('omnichannel-view');

    $this->actingAs($user)
        ->get(route('omnichannel.settings.cutover-checklist-pdf'))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('denies cutover checklist panduan without permission', function () {
    $user = User::factory()->create(['id' => 9202]);

    $this->actingAs($user)
        ->get(route('omnichannel.settings.cutover-checklist-pdf'))
        ->assertForbidden();
});

it('shows cutover checklist download on fulfillment settings tab', function () {
    $user = User::factory()->create(['id' => 9203]);
    $user->givePermissionTo('omnichannel-view');

    $this->actingAs($user)
        ->get(route('omnichannel.settings.index', ['tab' => 'fulfillment']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-settings-download-cutover-checklist-pdf"', false)
        ->assertSee('Unduh panduan cek cutover (PDF)', false);
});