<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\PermissionGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();
});

function seedOpsBucketFixtureOrders(): void
{
    $now = now();
    $rows = [
        ['channel' => 'shopee', 'order_ref' => 'OPS-UNPROC-S', 'order_status' => 'PROCESSED', 'last' => $now->copy()->subMinutes(1)],
        ['channel' => 'shopee', 'order_ref' => 'OPS-READY-S', 'order_status' => 'READY_TO_SHIP', 'last' => $now, 'awb_document_requested_at' => $now, 'awb_printed_at' => $now, 'awb_scanned_at' => $now],
        ['channel' => 'shopee', 'order_ref' => 'OPS-READY-NOAWB', 'order_status' => 'READY_TO_SHIP', 'last' => $now->copy()->subMinutes(3)],
        ['channel' => 'shopee', 'order_ref' => 'OPS-SHIP-S', 'order_status' => 'SHIPPED', 'last' => $now],
        ['channel' => 'tiktok', 'order_ref' => 'OPS-UNPROC-T', 'order_status' => 'AWAITING_SHIPMENT', 'last' => $now->copy()->subMinutes(2)],
        ['channel' => 'tiktok', 'order_ref' => 'OPS-READY-T', 'order_status' => 'AWAITING_COLLECTION', 'last' => $now, 'awb_scanned_at' => Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at') ? $now : null],
        ['channel' => 'tiktok', 'commerce_platform' => 'TOKOPEDIA', 'order_ref' => 'OPS-DONE-TK', 'order_status' => 'COMPLETED', 'last' => $now],
        ['channel' => 'shopee', 'order_ref' => 'OPS-CANCEL-S', 'order_status' => 'CANCELLED', 'last' => $now],
    ];

    foreach ($rows as $row) {
        createMarketplaceChannelOrder([
            'channel' => $row['channel'],
            'commerce_platform' => $row['commerce_platform'] ?? null,
            'order_ref' => $row['order_ref'],
            'shop_ref' => 'shop-1',
            'order_status' => $row['order_status'],
            'last_event_at' => $row['last'],
            'first_received_at' => $now->subDay(),
            'awb_document_requested_at' => $row['awb_document_requested_at'] ?? null,
            'awb_printed_at' => $row['awb_printed_at'] ?? null,
            'awb_scanned_at' => $row['awb_scanned_at'] ?? null,
        ]);
    }
}

it('defaults current orders view to siap proses when no query params', function () {
    seedOpsBucketFixtureOrders();

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', ['view' => 'orders']));
    expect($filters['ops_bucket'])->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
    expect($filters['apply_date_window'])->toBeFalse();
    expect($filters['list_status']['ops_buckets'] ?? [])->toBe([]);

    $defaultIndexFilters = $inbox->parseFilters(Request::create('/', 'GET', []));
    expect($defaultIndexFilters['view'])->toBe('orders');

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-pill-bar"', false)
        ->assertSee('data-testid="omnichannel-pill-unprocessed"', false)
        ->assertSee('OPS-UNPROC-S', false)
        ->assertSee('OPS-UNPROC-T', false)
        ->assertDontSee('OPS-SHIP-S', false)
        ->assertDontSee('OPS-DONE-TK', false)
        ->assertDontSee('OPS-READY-S', false);
});

it('shows in_transit and completed orders on semua tab only', function () {
    seedOpsBucketFixtureOrders();

    $viewer = User::factory()->create();
    $viewer->givePermissionTo(Permission::findByName('omnichannel-orders', 'web'));

    $this->actingAs($viewer)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
        ]))
        ->assertOk()
        ->assertSee('OPS-SHIP-S', false)
        ->assertSee('OPS-DONE-TK', false)
        ->assertSee('OPS-UNPROC-S', false)
        ->assertSee('OPS-UNPROC-T', false);
});

it('applies the seven day window on semua tab but not on default siap proses', function () {
    $inbox = app(MarketplaceWebhookInboxQuery::class);

    $default = $inbox->parseFilters(Request::create('/', 'GET', ['view' => 'orders']));
    expect($default['apply_date_window'])->toBeFalse()
        ->and($default['date_from'])->toBeNull();

    $all = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
    ]));
    expect($all['apply_date_window'])->toBeTrue()
        ->and($all['date_from'])->not->toBeNull();
});

it('filters current orders by ops bucket query param', function () {
    seedOpsBucketFixtureOrders();

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'ready_to_ship',
        ]))
        ->assertOk()
        ->assertSee('OPS-READY-S', false)
        ->assertSee('OPS-READY-T', false)
        ->assertDontSee('OPS-UNPROC-S', false);
});

it('sorts all bucket with unprocessed rows first', function () {
    seedOpsBucketFixtureOrders();

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'date_from' => now()->subDays(30)->format('Y-m-d'),
        'date_to' => now()->format('Y-m-d'),
    ]));

    $refs = $inbox->ordersQuery($filters)->pluck('order_ref')->all();

    $unprocessedIndex = min(
        array_search('OPS-UNPROC-S', $refs, true) ?: PHP_INT_MAX,
        array_search('OPS-UNPROC-T', $refs, true) ?: PHP_INT_MAX,
    );
    $readyIndex = array_search('OPS-READY-S', $refs, true);
    expect($unprocessedIndex)->toBeLessThan($readyIndex);
});

it('does not apply ops bucket on events view', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'EVENTS-ONLY',
        'shop_ref' => '1',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', ['view' => 'events']));

    expect($filters['ops_bucket'])->toBeNull();
});

it('exposes stat card counts per ops bucket', function () {
    seedOpsBucketFixtureOrders();

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'all',
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-pill-unprocessed"', false)
        ->assertSee('>3<', false);
});

it('filters request cancel bucket to shopee in_cancel only', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'OPS-REQ-CANCEL',
        'shop_ref' => 'shop-1',
        'order_status' => 'IN_CANCEL',
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'OPS-TERM-CANCEL',
        'shop_ref' => 'shop-1',
        'order_status' => 'CANCELLED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'request_cancel',
        ]))
        ->assertOk()
        ->assertSee('OPS-REQ-CANCEL', false)
        ->assertDontSee('OPS-TERM-CANCEL', false)
        ->assertSee('data-testid="omnichannel-pill-request_cancel"', false);
});

it('keeps in_cancel with posted sell in request cancel bucket count and list', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
        $this->markTestSkipped('posted_transaction_id column missing');
    }

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'REQ-CANCEL-ACTIVE',
        'shop_ref' => 'shop-1',
        'order_status' => 'IN_CANCEL',
        'posted_transaction_id' => 0,
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();
    $customer = \App\Models\Addrbook::factory()->customer()->create();
    $postedTxn = \App\Models\Transaction::factory()->create([
        'type' => \App\Models\Transaction::TYPE_SELL,
        'invoice' => 'SP-REQ-CANCEL-POSTED',
        'submit_type' => \App\Models\Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'REQ-CANCEL-POSTED',
        'shop_ref' => 'shop-1',
        'order_status' => 'IN_CANCEL',
        'expected_sell_invoice' => 'SP-REQ-CANCEL-POSTED',
        'posted_transaction_id' => $postedTxn->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    // The cron posts the SELL minutes after the scan, long before the courier comes: the request still
    // needs an answer, so the order stays in Request Batal.
    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    $base = \App\Models\MarketplaceChannelOrder::query();
    $counts = $ops->aggregateBucketCounts($base);
    expect($counts['request_cancel'])->toBe(2);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'request_cancel',
        ]))
        ->assertOk()
        ->assertSee('REQ-CANCEL-ACTIVE', false)
        ->assertSee('REQ-CANCEL-POSTED', false);
});

it('filters need awb print bucket to scan pending shopee rows only', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'NEED-SCAN-FILTER',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now(),
        'awb_printed_at' => now(),
        'awb_scanned_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'ONLY-SIAP-PROSES',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'need_awb_print',
        ]))
        ->assertOk()
        ->assertSee('NEED-SCAN-FILTER', false)
        ->assertDontSee('ONLY-SIAP-PROSES', false);
});

it('places shopee ready_to_ship without awb in siap proses unprocessed bucket', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'WEBHOOK-READY',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'unprocessed']))
        ->assertOk()
        ->assertSee('WEBHOOK-READY', false);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'need_awb_print']))
        ->assertOk()
        ->assertDontSee('WEBHOOK-READY', false);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'ready_to_ship']))
        ->assertOk()
        ->assertDontSee('WEBHOOK-READY', false);
});

it('places shopee ready_to_ship with awb in ready_to_ship bucket', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'AWB-READY',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'awb_scanned_at' => Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at') ? now() : null,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'ready_to_ship']))
        ->assertOk()
        ->assertSee('AWB-READY', false);
});

it('keeps shopee printed awb out of ready_to_ship until scan when scan column exists', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'PRINTED-NO-SCAN',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'awb_scanned_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'ready_to_ship']))
        ->assertOk()
        ->assertDontSee('PRINTED-NO-SCAN', false);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'need_awb_print']))
        ->assertOk()
        ->assertSee('PRINTED-NO-SCAN', false);
});

it('validates ops bucket via presenter service', function () {
    $service = app(MarketplaceChannelOrderOpsBucket::class);
    expect($service->statusesForBucket('shopee', 'unprocessed'))->toBe(['PROCESSED']);
    expect($service->statusesForBucket('tiktok', 'ready_to_ship'))->toBe(['AWAITING_COLLECTION']);
});

it('resolves stale shopee PROCESSED with awb printed away from unprocessed', function () {
    $now = now();
    $scanAt = Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at') ? $now : null;

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'STALE-PROCESSED-AWB',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'awb_document_requested_at' => $now->copy()->subHour(),
        'awb_printed_at' => $now,
        'awb_scanned_at' => $scanAt,
        'last_event_at' => $now,
        'first_received_at' => $now->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    $resolved = $ops->resolveOpsBucketCodeForOrder($order);

    expect($resolved)->not->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED)
        ->and($resolved)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
        ]))
        ->assertOk()
        ->assertDontSee('STALE-PROCESSED-AWB', false);
});

it('puts stale shopee PROCESSED with awb printed but no scan in unprocessed when scan gate exists', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'STALE-PROCESSED-NOSCAN',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'awb_document_requested_at' => $now->copy()->subHour(),
        'awb_printed_at' => $now,
        'awb_scanned_at' => null,
        'last_event_at' => $now,
        'first_received_at' => $now->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    $order = MarketplaceChannelOrder::query()->where('order_ref', 'STALE-PROCESSED-NOSCAN')->first();
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
        ]))
        ->assertOk()
        ->assertSee('STALE-PROCESSED-NOSCAN', false);
});

it('reverse-maps platform status to ops bucket for list chips', function () {
    $service = app(MarketplaceChannelOrderOpsBucket::class);
    expect($service->opsBucketForOrderStatus('shopee', null, 'PROCESSED'))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
    expect($service->opsBucketForOrderStatus('shopee', null, 'READY_TO_SHIP', false, null, false, false))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
    expect($service->opsBucketForOrderStatus('shopee', null, 'RETRY_SHIP', false, null, false, false))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
    if (Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        expect($service->opsBucketForOrderStatus('shopee', null, 'READY_TO_SHIP', true, null, false, true))
            ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
        expect($service->opsBucketForOrderStatus('shopee', null, 'READY_TO_SHIP', false, null, true, true))
            ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
        expect($service->opsBucketForOrderStatus('shopee', null, 'READY_TO_SHIP', true, null, true, true))
            ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
    } else {
        expect($service->opsBucketForOrderStatus('shopee', null, 'READY_TO_SHIP', true, null, null, true))
            ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
    }
    expect($service->opsBucketForOrderStatus('tiktok', null, 'AWAITING_SHIPMENT'))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
    if (Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        expect($service->opsBucketForOrderStatus('tiktok', 'TOKOPEDIA', 'AWAITING_COLLECTION', false, null, false, false))
            ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
        expect($service->opsBucketForOrderStatus('tiktok', 'TOKOPEDIA', 'AWAITING_COLLECTION', false, null, true, false))
            ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
        expect($service->opsBucketForOrderStatus('tiktok', null, 'AWAITING_COLLECTION', false, null, false, false))
            ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED);
    } else {
        expect($service->opsBucketForOrderStatus('tiktok', 'TOKOPEDIA', 'AWAITING_COLLECTION'))
            ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
    }
    expect($service->opsBucketForOrderStatus('shopee', null, 'UNPAID'))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPAID);
    expect($service->opsBucketForOrderStatus('shopee', null, 'SHIPPED'))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_IN_TRANSIT);
});

it('includes shopee retry_ship without awb in unprocessed aggregate count', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'RETRY-NO-AWB',
        'shop_ref' => 'shop-1',
        'order_status' => 'RETRY_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'PROC-SIAP',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    $counts = $ops->aggregateBucketCounts(MarketplaceChannelOrder::query());

    expect($counts['unprocessed'])->toBe(2)
        ->and($counts['need_awb_print'])->toBe(0);
});

it('shows perlu scan awb ops chip when shopee ready to ship awb printed but not scanned', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    $now = now();
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'CHIP-SCAN-AWB',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => $now->copy()->subHour(),
        'awb_printed_at' => $now,
        'awb_scanned_at' => null,
        'last_event_at' => $now,
        'first_received_at' => $now->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->rowOpsBucketChipLabel($order))->toBe('Perlu scan AWB');

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'order_ref' => 'CHIP-SCAN-AWB',
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-ops-chip-'.$order->id.'"', false)
        ->assertSee('Perlu scan AWB', false);
});

it('keeps tiktok awaiting collection in unprocessed until awb scan', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-COLL-NO-SCAN',
        'shop_ref' => 'shop-tt-1',
        'order_status' => 'AWAITING_COLLECTION',
        'awb_scanned_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'unprocessed']))
        ->assertOk()
        ->assertSee('TT-COLL-NO-SCAN', false);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'ready_to_ship']))
        ->assertOk()
        ->assertDontSee('TT-COLL-NO-SCAN', false);
});

it('filters need awb print bucket to tiktok awaiting collection without scan', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-NEED-SCAN',
        'shop_ref' => 'shop-tt-1',
        'order_status' => 'AWAITING_COLLECTION',
        'awb_scanned_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-AWAIT-SHIP',
        'shop_ref' => 'shop-tt-1',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'need_awb_print',
        ]))
        ->assertOk()
        ->assertSee('TT-NEED-SCAN', false)
        ->assertDontSee('TT-AWAIT-SHIP', false);
});

it('shows perlu scan awb chip for tiktok awaiting collection without scan', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-CHIP-SCAN',
        'shop_ref' => 'shop-tt-1',
        'order_status' => 'AWAITING_COLLECTION',
        'awb_scanned_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->rowOpsBucketChipLabel($order))->toBe('Perlu scan AWB');
});

it('shows siap proses ops chip when shopee ready to ship without awb printed', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    $now = now();
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'CHIP-PRINT-AWB',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => $now,
        'first_received_at' => $now->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->rowOpsBucketChipLabel($order))->toBe('Siap proses');

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'order_ref' => 'CHIP-PRINT-AWB',
        ]))
        ->assertOk()
        ->assertSee('Siap proses', false)
        ->assertDontSee('Perlu cetak AWB', false);
});

it('classifies shopee in_cancel with printed awb as request batal in stats and filters', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_printed_at')) {
        $this->markTestSkipped('awb_printed_at column missing');
    }

    $now = now();
    $refs = ['261223MG1K42NX', 'OPS-IN-CANCEL-SPACE'];
    foreach (['IN_CANCEL', 'IN CANCEL'] as $index => $status) {
        createMarketplaceChannelOrder([
            'channel' => 'shopee',
            'order_ref' => $refs[$index],
            'shop_ref' => 'shop-1',
            'order_status' => $status,
            'awb_document_requested_at' => $now,
            'awb_printed_at' => $now,
            'ops_bucket_code' => 'unprocessed',
            'posted_transaction_id' => 0,
            'last_event_at' => $now,
            'first_received_at' => $now->subDay(),
        ]);
    }

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    $scoped = MarketplaceChannelOrder::query()->whereIn('order_ref', $refs);
    $counts = $ops->aggregateBucketCounts(clone $scoped);
    expect($counts['request_cancel'])->toBe(2)
        ->and($counts['unprocessed'])->toBe(0)
        ->and($counts['ready_to_ship'])->toBe(0);

    expect($ops->opsBucketForOrderStatus('shopee', null, 'IN_CANCEL', true, 0, true, true))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL);
    expect(MarketplaceChannelOrderOpsBucket::normalizeOrderStatusKey('IN CANCEL'))->toBe('IN_CANCEL');

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'request_cancel',
        ]))
        ->assertOk()
        ->assertSee('261223MG1K42NX', false)
        ->assertSee('OPS-IN-CANCEL-SPACE', false);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => 'unprocessed',
        ]))
        ->assertOk()
        ->assertDontSee('261223MG1K42NX', false)
        ->assertDontSee('OPS-IN-CANCEL-SPACE', false);
});

it('routes shopee in_cancel before awb to request batal not siap proses', function () {
    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'IN-CANCEL-NO-AWB',
        'shop_ref' => 'shop-1',
        'order_status' => 'IN_CANCEL',
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    $scoped = MarketplaceChannelOrder::query()->where('order_ref', 'IN-CANCEL-NO-AWB');
    $scopedUnproc = clone $scoped;
    $ops->applyOpsBucketFilter($scopedUnproc, MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED, 'all', false);
    expect($scopedUnproc->count())->toBe(0);

    $scopedReq = clone $scoped;
    $ops->applyOpsBucketFilter($scopedReq, MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL, 'all', false);
    expect($scopedReq->count())->toBe(1);

    $workflow = app(\App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver::class);
    $order = MarketplaceChannelOrder::query()->where('order_ref', 'IN-CANCEL-NO-AWB')->first();
    expect($workflow->resolveWorkflowStatus($order))->toBe(
        \App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL,
    );

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'order_ref' => 'IN-CANCEL-NO-AWB',
            'ops_bucket' => 'unprocessed',
        ]))
        ->assertOk()
        ->assertSee('IN-CANCEL-NO-AWB', false)
        ->assertSee('data-testid="omnichannel-accept-buyer-cancel-', false);
});

it('moves shopee in_cancel to cancelled or back to ready_to_ship when status changes', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->markTestSkipped('awb_scanned_at column missing');
    }

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->opsBucketForOrderStatus('shopee', null, 'IN_CANCEL', true, 0, true, true))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL);
    expect($ops->opsBucketForOrderStatus('shopee', null, 'CANCELLED', true, 0, true, true))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED);
    expect($ops->opsBucketForOrderStatus('shopee', null, 'READY_TO_SHIP', true, 0, true, true))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('refreshes stored ops_bucket_code to request_cancel when shopee moves to in_cancel', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code')) {
        $this->markTestSkipped('ops_bucket_code column missing');
    }

    $now = now();
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'OPS-BUCKET-REFRESH',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => $now,
        'awb_printed_at' => $now,
        'awb_scanned_at' => $now,
        'ops_bucket_code' => 'ready_to_ship',
        'last_event_at' => $now,
        'first_received_at' => $now->subDay(),
    ]);

    $order->order_status = 'IN_CANCEL';
    $order->save();

    $fresh = $order->fresh();
    app(\App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags::class)->applyToModel($fresh);

    expect($fresh->fresh()->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_REQUEST_CANCEL);
});
