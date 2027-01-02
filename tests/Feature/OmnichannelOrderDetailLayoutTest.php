<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use Spatie\Permission\Models\Permission;

it('renders full channel order page for browser GET on omnichannel orders show', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LAYOUT-FULL-PAGE-1',
        'shop_ref' => '100',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => 'LAYOUT-FULL-PAGE-1']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-channel-order-show-page"', false)
        ->assertSee('data-testid="omnichannel-order-detail"', false)
        ->assertSee('data-testid="omnichannel-order-detail-update"', false);
});

it('renders full tiktok channel order page with detail controls', function () {
    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'LAYOUT-TIKTOK-FULL',
        'shop_ref' => '200',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->get(route('omnichannel.tiktok.show', 'LAYOUT-TIKTOK-FULL'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-channel-order-show-page"', false)
        ->assertSee('Ambil data terbaru', false);
});

it('returns order detail fragment for ajax GET on omnichannel orders show', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LAYOUT-AJAX-FRAG-1',
        'shop_ref' => '101',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $admin = User::factory()->create();

    $html = $this->actingAs($admin)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => 'LAYOUT-AJAX-FRAG-1']))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="omnichannel-order-detail"')
        ->and($html)->not->toContain('data-testid="omnichannel-channel-order-show-page"');
});

it('links mapped warehouse and matched SKU on shopee order detail', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Detail Link']);
    $item = Item::factory()->create(['code' => 'DETAIL-LINK-SKU']);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'DETAIL-LINK-SHOPEE',
        'shop_ref' => '100',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 100,
        'external_order_sn' => 'DETAIL-LINK-SHOPEE',
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                ['sku' => 'DETAIL-LINK-SKU', 'qty' => 1],
            ],
        ],
        'last_event_at' => now(),
    ]);

    Permission::findOrCreate('omnichannel-orders', 'web');
    $admin = User::factory()->create();
    $admin->givePermissionTo('omnichannel-orders');

    $html = $this->actingAs($admin)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => 'DETAIL-LINK-SHOPEE']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-warehouse-link"', false)
        ->assertSee('data-testid="omnichannel-order-line-item-link"', false)
        ->getContent();

    expect($html)->toContain(e($warehouse->transactionsUrl()))
        ->and($html)->toContain(e($item->showUrl()));
});
