<?php

use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->user = User::factory()->create(['id' => 1]);

    if (! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('Run migration 2026_12_01_120000_add_shipping_agent_to_marketplace_channel_orders');
    }
});

it('filters current orders by shipping_agent', function () {
    $jne = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KURIR-JNE-1',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'JNE',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KURIR-JNT-1',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'JNT',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'shipping_agent' => 'JNE',
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $refs = $inbox->ordersQuery($filters, $this->user)->pluck('order_ref')->all();

    expect($refs)->toContain('KURIR-JNE-1')
        ->and($refs)->not->toContain('KURIR-JNT-1');
});

it('orders page shows shipping agent filter and row badge', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KURIR-UI-1',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'SPX',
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
        ->assertSee('data-testid="omnichannel-orders-shipping-agent-select"', false)
        ->assertSee('data-testid="omnichannel-order-shipping-agent-', false)
        ->assertSee('SPX', false);
});

it('persists shipping agent from shopee warehouse payload', function () {
    $resolver = app(\App\Services\Marketplace\MarketplaceShippingAgentResolver::class);
    $persist = app(\App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist::class);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KURIR-PERSIST-1',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $persist->applyResolvedFields($order, [
        'shipping_carrier' => 'Ninja Van',
        'item_list' => [],
    ], save: true);

    expect($order->fresh()->shipping_agent)->toBe('Ninja Van')
        ->and($resolver->normalizeForFilter('ninja van'))->toBe('Ninja Van');
});