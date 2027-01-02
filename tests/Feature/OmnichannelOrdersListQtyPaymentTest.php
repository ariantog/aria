<?php

use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderListTotalsPersist;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
});

it('shows qty and payment under the order number on the orders list', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'order_line_qty_total')
        || ! Schema::hasColumn('marketplace_channel_orders', 'order_payment_received')) {
        test()->markTestSkipped('List qty/payment columns not migrated.');
    }

    $viewer = User::factory()->create();
    $viewer->givePermissionTo(Permission::findByName('omnichannel-orders', 'web'));

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LIST-QTY-PAY-1',
        'shop_ref' => '1',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'order_line_qty_total' => 5,
        'order_payment_received' => 128750,
    ]);

    $this->actingAs($viewer)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
            'order_ref' => 'LIST-QTY-PAY-1',
        ]))
        ->assertOk()
        // Not columns of their own any more: both sit under the order number, and only when the order has them.
        ->assertDontSee('data-testid="omnichannel-orders-qty-header"', false)
        ->assertSee('data-testid="omnichannel-order-line-qty-', false)
        ->assertSee('data-testid="omnichannel-order-payment-received-', false)
        ->assertSee('LIST-QTY-PAY-1', false)
        ->assertSee('5 barang', false)
        ->assertSee('Rp 128,750', false);
});

it('persists qty and buyer total from shopee detail row during enrich path', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'order_line_qty_total')) {
        test()->markTestSkipped('List qty/payment columns not migrated.');
    }

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'LIST-PERSIST-S',
        'shop_ref' => '1',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $orderRow = [
        'total_amount' => 99000,
        'item_list' => [
            [
                'item_sku' => 'SKU-A',
                'model_quantity_purchased' => 2,
                'model_discounted_price' => 15000,
            ],
            [
                'item_sku' => 'SKU-B',
                'model_quantity_purchased' => 3,
                'model_discounted_price' => 20000,
            ],
        ],
    ];

    app(MarketplaceChannelOrderListTotalsPersist::class)->persistFromShopeeOrderRow($order, $orderRow);

    $order->refresh();
    expect((int) $order->order_line_qty_total)->toBe(5);
    expect((float) $order->order_payment_received)->toBe(99000.0);
});
