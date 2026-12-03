<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOrderStockPostPresenter;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
});

function stockPanelUser(): User
{
    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    return $user;
}

function seedStockPanelFixture(array $orderOverrides = []): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'STOCK-PANEL-SKU',
        'price' => 40000,
        'tiktok_shop_product_id' => 'PROD-SP-1',
        'tiktok_shop_sku_id' => 'SKU-SP-1',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 3,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = $orderOverrides['order_ref'] ?? 'STOCK-PANEL-1';
    $order = createMarketplaceChannelOrder(array_merge([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ], $orderOverrides));

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    return compact('warehouse', 'customer', 'item', 'order');
}

it('renders stock and post panel with reservation row', function () {
    ['item' => $item, 'order' => $order] = seedStockPanelFixture(['order_ref' => 'STOCK-PANEL-RENDER']);

    $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.tiktok.show', $order->order_ref))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-stock-post-panel"', false)
        ->assertSee('STOCK-PANEL-SKU', false)
        ->assertSee('data-testid="omnichannel-order-stock-post-table"', false)
        ->assertSee('Sesuaikan on_order', false);
});

it('adjusts on_order via maintainer form using target value', function () {
    ['warehouse' => $warehouse, 'item' => $item, 'order' => $order] = seedStockPanelFixture(['order_ref' => 'STOCK-PANEL-ADJ']);

    $this->actingAs(stockPanelUser())
        ->post(route('omnichannel.orders.adjust-on-order', [
            'channel' => 'tiktok',
            'orderRef' => $order->order_ref,
        ]), [
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'adjust_mode' => 'target',
            'target_on_order' => 1,
            'note' => 'test orphan fix',
        ])
        ->assertRedirect(route('omnichannel.tiktok.show', $order->order_ref));

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(1.0);
});

it('shows persisted post_sell_block_reason on panel when set', function () {
    ['order' => $order] = seedStockPanelFixture([
        'order_ref' => 'STOCK-PANEL-BLOCK',
    ]);

    $order->forceFill(['post_sell_block_reason' => 'Stok tidak cukup: DEMO-SKU'])->saveQuietly();
    expect($order->fresh()->post_sell_block_reason)->toBe('Stok tidak cukup: DEMO-SKU');

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');
    expect($presented['show'])->toBeTrue()
        ->and($presented['post_sell_block_reason'])->toBe('Stok tidak cukup: DEMO-SKU');
});