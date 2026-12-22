<?php

use App\Models\OmnichannelCourierMappingEntry;
use App\Models\User;
use App\Services\Marketplace\OmnichannelCourierMapping;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    if (! Schema::hasTable('omnichannel_courier_mappings')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_22_100000_install_omnichannel_courier_mappings_table.php',
            '--force' => true,
        ]);
    }
});

it('allows superadmin to create kurir mapping and busts cache', function () {
    $admin = User::factory()->create(['id' => 1, 'username' => 'superadmin-test']);
    $map = app(OmnichannelCourierMapping::class);

    $slug = 'test_courier_'.uniqid();
    $label = 'Test Courier Display';

    $response = $this->actingAs($admin)->post(route('omnichannel.settings.kurir-mappings.store'), [
        'slug' => $slug,
        'label' => $label,
        'aliases_text' => "Test Courier Alias\nTest Courier Alias",
        'in_filter' => '1',
        'sort_order' => '500',
    ]);

    $response->assertRedirect(route('omnichannel.settings.index', ['tab' => 'kurir']));

    expect(OmnichannelCourierMappingEntry::query()->where('slug', $slug)->exists())->toBeTrue()
        ->and($map->displayLabel('Test Courier Alias'))->toBe($label);

    OmnichannelCourierMappingEntry::query()->where('slug', $slug)->delete();
    $map->bustCache();
});

it('renders kurir settings tab for settings viewers', function () {
    $admin = User::factory()->create(['id' => 1]);

    $this->actingAs($admin)
        ->get(route('omnichannel.settings.index', ['tab' => 'kurir']))
        ->assertOk()
        ->assertSee('Mapping Kurir', false);
});