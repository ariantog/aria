<?php

use App\Models\Jubelioorder;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\OmnichannelOrdersListStatusFilter;
use App\Services\PermissionGenerator;
use Illuminate\Http\Request;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();
});

it('returns union of rows for multi status ops buckets', function () {
    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MULTI-UNPROC',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MULTI-READY',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => $now,
        'awb_printed_at' => $now,
        'awb_scanned_at' => $now,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MULTI-SHIPPED',
        'shop_ref' => 'shop-1',
        'order_status' => 'SHIPPED',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'status' => ['unprocessed', 'ready_to_ship'],
        'date_from' => $now->copy()->subDays(30)->format('Y-m-d'),
        'date_to' => $now->format('Y-m-d'),
    ]));

    expect($filters['list_status']['mode'])->toBe('union');

    $refs = $inbox->ordersQuery($filters)->pluck('order_ref')->all();

    expect($refs)->toContain('MULTI-UNPROC', 'MULTI-READY')
        ->and($refs)->not->toContain('MULTI-SHIPPED');
});

it('renders multi status filter on orders page', function () {
    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MULTI-UI',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'status' => ['unprocessed', 'jubelio_queue'],
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-list-status-filter"', false)
        ->assertSee('data-testid="omnichannel-orders-list-status-jubelio_queue"', false);
});

it('unions posted and jubelio queue sell states', function () {
    $now = now();
    $posted = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MULTI-POSTED',
        'shop_ref' => 'shop-1',
        'order_status' => 'SHIPPED',
        'posted_transaction_id' => 99901,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
    $queued = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MULTI-JUB',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
    Jubelioorder::create([
        'jubelio_order_id' => 'multi-jub',
        'source' => 4,
        'invoice' => 'SP-MULTI-JUB',
        'type' => 'SELL',
        'order_status' => 'PROCESSED',
        'status' => 0,
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'status' => ['posted', 'jubelio_queue'],
        'ops_bucket' => 'all',
        'date_from' => $now->copy()->subDays(30)->format('Y-m-d'),
        'date_to' => $now->format('Y-m-d'),
    ]));

    $refs = $inbox->ordersQuery($filters)->pluck('order_ref')->all();

    expect($refs)->toContain('MULTI-POSTED', 'MULTI-JUB');
});

it('exposes list status options for the filter', function () {
    $values = array_column(OmnichannelOrdersListStatusFilter::filterSelectOptions(), 'value');

    expect($values)->toContain('unprocessed', 'jubelio_queue', 'native_posted');
});

it('applies multi status ops buckets when filtering by order ref', function () {
    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '587580447102895996',
        'shop_ref' => 'shop-1',
        'order_status' => 'SHIPPED',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '587580447102895997',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => $now,
        'awb_printed_at' => $now,
        'awb_scanned_at' => $now,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'order_ref' => '58758044710289599',
        'status' => ['ready_to_ship'],
    ]));

    $refs = $inbox->ordersQuery($filters)->pluck('order_ref')->all();

    expect($refs)->toBe(['587580447102895997']);
});

it('applies ops bucket tab when filtering by order ref', function () {
    $now = now();
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'OPSREF-SHIPPED-1',
        'shop_ref' => 'shop-1',
        'order_status' => 'SHIPPED',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'OPSREF-READY-1',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => $now,
        'awb_printed_at' => $now,
        'awb_scanned_at' => $now,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'order_ref' => 'OPSREF',
        'ops_bucket' => 'ready_to_ship',
    ]));

    $refs = $inbox->ordersQuery($filters)->pluck('order_ref')->all();

    expect($refs)->toBe(['OPSREF-READY-1']);
});
