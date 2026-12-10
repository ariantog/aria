<?php

use App\Models\User;
use App\Services\PermissionGenerator;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::firstOrCreate(['name' => 'omnichannel-tools', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'omnichannel-view', 'guard_name' => 'web']);
});

it('serves tools panduan pdf for authorized user', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    actingAs($user)
        ->get(route('omnichannel.tools.panduan-pdf'))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('denies tools panduan pdf without permission', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    actingAs($user)
        ->get(route('omnichannel.tools.panduan-pdf'))
        ->assertForbidden();
});

it('shows download panduan link on tools page', function () {
    User::factory()->create();
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-tools');

    actingAs($user)
        ->get(route('omnichannel.tools.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tools-download-panduan-pdf"', false)
        ->assertSee('Unduh panduan Tools (PDF)', false);
});