<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.refresh_shopee_warehouse_before_post' => true,
        'marketplace.post_sell.refresh_shopee_warehouse_api_on_post' => false,
        'marketplace.on_order.enabled' => true,
    ]);
});

it('posts shopee native sell from citos pickup when channel order still mapped to wtc', function () {
    $shopRef = '76610113';
    $orderRef = '261208C07RABCH';

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $customer = Addrbook::factory()->customer()->create();

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00UUL4Z',
        'platform_warehouse_name' => 'Online - WTC',
        'warehouse_id' => $wtc->id,
        'customer_id' => $customer->id,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00XPBYZ',
        'platform_warehouse_name' => 'Store - CITOS',
        'warehouse_id' => $citos->id,
        'customer_id' => $customer->id,
    ]);

    $item = Item::factory()->create([
        'code' => 'PICKUP-SKU-1',
        'price' => 100000,
        'shopee_item_id' => 880208,
        'shopee_model_id' => 990208,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $wtc->id,
        'item_id' => $item->id,
        'quantity' => 0,
        'on_order' => 1,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $citos->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $wtc->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'SHIPPED',
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $wtc->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),

    ]));

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'PICKUP-SKU-1',
                    'qty' => 1,
                    'amount' => 100000,
                    'shopee_item_id' => (int) $item->shopee_item_id,
                    'shopee_model_id' => (int) $item->shopee_model_id,
                ],
            ],
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_status' => 'SHIPPED',
                        'item_list' => [
                            [
                                'item_id' => (int) $item->shopee_item_id,
                                'model_id' => (int) $item->shopee_model_id,
                                'model_sku' => 'PICKUP-SKU-1',
                                'model_quantity_purchased' => 1,
                                'model_discounted_price' => 100000,
                                'product_location_id' => ['ID00XPBYZ'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => now(),
        'updated_at' => now(),
    ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue();

    $order->refresh();
    expect((int) $order->aria_warehouse_id)->toBe($citos->id)
        ->and((int) $order->posted_transaction_id)->toBeGreaterThan(0);

    $txn = Transaction::find($order->posted_transaction_id);
    expect((int) $txn->sender_id)->toBe($citos->id);

    $citosStock = WarehouseItem::query()
        ->where('warehouse_id', $citos->id)
        ->where('item_id', $item->id)
        ->first();
    expect((float) $citosStock->quantity)->toBe(4.0);

    $wtcOnOrder = WarehouseItem::query()
        ->where('warehouse_id', $wtc->id)
        ->where('item_id', $item->id)
        ->first();
    expect((float) $wtcOnOrder->on_order)->toBe(0.0);

    expect(MarketplaceOnOrderReservation::query()
        ->where('order_ref', $orderRef)
        ->where('warehouse_id', $wtc->id)
        ->exists())->toBeFalse();
});

it('does not post from stale wtc when citos shadow stock is missing before refresh', function () {
    $shopRef = '76610113';
    $orderRef = '261208STALE01';

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $customer = Addrbook::factory()->customer()->create();

    foreach (['ID00UUL4Z' => $wtc, 'ID00XPBYZ' => $citos] as $loc => $wh) {
        MarketplaceWarehouseSync::query()->create([
            'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
            'shop_ref' => $shopRef,
            'platform_location_id' => $loc,
            'platform_warehouse_id' => '0',
            'warehouse_id' => $wh->id,
            'customer_id' => $customer->id,
        ]);
    }

    $item = Item::factory()->create([
        'code' => 'PICKUP-SKU-2',
        'shopee_item_id' => 880209,
        'shopee_model_id' => 990209,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $wtc->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $wtc->id,
        'platform_location_id' => 'ID00UUL4Z',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),

    ]));

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'PICKUP-SKU-2',
                    'qty' => 1,
                    'shopee_item_id' => (int) $item->shopee_item_id,
                    'shopee_model_id' => (int) $item->shopee_model_id,
                ],
            ],
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'item_list' => [
                            [
                                'model_sku' => 'PICKUP-SKU-2',
                                'model_quantity_purchased' => 1,
                                'product_location_id' => ['ID00XPBYZ'],
                                'item_id' => (int) $item->shopee_item_id,
                                'model_id' => (int) $item->shopee_model_id,
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'updated_at' => now(),
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order, false);

    expect($result['posted'])->toBeFalse()
        ->and($result['error'])->toContain('Stok tidak cukup');
});
