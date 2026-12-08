<?php

use App\Jobs\RefreshOmnichannelOrdersDashboardSnapshotJob;
use App\Models\MarketplaceChannelOrder;
use App\Models\OmnichannelStat;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\OmnichannelOpsBucketStatsCache;
use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotRefresher;
use App\Services\Marketplace\OmnichannelStatsScope;
use App\Services\Marketplace\OmnichannelStatsStore;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

beforeEach(function () {
    if (! Schema::hasTable('omnichannel_stats')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_08_130000_create_omnichannel_stats_table.php',
            '--force' => true,
        ]);
    }

    OmnichannelStat::query()->delete();
    Cache::flush();
    config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => false]);
});

it('refresh command writes flat stat rows for scheduled scopes', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        test()->markTestSkipped('marketplace_channel_orders missing');
    }

    Artisan::call('omnichannel:refresh-dashboard-snapshots');

    $scopeCount = 8;
    $statCodesPerScope = count(MarketplaceChannelOrderOpsBucket::ALLOWED);

    expect(OmnichannelStat::query()->count())->toBe($scopeCount * $statCodesPerScope);
});

it('countBuckets reads omnichannel_stats without aggregate', function () {
    Queue::fake();

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => 0,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    $counts = app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();
    $counts[MarketplaceChannelOrderOpsBucket::BUCKET_ALL] = 9;

    app(OmnichannelStatsStore::class)->upsertForFilters($filters, $counts);

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('aggregateBucketCounts');
        $mock->shouldReceive('emptyBucketCounts')->andReturn(app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts());
    });

    $cache = app(OmnichannelOpsBucketStatsCache::class);
    $read = $cache->countBuckets(MarketplaceChannelOrder::query(), $filters);

    expect($read[MarketplaceChannelOrderOpsBucket::BUCKET_ALL])->toBe(9)
        ->and($cache->lastCountsWereStale())->toBeFalse();

    Queue::assertNotPushed(RefreshOmnichannelOrdersDashboardSnapshotJob::class);
});

it('marks stale and queues refresh when stats are older than fresh window', function () {
    Queue::fake();
    config(['marketplace.dashboard_cache.ops_snapshot_fresh_seconds' => 300]);

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => 0,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    $scope = OmnichannelStatsScope::fromFilters($filters);
    foreach (MarketplaceChannelOrderOpsBucket::ALLOWED as $statCode) {
        OmnichannelStat::query()->create(array_merge($scope, [
            'stat_code' => $statCode,
            'count' => 0,
            'refreshed_at' => now()->subMinutes(10),
        ]));
    }

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('aggregateBucketCounts');
        $mock->shouldReceive('emptyBucketCounts')->andReturn(app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts());
    });

    $cache = app(OmnichannelOpsBucketStatsCache::class);
    $cache->countBuckets(MarketplaceChannelOrder::query(), $filters);

    expect($cache->lastCountsWereStale())->toBeTrue();
    Queue::assertPushed(RefreshOmnichannelOrdersDashboardSnapshotJob::class);
});

it('cold miss runs one aggregate refresh instead of serving all zeros', function () {
    Queue::fake();

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => 0,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    $empty = app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();
    $empty[MarketplaceChannelOrderOpsBucket::BUCKET_ALL] = 4;

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (MockInterface $mock) use ($empty): void {
        $mock->shouldReceive('aggregateBucketCounts')->once()->andReturn($empty);
        $mock->shouldReceive('emptyBucketCounts')->andReturn(app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts());
    });

    $cache = app(OmnichannelOpsBucketStatsCache::class);
    $read = $cache->countBuckets(MarketplaceChannelOrder::query(), $filters);

    expect($read[MarketplaceChannelOrderOpsBucket::BUCKET_ALL])->toBe(4)
        ->and($cache->lastCountsWereStale())->toBeFalse();

    Queue::assertNotPushed(RefreshOmnichannelOrdersDashboardSnapshotJob::class);
});

it('http warehouse_id zero matches cron scope for omnichannel_stats read', function () {
    Queue::fake();

    $catalogFilters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => 0,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    $counts = app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();
    $counts[MarketplaceChannelOrderOpsBucket::BUCKET_ALL] = 11;
    app(OmnichannelStatsStore::class)->upsertForFilters($catalogFilters, $counts);

    $httpFilters = array_merge($catalogFilters, ['warehouse_id' => null]);

    expect(OmnichannelStatsScope::fromFilters($catalogFilters))
        ->toEqual(OmnichannelStatsScope::fromFilters($httpFilters));

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('aggregateBucketCounts');
        $mock->shouldReceive('emptyBucketCounts')->andReturn(app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts());
    });

    $cache = app(OmnichannelOpsBucketStatsCache::class);
    $read = $cache->countBuckets(MarketplaceChannelOrder::query(), $httpFilters);

    expect($read[MarketplaceChannelOrderOpsBucket::BUCKET_ALL])->toBe(11)
        ->and($cache->lastCountsWereStale())->toBeFalse();

    Queue::assertNotPushed(RefreshOmnichannelOrdersDashboardSnapshotJob::class);
});

it('refresher persists aggregate counts as flat stat rows', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        test()->markTestSkipped('marketplace_channel_orders missing');
    }

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SNAP-REFRESH-1',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => 0,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    app(OmnichannelOrdersDashboardSnapshotRefresher::class)->refreshForFilters($filters);

    $row = app(OmnichannelStatsStore::class)->readForFilters($filters);
    expect($row)->not->toBeNull()
        ->and($row['counts'][MarketplaceChannelOrderOpsBucket::BUCKET_ALL])->toBeGreaterThan(0);
});

it('ops bucket list filter still scopes orders when stats served from db', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        test()->markTestSkipped('marketplace_channel_orders missing');
    }

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'OPS-FILTER-UNPROC',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'OPS-FILTER-SHIP',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $user = \App\Models\User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => true]);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
        ]))
        ->assertOk()
        ->assertSee('OPS-FILTER-UNPROC')
        ->assertDontSee('OPS-FILTER-SHIP');
});