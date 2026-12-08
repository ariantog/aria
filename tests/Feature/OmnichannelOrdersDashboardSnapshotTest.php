<?php

use App\Jobs\RefreshOmnichannelOrdersDashboardSnapshotJob;
use App\Models\MarketplaceChannelOrder;
use App\Models\OmnichannelOrdersDashboardSnapshot;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\OmnichannelOpsBucketStatsCache;
use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotRefresher;
use App\Services\Marketplace\OmnichannelOrdersDashboardSnapshotStore;
use App\Services\Marketplace\OmnichannelOrdersStatsFingerprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

beforeEach(function () {
    if (! Schema::hasTable('omnichannel_orders_dashboard_snapshots')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_08_120000_create_omnichannel_orders_dashboard_snapshots_table.php',
            '--force' => true,
        ]);
    }

    OmnichannelOrdersDashboardSnapshot::query()->delete();
    Cache::flush();
    config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => false]);
});

it('refresh command writes snapshot rows for scheduled fingerprints', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        test()->markTestSkipped('marketplace_channel_orders missing');
    }

    Artisan::call('omnichannel:refresh-dashboard-snapshots');

    expect(OmnichannelOrdersDashboardSnapshot::query()->count())->toBe(8);
});

it('countBuckets reads db snapshot without aggregate', function () {
    Queue::fake();

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => null,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    $counts = app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();
    $counts[MarketplaceChannelOrderOpsBucket::BUCKET_ALL] = 9;

    app(OmnichannelOrdersDashboardSnapshotStore::class)->upsertForFilters($filters, $counts);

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

it('marks stale and queues refresh when snapshot is older than fresh window', function () {
    Queue::fake();
    config(['marketplace.dashboard_cache.ops_snapshot_fresh_seconds' => 300]);

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => null,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    $fp = OmnichannelOrdersStatsFingerprint::fromFilters($filters);
    OmnichannelOrdersDashboardSnapshot::query()->create([
        'fingerprint' => $fp,
        'channel' => 'all',
        'bucket_counts' => app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts(),
        'computed_at' => now()->subMinutes(10),
    ]);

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
        'warehouse_id' => null,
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

it('http warehouse_id zero matches scheduled snapshot fingerprint', function () {
    Queue::fake();

    $catalogFilters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => null,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    $counts = app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();
    $counts[MarketplaceChannelOrderOpsBucket::BUCKET_ALL] = 11;
    app(OmnichannelOrdersDashboardSnapshotStore::class)->upsertForFilters($catalogFilters, $counts);

    $httpFilters = array_merge($catalogFilters, ['warehouse_id' => 0]);

    expect(OmnichannelOrdersStatsFingerprint::fromFilters($catalogFilters))
        ->toBe(OmnichannelOrdersStatsFingerprint::fromFilters($httpFilters));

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

it('refresher persists aggregate counts for filters', function () {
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
        'warehouse_id' => null,
        'shop_ref' => null,
        'order_ref' => null,
    ];

    app(OmnichannelOrdersDashboardSnapshotRefresher::class)->refreshForFilters($filters);

    $row = app(OmnichannelOrdersDashboardSnapshotStore::class)->readForFilters($filters);
    expect($row)->not->toBeNull();
});