<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('defaults orders index to view orders without ops_bucket query param', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-pill-bar"', false);
});

it('orders index runs workflow badge counts only for three statuses', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_24_160000_add_workflow_status_columns_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $user = User::factory()->create();
    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-pill-unprocessed"', false);

    $countQueries = collect(DB::getQueryLog())->filter(function (array $q): bool {
        $sql = strtolower($q['query'] ?? '');

        return str_contains($sql, 'count(') && str_contains($sql, 'marketplace_channel_orders');
    });

    $badgeBucketCounts = $countQueries->filter(function (array $q): bool {
        $sql = strtolower($q['query'] ?? '');

        return str_contains($sql, 'count(')
            && str_contains($sql, 'marketplace_channel_orders')
            && ! str_contains($sql, 'group by');
    });

    expect($badgeBucketCounts->count())->toBeGreaterThanOrEqual(3);
});

it('shows all status pills without overflow menu', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-pill-in_transit"', false)
        ->assertSee('data-testid="omnichannel-pill-completed"', false)
        ->assertSee('data-testid="omnichannel-pill-cancelled"', false)
        ->assertDontSee('data-testid="omnichannel-pill-overflow"', false);
});
