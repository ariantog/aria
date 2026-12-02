<?php

use App\Jobs\WarmOmnichannelOpsBucketStatsJob;
use App\Models\OmnichannelPostSellStat;
use App\Models\User;
use App\Services\Marketplace\OmnichannelPostSellStatsQuery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

beforeEach(function () {
    if (! Schema::hasTable('omnichannel_post_sell_stats')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_11_28_210000_create_omnichannel_post_sell_stats_table.php',
            '--force' => true,
        ]);
    }

    OmnichannelPostSellStat::query()->where('id', OmnichannelPostSellStat::ROW_ID)->delete();
    config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => false]);
});

it('eligible post sell pill returns ok without sync aggregate', function () {
    Queue::fake();
    config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => false]);

    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'all',
            'sell_post' => 'eligible',
        ]))
        ->assertOk()
        ->assertSee('sell_post=eligible', false);
});

it('orders index avoids sync post sell rebuild and ops aggregate on http get', function () {
    Queue::fake();

    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    $this->mock(OmnichannelPostSellStatsQuery::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('computeCountsFromDatabase');
    });

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-page"', false);

    Queue::assertPushed(WarmOmnichannelOpsBucketStatsJob::class);
});

it('compare index renders without running post sell stats query', function () {
    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    $this->mock(OmnichannelPostSellStatsQuery::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('computeCountsFromDatabase');
    });

    $this->actingAs($user)
        ->get(route('omnichannel.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-missed-push-card"', false);
});