<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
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
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
    ]);
});

it('posts tiktok sell with header total_amount when line sale prices sum higher', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'TT-AMT-SKU',
        'tiktok_shop_product_id' => 'PROD-AMT',
        'tiktok_shop_sku_id' => 'SKU-AMT',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 18695,
        'jubelio_store_name' => 'TIKTOK - TIKTOK',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '7495540735365777507',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '587583352877844404';

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'idempotency_key' => 'tt-platform-total',
        'received_at' => now(),
        'signature_ok' => true,
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'IN_TRANSIT',
                'total_amount' => '129000',
                'line_items' => [
                    [
                        'seller_sku' => 'TT-AMT-SKU',
                        'quantity' => 1,
                        'sale_price' => '169000',
                        'product_id' => 'PROD-AMT',
                        'sku_id' => 'SKU-AMT',
                    ],
                ],
            ],
        ],
    ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue();

    $transaction = Transaction::query()
        ->where('invoice', 'like', 'TT-'.$orderRef.'%')
        ->latest('id')
        ->first();

    expect($transaction)->not->toBeNull()
        ->and(abs((int) $transaction->total))->toBe(129000)
        ->and((float) $transaction->adjustment)->toBe(-40000.0)
        ->and((int) $transaction->submit_type)->toBe(Transaction::SUBMIT_TYPE_MARKETPLACE);
});

it('posts tiktok sell using payment.total_amount when line prices are zero', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'TT-PAY-TOTAL-SKU',
        'price' => 0,
        'tiktok_shop_product_id' => 'PROD-PAY',
        'tiktok_shop_sku_id' => 'SKU-PAY',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 18695,
        'jubelio_store_name' => 'TIKTOK - TIKTOK',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '7495540735365777507',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '587674726805308867';

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'idempotency_key' => 'tt-payment-total',
        'received_at' => now(),
        'signature_ok' => true,
        'payload' => [
            'code' => 0,
            'data' => [
                'orders' => [[
                    'id' => $orderRef,
                    'order_status' => 'IN_TRANSIT',
                    'payment' => [
                        'currency' => 'IDR',
                        'total_amount' => '63580',
                    ],
                    'line_items' => [[
                        'seller_sku' => 'TT-PAY-TOTAL-SKU',
                        'quantity' => 1,
                        'product_id' => 'PROD-PAY',
                        'sku_id' => 'SKU-PAY',
                    ]],
                ]],
            ],
        ],
    ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue();

    $transaction = Transaction::query()
        ->where('invoice', 'like', 'TT-'.$orderRef.'%')
        ->latest('id')
        ->first();

    expect($transaction)->not->toBeNull()
        ->and((int) $transaction->total)->toBe(-63580)
        ->and((float) $transaction->adjustment)->toBe(63580.0);
});

it('posts shopee sell with header total_amount when line amounts sum higher', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'SP-AMT-SKU',
        'price' => 50000,
        'shopee_item_id' => 88002,
        'shopee_model_id' => 99002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '241128TOTAL';

    MarketplaceOrderShadow::query()->updateOrCreate(
        [
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $orderRef,
        ],
        [
            'shop_id' => 9001,
            'channel_status' => 'SHIPPED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => 'SP-AMT-SKU',
                        'qty' => 2,
                        'amount' => 169000,
                        'shopee_item_id' => (int) $item->shopee_item_id,
                        'shopee_model_id' => (int) $item->shopee_model_id,
                    ],
                ],
                'line_count' => 1,
                'total_amount' => 129000,
            ],
            'last_event_at' => now(),
        ],
    );

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),

    ]));

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue();

    $transaction = Transaction::query()->where('invoice', 'SP-'.$orderRef)->first();

    expect($transaction)->not->toBeNull()
        ->and(abs((int) $transaction->total))->toBe(129000)
        ->and((float) $transaction->adjustment)->toBe(-40000.0);
});
