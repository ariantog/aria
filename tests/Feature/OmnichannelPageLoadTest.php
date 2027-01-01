<?php

use App\Models\OmnichannelPostSellStat;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\OmnichannelOpsBucketStatsCache;
use App\Services\Marketplace\OmnichannelPostSellStatsQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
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

    $request = Request::create('/omnichannel/orders', 'GET', ['view' => 'orders']);
    $request->setUserResolver(fn () => $user);
    $filters = app(MarketplaceWebhookInboxQuery::class)->parseFilters($request);
    $cache = app(OmnichannelOpsBucketStatsCache::class);
    $stale = app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();
    unset($stale['native_posted']);
    Cache::put(OmnichannelOpsBucketStatsCache::STALE_KEY_PREFIX.$cache->fingerprint($filters), $stale);

    $this->mock(OmnichannelPostSellStatsQuery::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('computeCountsFromDatabase');
    });

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('aggregateBucketCounts');
        $mock->shouldReceive('errorTabPredicateSql')->andReturn('error_status IS NOT NULL');
        $mock->shouldReceive('unpaidTabPredicateSql')->andReturn("order_status = 'UNPAID'");
        $mock->shouldIgnoreMissing();
    });

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-page"', false)
        ->assertSee('data-testid="omnichannel-orders-pill-bar"', false);

    Queue::assertNothingPushed();
});

it('orders index defaults to 50 rows per page when per_page is omitted', function () {
    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    $request = Request::create('/omnichannel/orders', 'GET', ['view' => 'orders']);
    $filters = app(MarketplaceWebhookInboxQuery::class)->parseFilters($request);
    expect($filters['per_page'])->toBe(50);

    $response = $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']));

    $response->assertOk();
    expect($response->viewData('filters')['per_page'])->toBe(50);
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
