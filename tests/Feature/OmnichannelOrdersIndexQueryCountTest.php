<?php

use App\Models\OmnichannelPostSellStat;
use App\Models\User;
use App\Models\OmnichannelStat;
use App\Services\Marketplace\OmnichannelOpsBucketStatsCache;
use App\Services\Marketplace\OmnichannelStatsStore;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    if (! Schema::hasTable('omnichannel_post_sell_stats')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_11_28_210000_create_omnichannel_post_sell_stats_table.php',
            '--force' => true,
        ]);
    }

    if (! Schema::hasTable('omnichannel_stats')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_08_130000_create_omnichannel_stats_table.php',
            '--force' => true,
        ]);
    }

    OmnichannelPostSellStat::query()->where('id', OmnichannelPostSellStat::ROW_ID)->delete();
    OmnichannelStat::query()->delete();
});

function omnichannelOrdersIndexQueryCount(bool $warmCaches, array $query = ['view' => 'orders', 'ops_bucket' => 'all']): int
{
    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    if ($warmCaches) {
        config(['marketplace.dashboard_cache.ops_bucket_sync_warm' => true]);
        $request = \Illuminate\Http\Request::create('/omnichannel/orders', 'GET', $query);
        $request->setUserResolver(fn () => $user);
        $filters = app(\App\Services\Marketplace\MarketplaceWebhookInboxQuery::class)->parseFilters($request);
        $counts = app(\App\Services\Marketplace\MarketplaceChannelOrderOpsBucket::class)->emptyBucketCounts();
        unset($counts['native_posted']);
        app(OmnichannelStatsStore::class)->upsertForFilters([
            'channel' => $filters['channel'],
            'date_from' => $filters['date_from'],
            'date_to' => $filters['date_to'],
            'warehouse_id' => $filters['warehouse_id'],
            'shop_ref' => $filters['shop_ref'],
            'order_ref' => $filters['order_ref'],
        ], $counts);
        $cache = app(OmnichannelOpsBucketStatsCache::class);
        $fp = $cache->fingerprint($filters);
        Cache::put('omnichannel.ops_buckets.v1.'.$fp, $counts, 90);
        Cache::put('omnichannel.webhook.warehouse_options', [], 120);
        Cache::put('omnichannel.webhook.shop_ref_warehouse_map', [], 120);
        Cache::put('omnichannel.webhook.mapped_shop_refs.all', collect(['1']), 120);
        $fp = app(\App\Services\Marketplace\MarketplaceWebhookInboxQuery::class);
        $request = \Illuminate\Http\Request::create('/omnichannel/orders', 'GET', $query);
        $filters = $fp->parseFilters($request);
        Cache::put(
            'omnichannel.workflow_badges.v1.'.hash('xxh128', json_encode([
                'channel' => (string) ($filters['channel'] ?? 'all'),
                'warehouse_id' => (string) ($filters['warehouse_id'] ?? ''),
                'shop_ref' => (string) ($filters['shop_ref'] ?? ''),
                'order_ref' => (string) ($filters['order_ref'] ?? ''),
                'tracking' => (string) ($filters['tracking'] ?? ''),
                'shipping_agent' => (string) ($filters['shipping_agent'] ?? ''),
                'awb_state' => (string) ($filters['awb_state'] ?? ''),
                'warehouse_acl' => '',
            ], JSON_THROW_ON_ERROR)),
            [
                \App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS => 0,
                \App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL => 0,
            ],
            90,
        );
        $agentFp = hash('xxh128', json_encode([
            'channel' => (string) ($filters['channel'] ?? 'all'),
            'date_from' => (string) ($filters['date_from'] ?? ''),
            'date_to' => (string) ($filters['date_to'] ?? ''),
            'warehouse_id' => (string) ($filters['warehouse_id'] ?? ''),
            'shop_ref' => (string) ($filters['shop_ref'] ?? ''),
            'order_ref' => (string) ($filters['order_ref'] ?? ''),
            'awb_state' => (string) ($filters['awb_state'] ?? ''),
        ], JSON_THROW_ON_ERROR));
        Cache::put('omnichannel.webhook.shipping_agents.'.$agentFp, ['JNE'], 120);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    test()->actingAs($user)
        ->get(route('omnichannel.orders.index', $query))
        ->assertOk();

    return count(DB::getQueryLog());
}

it('orders index query count stays bounded with warm dashboard caches', function () {
    Cache::flush();
    $count = omnichannelOrdersIndexQueryCount(true);
    expect($count)->toBeGreaterThan(0)->toBeLessThan(80);
    fwrite(STDERR, "\n[omnichannel orders index warm caches] query count: {$count}\n");
});

it('default siap proses orders index query count stays bounded on cold caches', function () {
    Cache::flush();
    $count = omnichannelOrdersIndexQueryCount(false, ['view' => 'orders']);
    expect($count)->toBeGreaterThan(0)->toBeLessThan(95);
    fwrite(STDERR, "\n[omnichannel orders index default siap proses cold] query count: {$count}\n");
});

it('default siap proses orders index reuses workflow badge cache on second load', function () {
    Cache::flush();
    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->actingAs($user)->get(route('omnichannel.orders.index', ['view' => 'orders']))->assertOk();
    $first = count(DB::getQueryLog());

    DB::flushQueryLog();
    test()->actingAs($user)->get(route('omnichannel.orders.index', ['view' => 'orders']))->assertOk();
    $second = count(DB::getQueryLog());

    expect($second)->toBeLessThan($first);
    expect($first)->toBeGreaterThan(0);
});

it('caches distinct shipping agents for repeated orders index loads', function () {
    Cache::flush();
    $user = User::factory()->create();
    app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');

    $inbox = app(\App\Services\Marketplace\MarketplaceWebhookInboxQuery::class);
    $request = \Illuminate\Http\Request::create('/omnichannel/orders', 'GET', ['view' => 'orders']);
    $filters = $inbox->parseFilters($request);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $first = $inbox->distinctShippingAgentOptions($filters, $user);
    $firstCount = count(DB::getQueryLog());

    DB::flushQueryLog();
    $second = $inbox->distinctShippingAgentOptions($filters, $user);
    $secondCount = count(DB::getQueryLog());

    expect($second)->toBe($first);
    expect($secondCount)->toBeLessThan($firstCount);
    expect($firstCount)->toBeGreaterThan(0);
});

it('list webhook payload hints batch load last event only not full webhook history', function () {
    if (! Schema::hasTable('marketplace_channel_orders') || ! Schema::hasTable('marketplace_webhook_events')) {
        $this->markTestSkipped('marketplace tables missing');
    }

    $shopRef = '76610113';
    $orderRef = 'HINT-LAST-EVT-'.uniqid();

    $lastEventId = null;
    for ($i = 1; $i <= 12; $i++) {
        $event = \App\Models\MarketplaceWebhookEvent::query()->create([
            'channel' => 'shopee',
            'idempotency_key' => 'hint-last-'.$orderRef.'-'.$i,
            'event_type' => '3',
            'shop_ref' => $shopRef,
            'order_ref' => $orderRef,
            'order_status' => 'PROCESSED',
            'signature_ok' => true,
            'payload' => [
                'item_list' => [
                    ['product_location_id' => ['IDZ']],
                ],
            ],
            'received_at' => now()->subMinutes(12 - $i),
        ]);
        $lastEventId = $event->id;
    }

    $order = \App\Models\MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'shop_ref' => $shopRef,
        'order_ref' => $orderRef,
        'order_status' => 'PROCESSED',
        'last_webhook_event_id' => $lastEventId,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $payloads = app(\App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist::class)
        ->webhookWarehousePayloadHintsForList(collect([$order]));

    $webhookQueries = collect(DB::getQueryLog())->filter(
        fn (array $q) => str_contains(strtolower($q['query']), 'marketplace_webhook_events'),
    );

    expect($payloads)->toHaveKey($orderRef);
    expect($webhookQueries->count())->toBeLessThanOrEqual(2);

    $sql = strtolower($webhookQueries->pluck('query')->implode(' '));
    expect($sql)->toContain('where "id" in')
        ->and($sql)->not->toContain('where "channel"');
});

it('orders list eager load excludes webhook payload column', function () {
    if (! Schema::hasTable('marketplace_channel_orders') || ! Schema::hasTable('marketplace_webhook_events')) {
        $this->markTestSkipped('marketplace tables missing');
    }

    $event = \App\Models\MarketplaceWebhookEvent::query()->create([
        'channel' => 'shopee',
        'idempotency_key' => 'eager-payload-'.uniqid(),
        'event_type' => 'test',
        'shop_ref' => '1',
        'order_ref' => 'EAGER-PAYLOAD',
        'order_status' => 'PROCESSED',
        'signature_ok' => true,
        'payload' => ['warehouse' => ['id' => 99]],
        'received_at' => now(),
    ]);

    $order = \App\Models\MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'shop_ref' => '1',
        'order_ref' => 'EAGER-PAYLOAD',
        'order_status' => 'PROCESSED',
        'last_webhook_event_id' => $event->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $loaded = \App\Models\MarketplaceChannelOrder::query()
        ->with(['lastWebhookEvent:id,channel,commerce_platform'])
        ->find($order->id);

    expect($loaded?->lastWebhookEvent)->not->toBeNull();
    expect($loaded->lastWebhookEvent->getAttributes())->not->toHaveKey('payload');
});