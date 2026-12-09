<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Illuminate\Support\Facades\Schema;
use function Pest\Laravel\actingAs;

beforeEach(function () {
    if (! Schema::hasTable('marketplace_on_order_reservations')) {
        $this->markTestSkipped('marketplace_on_order_reservations missing');
    }
});

it('blocks guests from on-order items page', function () {
    $this->get(route('omnichannel.on-order-items.index'))
        ->assertRedirect();
});

it('blocks users without omnichannel orders access', function () {
    $user = User::factory()->create(['id' => 50]);

    actingAs($user)
        ->get(route('omnichannel.on-order-items.index'))
        ->assertForbidden();
});

it('renders on-order items for omnichannel orders permission', function () {
    $user = User::factory()->create(['id' => 1]);

    actingAs($user)
        ->get(route('omnichannel.on-order-items.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-on-order-items-page"', false);
});

it('filters on-order items by order ref and sku', function () {
    $user = User::factory()->create(['id' => 1]);
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH On Order Test']);
    $itemA = Item::factory()->create(['code' => 'ONORD-FILTER-A', 'name' => 'Alpha Tee']);
    $itemB = Item::factory()->create(['code' => 'ONORD-FILTER-B', 'name' => 'Beta Tee']);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-MATCH-001',
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemA->id,
        'qty' => 2,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-OTHER-999',
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemB->id,
        'qty' => 5,
    ]);

    if (Schema::hasTable('marketplace_channel_orders')) {
        createMarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => 'ORD-MATCH-001',
            'shop_ref' => '1001',
            'order_status' => 'READY_TO_SHIP',
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => now(),
            'first_received_at' => now(),
        ]);
    }

    actingAs($user)
        ->get(route('omnichannel.on-order-items.index', [
            'order_ref' => 'MATCH-001',
            'sku' => 'ONORD-FILTER-A',
        ]))
        ->assertOk()
        ->assertSee('ORD-MATCH-001')
        ->assertSee('ONORD-FILTER-A')
        ->assertDontSee('ONORD-FILTER-B');
});