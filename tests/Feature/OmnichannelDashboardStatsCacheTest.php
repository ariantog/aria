<?php

use App\Models\Addrbook;
use App\Models\MarketplaceOrderShadow;
use App\Models\OmnichannelPostSellStat;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\OmnichannelCompareDashboardStats;
use App\Services\Marketplace\OmnichannelDashboardCacheBuster;
use App\Services\Marketplace\OmnichannelOpsBucketStatsCache;
use App\Services\Marketplace\OmnichannelPostSellDashboardStats;
use App\Services\Marketplace\OmnichannelPostSellStatsQuery;
use App\Services\Marketplace\OmnichannelPostSellStatsStore;
use Illuminate\Support\Carbon;
use App\Jobs\RefreshOmnichannelPostSellStatsJob;
use App\Jobs\RefreshOmnichannelOrdersDashboardSnapshotJob;
use App\Jobs\WarmOmnichannelOpsBucketStatsJob;
use App\Models\OmnichannelOrdersDashboardSnapshot;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee'],
        'marketplace.dashboard_cache.compare_stats_ttl_seconds' => 300,
        'marketplace.dashboard_cache.post_sell_fresh_seconds' => 60,
        'marketplace.dashboard_cache.ops_bucket_sync_warm' => true,
    ]);

    if (! Schema::hasTable('omnichannel_post_sell_stats')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_11_28_210000_create_omnichannel_post_sell_stats_table.php',
            '--force' => true,
        ]);
    }

    if (! Schema::hasTable('omnichannel_orders_dashboard_snapshots')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_08_120000_create_omnichannel_orders_dashboard_snapshots_table.php',
            '--force' => true,
        ]);
    }

    OmnichannelPostSellStat::query()->where('id', OmnichannelPostSellStat::ROW_ID)->delete();
    OmnichannelOrdersDashboardSnapshot::query()->delete();
    Cache::flush();
});

it('rebuilds post sell snapshot and dashboard reads cached row', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-CACHE-POSTED',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'CACHE-POSTED',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $txn->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $store = app(OmnichannelPostSellStatsStore::class);
    $store->rebuildFull();

    $stats = app(OmnichannelPostSellDashboardStats::class)->counts();

    expect($stats['posted'])->toBe(1)
        ->and($stats['stats_updated_at'])->not->toBeNull()
        ->and($stats['stats_stale'])->toBeFalse();
});

it('does not full scan post sell stats on stale snapshot read', function () {
    OmnichannelPostSellStat::query()->insert([
        'id' => OmnichannelPostSellStat::ROW_ID,
        'scope_key' => app(\App\Services\Marketplace\OmnichannelPostSellStatsScope::class)->scopeKey(),
        'posted' => 3,
        'eligible_to_post' => 2,
        'errors' => 1,
        'updated_at' => now()->subMinutes(10),
    ]);

    $this->mock(OmnichannelPostSellStatsQuery::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('computeCountsFromDatabase');
    });

    $stats = app(OmnichannelPostSellStatsStore::class)->countsForDashboard();

    expect($stats['posted'])->toBe(3)
        ->and($stats['eligible_to_post'])->toBe(2)
        ->and($stats['stats_stale'])->toBeTrue();
});

it('refreshes post sell stats via artisan reconcile command', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'CMD-ERR',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    Artisan::call('omnichannel:refresh-post-sell-stats');

    $stats = app(OmnichannelPostSellDashboardStats::class)->counts();
    expect($stats['errors'])->toBe(1);
});

it('ops bucket stats cache uses single-scan aggregate on miss', function () {
    $empty = app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (MockInterface $mock) use ($empty): void {
        $mock->shouldReceive('aggregateBucketCounts')
            ->once()
            ->andReturn([
                MarketplaceChannelOrderOpsBucket::BUCKET_ALL => 2,
                MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED => 1,
                MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP => 0,
                MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT => 1,
                MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED => 0,
                MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED => 0,
                MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT => 0,
                MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL => 0,
            ]);
        $mock->shouldReceive('emptyBucketCounts')->andReturn($empty);
        $mock->shouldNotReceive('countBuckets');
    });

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => null,
        'shop_ref' => null,
        'order_ref' => null,
    ];
    $base = MarketplaceChannelOrder::query();

    $counts = app(OmnichannelOpsBucketStatsCache::class)->countBuckets($base, $filters);

    expect($counts[MarketplaceChannelOrderOpsBucket::BUCKET_ALL])->toBe(2);
});

it('debounces ops bucket version bumps', function () {
    $buster = app(OmnichannelDashboardCacheBuster::class);
    config(['marketplace.dashboard_cache.ops_bucket_bust_debounce_seconds' => 60]);

    $buster->bumpOpsBucketVersion();
    $first = $buster->opsBucketVersion();
    $buster->bumpOpsBucketVersion();
    $second = $buster->opsBucketVersion();

    expect($first)->toBeGreaterThan(0)
        ->and($second)->toBe($first);
});

it('aggregates ops bucket counts in one query matching legacy counters', function () {
    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'AGG-UNPROC',
        'order_status' => 'PROCESSED',
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'AGG-SHIP',
        'order_status' => 'SHIPPED',
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    $filters = [
        'channel' => 'all',
        'date_from' => Carbon::now()->subDays(7)->startOfDay(),
        'date_to' => Carbon::now()->endOfDay(),
        'warehouse_id' => null,
        'shop_ref' => null,
        'order_ref' => null,
        'order_status' => null,
        'view' => 'orders',
        'ops_bucket' => 'all',
        'per_page' => 25,
    ];

    $base = $inbox->ordersQueryForStats($filters);
    $aggregate = $ops->aggregateBucketCounts(clone $base, 'all');
    unset($aggregate['native_posted']);
    $legacy = $ops->countBuckets(clone $base);

    expect($aggregate)->toBe($legacy);
});

it('caches shadow compare stats until busted', function () {
    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 1,
        'external_order_sn' => 'CMP-CACHE-1',
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'last_event_at' => now(),
    ]);

    $service = app(OmnichannelCompareDashboardStats::class);
    $first = $service->counts();
    expect($first['matched'])->toBeGreaterThanOrEqual(1);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 1,
        'external_order_sn' => 'CMP-CACHE-2',
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MISMATCH,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'last_event_at' => now(),
    ]);

    $stillCached = $service->counts();
    expect($stillCached['matched'])->toBe($first['matched']);

    app(OmnichannelDashboardCacheBuster::class)->bustCompareStats();
    $fresh = $service->counts();
    expect($fresh['matched'])->toBe($first['matched'])
        ->and($fresh['mismatch'])->toBeGreaterThan($stillCached['mismatch'] ?? 0);
});

it('orders index renders cached post sell stat chips with ops bucket cards', function () {
    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-native-post-sell-stats"', false)
        ->assertSee('data-testid="omnichannel-post-sell-eligible-count"', false)
        ->assertSee('data-testid="omnichannel-ops-bucket-cards"', false);
});

it('full scan query still matches eligibility for dashboard regression', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-REG-POSTED',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'REG-POSTED',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $txn->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $scan = app(OmnichannelPostSellStatsQuery::class)->computeCountsFromDatabase();
    expect($scan['posted'])->toBe(1);
});

it('persists expected_sell_invoice on channel order save when column exists', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'expected_sell_invoice')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_02_120000_add_expected_sell_invoice_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'INV-COL-PERSIST',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $order->refresh();

    expect($order->expected_sell_invoice)->toBe('SP-INV-COL-PERSIST');
});

it('runs one-shot aggregate on async miss when no db snapshot', function () {
    Queue::fake();
    config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => false]);
    Cache::flush();

    $empty = app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();
    $empty[MarketplaceChannelOrderOpsBucket::BUCKET_ALL] = 5;

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (MockInterface $mock) use ($empty): void {
        $mock->shouldReceive('aggregateBucketCounts')->once()->andReturn($empty);
        $mock->shouldReceive('emptyBucketCounts')->andReturn(app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts());
    });

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => 0,
        'shop_ref' => null,
        'order_ref' => null,
    ];
    $cache = app(OmnichannelOpsBucketStatsCache::class);
    $counts = $cache->countBuckets(MarketplaceChannelOrder::query(), $filters);

    expect($counts[MarketplaceChannelOrderOpsBucket::BUCKET_ALL])->toBe(5)
        ->and($cache->lastCountsWereStale())->toBeFalse();

    Queue::assertNotPushed(RefreshOmnichannelOrdersDashboardSnapshotJob::class);
    Queue::assertNotPushed(WarmOmnichannelOpsBucketStatsJob::class);
});

it('queues ops bucket warm and marks stale when snapshot exists on cache miss', function () {
    Queue::fake();
    config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => false]);
    Cache::flush();

    $filters = [
        'channel' => 'all',
        'date_from' => null,
        'date_to' => null,
        'warehouse_id' => null,
        'shop_ref' => null,
        'order_ref' => null,
    ];
    $cache = app(OmnichannelOpsBucketStatsCache::class);
    $stale = [
        MarketplaceChannelOrderOpsBucket::BUCKET_ALL => 12,
        MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED => 3,
        MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP => 2,
        MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT => 4,
        MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED => 1,
        MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED => 1,
        MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT => 0,
        MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL => 1,
    ];
    Cache::put(OmnichannelOpsBucketStatsCache::STALE_KEY_PREFIX.$cache->fingerprint($filters), $stale);

    $this->mock(MarketplaceChannelOrderOpsBucket::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('aggregateBucketCounts');
    });

    $counts = $cache->countBuckets(MarketplaceChannelOrder::query(), $filters);

    expect($counts[MarketplaceChannelOrderOpsBucket::BUCKET_ALL])->toBe(12)
        ->and($cache->lastCountsWereStale())->toBeTrue();

    Queue::assertPushed(RefreshOmnichannelOrdersDashboardSnapshotJob::class);
});

it('orders index shows ops stale hint when serving snapshot on cache miss', function () {
    Queue::fake();
    config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => false]);
    Cache::flush();

    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    $request = \Illuminate\Http\Request::create('/omnichannel/orders', 'GET', ['view' => 'orders']);
    $request->setUserResolver(fn () => $user);
    $filters = app(\App\Services\Marketplace\MarketplaceWebhookInboxQuery::class)->parseFilters($request);
    $cache = app(OmnichannelOpsBucketStatsCache::class);
    Cache::put(
        OmnichannelOpsBucketStatsCache::STALE_KEY_PREFIX.$cache->fingerprint($filters),
        app(MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts(),
    );

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-ops-bucket-stats-stale"', false);
});

it('queues debounced stats refresh instead of sync rebuild on missing snapshot row', function () {
    Queue::fake();

    OmnichannelPostSellStat::query()->where('id', OmnichannelPostSellStat::ROW_ID)->delete();

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'STATS-Q-JOB',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    Queue::assertPushed(RefreshOmnichannelPostSellStatsJob::class);

    $row = OmnichannelPostSellStat::query()->find(OmnichannelPostSellStat::ROW_ID);
    expect($row)->not->toBeNull();
});