<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceCustomerResolver;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
        'marketplace.post_sell.fallback_jubelio_customer' => false,
    ]);
});

function seedNativeShopCustomerMapping(
    string $channel,
    string $shopRef,
    int $warehouseId,
    int $customerId,
    array $extra = [],
): void {
    MarketplaceWarehouseSync::query()->create(array_merge([
        'channel' => $channel,
        'commerce_platform' => '',
        'shop_ref' => $shopRef,
        'shop_cipher' => 'cipher-'.$shopRef,
        'shop_name' => 'Shop '.$shopRef,
        'platform_location_id' => '',
        'platform_warehouse_id' => 'WH-'.$shopRef,
        'platform_warehouse_name' => 'Online',
        'warehouse_id' => $warehouseId,
        'customer_id' => $customerId,
    ], $extra));
}

it('resolves tiktok channel customer from native marketplace_warehouse_syncs', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $shopeeCustomer = Addrbook::factory()->customer()->create(['name' => 'Shopee Native Customer']);
    $tiktokCustomer = Addrbook::factory()->customer()->create(['name' => 'TikTok Native Customer']);

    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '111',
        $warehouse->id,
        $shopeeCustomer->id,
    );

    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '7495540735365777507',
        $warehouse->id,
        $tiktokCustomer->id,
    );

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $shopeeCustomer->id,
        'jubelio_store_id' => 2475,
        'jubelio_store_name' => 'Shopee - CORE Store',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $shopeeCustomer->id,
        'jubelio_store_id' => 18695,
        'jubelio_store_name' => 'TIKTOK - TIKTOK',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = '587583352877844404';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $item = Item::factory()->create([
        'code' => 'TT-CUST-SKU',
        'tiktok_shop_product_id' => 'PROD-CUST',
        'tiktok_shop_sku_id' => 'SKU-CUST',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'idempotency_key' => 'tt-customer-map-'.uniqid(),
        'received_at' => now(),
        'signature_ok' => true,
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'IN_TRANSIT',
                'line_items' => [[
                    'seller_sku' => 'TT-CUST-SKU',
                    'quantity' => 1,
                    'sale_price' => 169000,
                    'product_id' => 'PROD-CUST',
                    'sku_id' => 'SKU-CUST',
                ]],
            ],
        ],
    ]);

    expect(app(OmnichannelMarketplaceCustomerResolver::class)->customerIdForOrder($order->fresh()))
        ->toBe($tiktokCustomer->id);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'])->toBeTrue();

    $transaction = Transaction::query()
        ->where('invoice', 'like', 'TT-'.$orderRef.'%')
        ->latest('id')
        ->first();

    expect($transaction)->not->toBeNull()
        ->and((int) $transaction->receiver_id)->toBe($tiktokCustomer->id)
        ->and((int) $transaction->submit_type)->toBe(Transaction::SUBMIT_TYPE_MARKETPLACE)
        ->and((int) $transaction->total)->toBe(-169000);
});

it('resolves shopee channel customer from native marketplace_warehouse_syncs', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $shopeeCustomer = Addrbook::factory()->customer()->create(['name' => 'Shopee Native Only']);

    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '918273',
        $warehouse->id,
        $shopeeCustomer->id,
    );

    $orderRef = '250606ABC123';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '918273',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    expect(app(OmnichannelMarketplaceCustomerResolver::class)->customerIdForOrder($order))
        ->toBe($shopeeCustomer->id);
});

it('resolves distinct customers for two shops sharing one aria warehouse', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customerA = Addrbook::factory()->customer()->create(['name' => 'TikTok Shop A']);
    $customerB = Addrbook::factory()->customer()->create(['name' => 'TikTok Shop B']);

    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop-a-ref',
        $warehouse->id,
        $customerA->id,
        ['platform_warehouse_id' => 'WH-A'],
    );

    seedNativeShopCustomerMapping(
        MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop-b-ref',
        $warehouse->id,
        $customerB->id,
        ['platform_warehouse_id' => 'WH-B'],
    );

    $orderA = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'order-a',
        'shop_ref' => 'shop-a-ref',
        'aria_warehouse_id' => $warehouse->id,
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $orderB = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'order-b',
        'shop_ref' => 'shop-b-ref',
        'aria_warehouse_id' => $warehouse->id,
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $resolver = app(OmnichannelMarketplaceCustomerResolver::class);

    expect($resolver->customerIdForOrder($orderA))->toBe($customerA->id)
        ->and($resolver->customerIdForOrder($orderB))->toBe($customerB->id);
});

it('uses tiktok-branded jubeliosync row for tokopedia invoice suffix lookup', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 32327,
        'jubelio_store_name' => 'TikTok Prod',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'tp-suffix-order',
        'shop_ref' => 'cipher',
        'commerce_platform' => 'TOKOPEDIA',
        'aria_warehouse_id' => $warehouse->id,
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $sync = app(OmnichannelMarketplaceCustomerResolver::class)->jubelioSyncForOrderInvoiceSuffix($order);

    expect($sync)->not->toBeNull()
        ->and((int) $sync->jubelio_store_id)->toBe(32327);
});

it('falls back to jubeliosync customer only when config flag is enabled', function () {
    config(['marketplace.post_sell.fallback_jubelio_customer' => true]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $jubelioCustomer = Addrbook::factory()->customer()->create(['name' => 'Jubelio Legacy Customer']);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $jubelioCustomer->id,
        'jubelio_store_id' => 9001,
        'jubelio_store_name' => 'TIKTOK - TIKTOK',
        'jubelio_location_id' => -1,
        'jubelio_location_name' => 'Pusat',
        'bin_id' => 0,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'fallback-order',
        'shop_ref' => 'unmapped-shop',
        'aria_warehouse_id' => $warehouse->id,
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    expect(app(OmnichannelMarketplaceCustomerResolver::class)->customerIdForOrder($order))
        ->toBe($jubelioCustomer->id);
});