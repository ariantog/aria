<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellItemMatcher;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 365,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
    ]);
});

it('dedupes tiktok catalog sale_price line with sku-only shadow and on_order sources for one unit', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'BAG-15-PINK',
        'price' => 139000,
        'tiktok_shop_product_id' => '173631117341197671',
        'tiktok_shop_sku_id' => '173631117341197671',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '32327',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '587977736794965954';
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
        'idempotency_key' => 'dedupe-tt-webhook',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'line_items' => [[
                    'seller_sku' => 'BAG-15-PINK',
                    'quantity' => 1,
                    'sale_price' => 83030,
                    'product_id' => '173631117341197671',
                    'sku_id' => '173631117341197671',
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
                'sku' => 'BAG-15-PINK',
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
        ->and($lines[0]['amount'])->toBe(83030.0);

    $matched = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        $lines,
        '32327',
    );

    expect($matched['error'])->toBeNull()
        ->and($matched['items'])->toHaveCount(1)
        ->and($matched['items'][0]['itemId'])->toBe($item->id)
        ->and($matched['items'][0]['quantity'])->toBe(1.0)
        ->and($matched['items'][0]['price'])->toBe(83030.0);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'] ?? false)->toBeTrue();

    $invoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', $invoice)->first();
    expect($sell)->not->toBeNull();

    $details = TransactionDetail::query()->where('transaction_id', $sell->id)->where('item_id', $item->id)->get();
    expect($details)->toHaveCount(1)
        ->and((float) $details->first()->quantity)->toBe(1.0)
        ->and((float) $details->first()->price)->toBe(83030.0);

    $warehouseQty = (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');
    expect($warehouseQty)->toBe(4.0);
});

it('dedupes tiktok catalog line without seller sku using item link and sku-only pending row', function () {
    if (! Schema::hasTable('item_marketplace_links')) {
        test()->markTestSkipped('item_marketplace_links missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'LINKED-ONLY-SKU',
        'price' => 99000,
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'etalase-1',
        'tiktok_shop_product_id' => 'PROD-ETALASE',
        'tiktok_shop_sku_id' => 'SKU-ETALASE',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    $orderRef = '587977736794965955';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'etalase-1',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'etalase-1',
        'idempotency_key' => 'dedupe-tt-link-only',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'line_items' => [[
                    'quantity' => 1,
                    'sale_price' => 75000,
                    'product_id' => 'PROD-ETALASE',
                    'sku_id' => 'SKU-ETALASE',
                ]],
            ],
        ],
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => 'PROD-ETALASE',
        'tiktok_shop_sku_id' => 'SKU-ETALASE',
        'seller_sku' => 'LINKED-ONLY-SKU',
        'qty' => 1,
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(1.0)
        ->and($lines[0]['amount'])->toBe(75000.0);
});

it('dedupes shopee sp catalog row with sku-only shadow line', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'SHP-DEDUPE-SKU',
        'price' => 189000,
        'shopee_item_id' => 90001,
        'shopee_model_id' => 90002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 3,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '88001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '261224SHPDEDUPE';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '88001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 88001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'SHP-DEDUPE-SKU',
                'qty' => 1,
                'amount' => 189000,
                'shopee_item_id' => 90001,
                'shopee_model_id' => 90002,
            ]],
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [[
                    'order_sn' => $orderRef,
                    'item_list' => [[
                        'item_sku' => 'SHP-DEDUPE-SKU',
                        'model_quantity_purchased' => 1,
                        'model_discounted_price' => 158665,
                        'item_id' => 90001,
                        'model_id' => 90002,
                    ]],
                ]],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $order = MarketplaceChannelOrder::query()
        ->where('order_ref', $orderRef)
        ->first();

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['qty'])->toBe(1.0)
        ->and((float) $lines[0]['amount'])->toBe(158665.0);

    $matched = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        $lines,
        '88001',
    );

    expect($matched['error'])->toBeNull()
        ->and($matched['items'][0]['price'])->toBe(158665.0);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'] ?? false)->toBeTrue();

    $invoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', $invoice)->first();
    $details = TransactionDetail::query()->where('transaction_id', $sell->id)->where('item_id', $item->id)->get();

    expect($details)->toHaveCount(1)
        ->and((float) $details->first()->price)->toBe(158665.0);
});

it('shopee order line summary uses original price only when discounted field is absent', function () {
    $summary = app(\App\Services\Marketplace\ShopeeOrderLineSummary::class)->fromOrderRow([
        'item_list' => [[
            'model_sku' => 'SKU-ORIG-ONLY',
            'model_quantity_purchased' => 2,
            'model_original_price' => 99000,
        ]],
    ]);

    expect($summary['lines'])->toHaveCount(1)
        ->and((float) $summary['lines'][0]['amount'])->toBe(198000.0);

    $withDiscount = app(\App\Services\Marketplace\ShopeeOrderLineSummary::class)->fromOrderRow([
        'item_list' => [[
            'model_sku' => 'SKU-DISC',
            'model_quantity_purchased' => 1,
            'model_original_price' => 120000,
            'model_discounted_price' => 95000,
        ]],
    ]);

    expect((float) $withDiscount['lines'][0]['amount'])->toBe(95000.0);

    $gwpZero = app(\App\Services\Marketplace\ShopeeOrderLineSummary::class)->fromOrderRow([
        'item_list' => [[
            'model_sku' => 'GWP-FREE',
            'model_quantity_purchased' => 1,
            'model_original_price' => 5000000,
            'model_discounted_price' => 0,
        ]],
    ]);

    expect((float) $gwpZero['lines'][0]['amount'])->toBe(0.0);
});

it('posts shopee gwp line at zero unit when model_discounted_price is zero', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'GWP-GIFT-BOX',
        'price' => 5000000,
        'shopee_item_id' => 91001,
        'shopee_model_id' => 91002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '88002',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '261226GWPZERO01';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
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
                'sku' => 'GWP-GIFT-BOX',
                'qty' => 1,
                'amount' => 5000000,
                'shopee_item_id' => 91001,
                'shopee_model_id' => 91002,
            ]],
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [[
                    'order_sn' => $orderRef,
                    'item_list' => [[
                        'item_sku' => 'GWP-GIFT-BOX',
                        'model_quantity_purchased' => 1,
                        'model_original_price' => 5000000,
                        'model_discounted_price' => 0,
                        'item_id' => 91001,
                        'model_id' => 91002,
                    ]],
                ]],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);

    expect($lines)->toHaveCount(1)
        ->and((float) $lines[0]['amount'])->toBe(0.0);

    $matched = app(OmnichannelPostSellItemMatcher::class)->match(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        $lines,
        '88002',
    );

    expect($matched['error'])->toBeNull()
        ->and($matched['items'][0]['price'])->toBe(0.0)
        ->and($matched['items'][0]['subtotal'])->toBe(0.0);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($result['posted'] ?? false)->toBeTrue();

    $invoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', $invoice)->first();
    $details = TransactionDetail::query()->where('transaction_id', $sell->id)->where('item_id', $item->id)->get();

    expect($details)->toHaveCount(1)
        ->and((float) $details->first()->price)->toBe(0.0);
});

it('collapses tiktok webhook catalog and on_order reservation when seller sku differs but item link matches order ids', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'ANKLESTRAP-02-BLUE',
        'tiktok_shop_product_id' => 'ITEM-DEFAULT-PROD',
        'tiktok_shop_sku_id' => 'ITEM-DEFAULT-SKU',
    ]);

    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '32327',
        'tiktok_shop_product_id' => 'ORDER-PROD-1',
        'tiktok_shop_sku_id' => 'ORDER-SKU-1',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    $orderRef = '588012997623580251';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]));

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'ankle-dedupe-webhook',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'line_items' => [[
                    'seller_sku' => 'LEGACY-TIKTOK-CODE',
                    'quantity' => 1,
                    'sale_price' => 99000,
                    'product_id' => 'ORDER-PROD-1',
                    'sku_id' => 'ORDER-SKU-1',
                ]],
            ],
        ],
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
        ->and($lines[0]['tiktok_shop_product_id'] ?? null)->toBe('ORDER-PROD-1');
});

it('keeps two distinct tiktok catalog lines for same aria item and drops redundant sku-only shadow qty', function () {
    if (! Schema::hasTable('item_marketplace_links')) {
        test()->markTestSkipped('item_marketplace_links missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'DUAL-LISTING-SKU',
        'price' => 50000,
    ]);

    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'shop-dual',
        'tiktok_shop_product_id' => 'PROD-A',
        'tiktok_shop_sku_id' => 'SKU-A',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);
    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'shop-dual',
        'tiktok_shop_product_id' => 'PROD-B',
        'tiktok_shop_sku_id' => 'SKU-B',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    $orderRef = 'DUAL-CATALOG-ORDER';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-dual',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),

    ]));

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-dual',
        'idempotency_key' => 'dedupe-dual-catalog',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'line_items' => [
                    [
                        'seller_sku' => 'DUAL-LISTING-SKU',
                        'quantity' => 1,
                        'sale_price' => 40000,
                        'product_id' => 'PROD-A',
                        'sku_id' => 'SKU-A',
                    ],
                    [
                        'seller_sku' => 'DUAL-LISTING-SKU',
                        'quantity' => 1,
                        'sale_price' => 41000,
                        'product_id' => 'PROD-B',
                        'sku_id' => 'SKU-B',
                    ],
                ],
            ],
        ],
    ]);

    MarketplaceOrderShadow::create([
        'channel' => 'tiktok',
        'shop_id' => 0,
        'external_order_sn' => $orderRef,
        'channel_status' => 'IN_TRANSIT',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'DUAL-LISTING-SKU',
                'qty' => 2,
            ]],
        ],
        'last_event_at' => now(),
    ]);

    $lines = app(OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);

    expect($lines)->toHaveCount(2)
        ->and(collect($lines)->sum(fn ($row) => (float) $row['qty']))->toBe(2.0);

    $productSkuPairs = collect($lines)->map(fn ($row) => ($row['tiktok_shop_product_id'] ?? '').':'.($row['tiktok_shop_sku_id'] ?? ''))->sort()->values()->all();
    expect($productSkuPairs)->toEqual(['PROD-A:SKU-A', 'PROD-B:SKU-B']);
});
