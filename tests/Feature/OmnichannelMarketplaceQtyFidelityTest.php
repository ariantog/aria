<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelReturnPartialPrefillService;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 365,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok', 'tokopedia'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => false,
        'marketplace.post_return.max_age_days' => 365,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
});

it('posts one tiktok sell line for one json unit with dual item_marketplace_links reservation and shadow', function () {
    if (! Schema::hasTable('item_marketplace_links')) {
        test()->markTestSkipped('item_marketplace_links missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'TT-ONE-PC-SKU',
        'price' => 90000,
        'tiktok_shop_product_id' => 'LEGACY-PROD',
        'tiktok_shop_sku_id' => 'LEGACY-SKU',
    ]);

    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '32327',
        'tiktok_shop_product_id' => '587944-PROD-A',
        'tiktok_shop_sku_id' => '587944-SKU-A',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);
    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '32327',
        'tiktok_shop_product_id' => '587944-PROD-B',
        'tiktok_shop_sku_id' => '587944-SKU-B',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '32327',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '587944625906747136';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'ready_to_ship_cleared_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]));

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'fidelity-tt-587944',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'line_items' => [[
                    'seller_sku' => 'TT-ONE-PC-SKU',
                    'quantity' => 1,
                    'sale_price' => 82972,
                    'product_id' => '587944-PROD-A',
                    'sku_id' => '587944-SKU-A',
                ]],
            ],
        ],
    ]);

    MarketplaceOrderShadow::create([
        'channel' => 'tiktok',
        'shop_id' => 32327,
        'external_order_sn' => $orderRef,
        'channel_status' => 'IN_TRANSIT',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'TT-ONE-PC-SKU',
                'qty' => 1,
            ]],
        ],
        'last_event_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(1.0)
        ->and((float) $lines[0]['amount'])->toBe(82972.0);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);
    expect($result['posted'] ?? false)->toBeTrue();

    $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', $invoice)->first();
    expect($sell)->not->toBeNull()
        ->and((float) $sell->total)->toBe(Transaction::signedAmount(Transaction::TYPE_SELL, 82972));

    $details = TransactionDetail::query()->where('transaction_id', $sell->id)->get();
    expect($details)->toHaveCount(1)
        ->and((float) $details->first()->quantity)->toBe(1.0);
});

it('posts two units for tiktok json with two line item entries of same sku id', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'TT-TWO-PC-SKU',
        'price' => 50000,
        'tiktok_shop_product_id' => 'TWO-PROD',
        'tiktok_shop_sku_id' => 'TWO-SKU',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '32327',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = 'TT-TWO-UNIT-ORDER';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'ready_to_ship_cleared_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]));

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'fidelity-tt-two-lines',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'line_items' => [
                    [
                        'seller_sku' => 'TT-TWO-PC-SKU',
                        'quantity' => 1,
                        'sale_price' => 25000,
                        'product_id' => 'TWO-PROD',
                        'sku_id' => 'TWO-SKU',
                    ],
                    [
                        'seller_sku' => 'TT-TWO-PC-SKU',
                        'quantity' => 1,
                        'sale_price' => 25000,
                        'product_id' => 'TWO-PROD',
                        'sku_id' => 'TWO-SKU',
                    ],
                ],
            ],
        ],
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);

    expect(collect($lines)->sum(fn ($row) => (float) $row['qty']))->toBe(2.0);
});

it('posts two units for shopee json with model_quantity_purchased two', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'SHP-TWO-PC',
        'price' => 80000,
        'shopee_item_id' => 71001,
        'shopee_model_id' => 71002,
    ]);

    $orderRef = '261225SHPTWO';
    createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '88002',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]));

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 88002,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'SHP-TWO-PC',
                'qty' => 2,
            ]],
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [[
                    'order_sn' => $orderRef,
                    'item_list' => [[
                        'item_sku' => 'SHP-TWO-PC',
                        'model_quantity_purchased' => 2,
                        'model_discounted_price' => 79900,
                        'item_id' => 71001,
                        'model_id' => 71002,
                    ]],
                ]],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(2.0);
});

it('verify posts one return unit when marketplace return json reports one of two same sku sell', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'PARTIAL-SAME-SKU',
        'price' => 40000,
        'tiktok_shop_product_id' => 'RET-PROD',
        'tiktok_shop_sku_id' => 'RET-SKU',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '32327',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $returnRef = '588888888888888888';
    $sellInvoice = 'TT-'.$returnRef.'-32327';
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 80000),
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $item->id,
        'quantity' => 2,
        'price' => 40000,
        'total' => 80000,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $returnRef,
        'shop_ref' => '32327',
        'order_status' => 'CANCEL',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $sellInvoice,
        'posted_transaction_id' => $sell->id,
        'posted_at' => now()->subDays(2),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $returnRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'partial-return-json',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'return_line_items' => [[
                    'seller_sku' => 'PARTIAL-SAME-SKU',
                    'return_quantity' => 1,
                    'product_id' => 'RET-PROD',
                    'sku_id' => 'RET-SKU',
                ]],
                'line_items' => [[
                    'seller_sku' => 'PARTIAL-SAME-SKU',
                    'quantity' => 2,
                    'product_id' => 'RET-PROD',
                    'sku_id' => 'RET-SKU',
                ]],
            ],
        ],
    ]);

    MarketplaceOrderShadow::create([
        'channel' => 'tiktok',
        'shop_id' => 32327,
        'external_order_sn' => $returnRef,
        'channel_status' => 'CANCEL',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'PARTIAL-SAME-SKU',
                'qty' => 2,
                'tiktok_shop_product_id' => 'RET-PROD',
                'tiktok_shop_sku_id' => 'RET-SKU',
            ]],
        ],
        'last_event_at' => now(),
    ]);

    $result = app(OmnichannelReturnOrderPoster::class)->postOrder($order->fresh(), false);
    expect($result['posted'] ?? false)->toBeTrue();

    $returnTxn = Transaction::query()
        ->where('type', Transaction::TYPE_RETURN)
        ->where('invoice', 'RT-'.$sellInvoice)
        ->first();
    expect($returnTxn)->not->toBeNull();

    $detail = TransactionDetail::query()->where('transaction_id', $returnTxn->id)->where('item_id', $item->id)->first();
    expect($detail)->not->toBeNull()
        ->and((float) $detail->quantity)->toBe(1.0);
});

it('partial prefill uses marketplace return qty one when sell had two of same sku', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'PARTIAL-PREFILL-SKU',
        'price' => 30000,
        'tiktok_shop_product_id' => 'PREFILL-PROD',
        'tiktok_shop_sku_id' => 'PREFILL-SKU',
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '9012',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $returnRef = '588777777777777777';
    $sellInvoice = 'TT-'.$returnRef.'-9012';
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 60000),
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $item->id,
        'quantity' => 2,
        'price' => 30000,
        'total' => 60000,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $returnRef,
        'shop_ref' => '9012',
        'order_status' => 'CANCEL',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $sellInvoice,
        'posted_transaction_id' => $sell->id,
        'posted_at' => now()->subDays(2),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $returnRef,
        'shop_ref' => '9012',
        'idempotency_key' => 'partial-prefill-json',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'return_line_items' => [[
                    'seller_sku' => 'PARTIAL-PREFILL-SKU',
                    'return_quantity' => 1,
                    'product_id' => 'PREFILL-PROD',
                    'sku_id' => 'PREFILL-SKU',
                ]],
                'line_items' => [[
                    'seller_sku' => 'PARTIAL-PREFILL-SKU',
                    'quantity' => 2,
                    'product_id' => 'PREFILL-PROD',
                    'sku_id' => 'PREFILL-SKU',
                ]],
            ],
        ],
    ]);

    MarketplaceOrderShadow::create([
        'channel' => 'tiktok',
        'shop_id' => 9012,
        'external_order_sn' => $returnRef,
        'channel_status' => 'CANCEL',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'PARTIAL-PREFILL-SKU',
                'qty' => 2,
                'tiktok_shop_product_id' => 'PREFILL-PROD',
                'tiktok_shop_sku_id' => 'PREFILL-SKU',
            ]],
        ],
        'last_event_at' => now(),
    ]);

    $built = app(OmnichannelReturnPartialPrefillService::class)->build($order);
    expect($built['success'] ?? false)->toBeTrue($built['message'] ?? 'build failed');
    $prefillItems = $built['prefill']['items'] ?? [];
    expect($prefillItems)->toHaveCount(1)
        ->and((float) ($prefillItems[0]['quantity'] ?? 0))->toBe(1.0);
});
