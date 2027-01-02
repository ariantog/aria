<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\OmnichannelAwbStateOrderFilter;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->user = User::factory()->create(['id' => 1]);

    if (! OmnichannelAwbStateOrderFilter::columnsAvailable()) {
        $this->markTestSkipped('AWB document columns not migrated on marketplace_channel_orders');
    }
});

it('filters current orders by awb ready state', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'AWB-FILTER-READY',
        'order_status' => 'PROCESSED',
        'awb_document_requested_at' => now()->subHour(),
        'awb_document_ready_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'AWB-FILTER-PENDING',
        'order_status' => 'PROCESSED',
        'awb_document_requested_at' => now(),
        'awb_document_ready_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'awb_state' => 'ready',
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $refs = $inbox->ordersQuery($filters, $this->user)->pluck('order_ref')->all();

    expect($refs)->toContain('AWB-FILTER-READY')
        ->and($refs)->not->toContain('AWB-FILTER-PENDING');
});

it('leaves finished orders out of Belum minta AWB', function (array $columns, bool $listed) {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'AWB-FILTER-NONE',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ])->forceFill($columns)->saveQuietly();

    $query = MarketplaceChannelOrder::query();
    app(OmnichannelAwbStateOrderFilter::class)->apply($query, 'none');

    expect($query->pluck('order_ref')->all())->toBe($listed ? ['AWB-FILTER-NONE'] : []);
})->with([
    'waits to be packed' => [[], true],
    'no status yet' => [['order_status' => null], true],
    'requested' => [['awb_document_requested_at' => '2026-12-05 10:00:00'], false],
    'completed' => [['order_status' => 'COMPLETED'], false],
    'cancelled' => [['order_status' => 'CANCELLED'], false],
    'sold' => [['order_status' => 'SHIPPED', 'posted_transaction_id' => 5], false],
    'closed by hand' => [['ops_manually_finished_at' => '2026-12-05 10:00:00'], false],
]);

it('orders page shows awb state filter', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'AWB-FILTER-UI',
        'order_status' => 'PROCESSED',
        'awb_document_ready_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'date_from' => now()->subDays(7)->toDateString(),
            'date_to' => now()->toDateString(),
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-awb-state-select"', false)
        ->assertSee('Siap unduh', false);
});
