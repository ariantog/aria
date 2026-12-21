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
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KURIR-JNE-1',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'JNE Reguler',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'KURIR-JNT-1',
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_agent' => 'JNE Reguler',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'KURIR-JNT-2',
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_agent' => 'JNT Reguler',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'shipping_agent' => 'JNE Reguler',
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $refs = $inbox->ordersQuery($filters, $this->user)->pluck('order_ref')->all();

    expect($refs)->toContain('KURIR-JNE-1', 'KURIR-JNT-1')
        ->and($refs)->not->toContain('KURIR-JNT-2');
});

it('filters by canonical J&T Reguler including legacy JNT Reguler rows', function () {
    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'KURIR-JNT-Legacy',
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_agent' => 'JNT Reguler',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KURIR-JNT-Other',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'JNE Express',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'shipping_agent' => 'J&T Reguler',
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $refs = $inbox->ordersQuery($filters, $this->user)->pluck('order_ref')->all();

    expect($refs)->toContain('KURIR-JNT-Legacy')
        ->and($refs)->not->toContain('KURIR-JNT-Other');
});

it('filters by canonical JNE Express including typo JNE Expres rows', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KURIR-JNE-TYPO',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'JNE Expres',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'shipping_agent' => 'JNE Express',
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $refs = $inbox->ordersQuery($filters, $this->user)->pluck('order_ref')->all();

    expect($refs)->toContain('KURIR-JNE-TYPO');
});

it('filters by canonical SiCepat Reg including Sicepat Reg rows', function () {
    createMarketplaceChannelOrder([
        'channel' => 'tokopedia',
        'order_ref' => 'KURIR-SICEPAT-REG-A',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'SiCepat Reg',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tokopedia',
        'order_ref' => 'KURIR-SICEPAT-REG-B',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'Sicepat Reg',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'shipping_agent' => 'SiCepat Reg',
        'date_from' => now()->subDays(14)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $refs = $inbox->ordersQuery($filters, $this->user)->pluck('order_ref')->all();

    expect($refs)->toContain('KURIR-SICEPAT-REG-A', 'KURIR-SICEPAT-REG-B');
});

it('shows full kurir catalog even when no orders match the date window', function () {
    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'date_from' => now()->subDays(7)->toDateString(),
            'date_to' => now()->toDateString(),
        ]))
        ->assertOk()
        ->assertSee('>JNE Reguler</option>', false)
        ->assertSee('>SPX Instant / Sameday</option>', false)
        ->assertSee('>J&amp;T Cargo</option>', false)
        ->assertDontSee('>Reguler</option>', false)
        ->assertDontSee('>JNE</option>', false)
        ->assertDontSee('>Instant</option>', false);
});

it('shows distinct composite shipping agents in kurir dropdown', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'KURIR-DD-1',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'J&T Express',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'KURIR-DD-2',
        'order_status' => 'IN_TRANSIT',
        'shipping_agent' => 'SiCepat Ekonomis',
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
        ->assertSee('J&amp;T Express', false)
        ->assertSee('SiCepat Ekonomis', false)
        ->assertDontSee('>Reguler</option>', false);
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