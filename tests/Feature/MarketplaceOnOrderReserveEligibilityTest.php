<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Shopeesync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceOnOrderReserveEligibility;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use App\Services\Shopee\ShopeePushSignatureVerifier;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
});

it('eligibility allows cod unpaid and blocks plain unpaid', function () {
    $eligibility = app(MarketplaceOnOrderReserveEligibility::class);

    $plain = new MarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'UNPAID-PLAIN',
        'order_status' => 'UNPAID',
    ]);

    $cod = new MarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'UNPAID-COD',
        'order_status' => 'UNPAID',
    ]);

    expect($eligibility->shouldReserve($plain))->toBeFalse()
        ->and($eligibility->shouldReserve($cod, ['data' => ['status' => 'UNPAID', 'cod' => true]]))->toBeTrue();
});

it('eligibility reserves shopee ready to ship before awb printed', function () {
    $eligibility = app(MarketplaceOnOrderReserveEligibility::class);

    $order = new MarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RTS-NO-AWB',
        'order_status' => 'READY_TO_SHIP',
        'awb_printed_at' => null,
    ]);

    expect($eligibility->shouldReserve($order))->toBeTrue();
});

it('eligibility blocks new reserve after awb printed', function () {
    $eligibility = app(MarketplaceOnOrderReserveEligibility::class);

    $order = new MarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RTS-AWB',
        'order_status' => 'READY_TO_SHIP',
        'awb_printed_at' => now(),
    ]);

    expect($eligibility->shouldReserve($order))->toBeFalse();
});

it('does not reserve non-cod unpaid shopee push', function () {
    config([
        'services.shopee_push.partner_key' => 'test-partner-key',
        'services.shopee_push.verify_signature' => true,
        'services.shopee_push.shadow_enabled' => false,
        'services.shopee_push.store_inbox' => false,
    ]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Test WH',
    ]);

    $item = Item::factory()->create(['code' => 'SKU-NO-UNPAID']);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'data' => [
            'ordersn' => 'NONCOD-UNPAID',
            'status' => 'UNPAID',
            'item_list' => [
                ['model_sku' => 'SKU-NO-UNPAID', 'model_quantity_purchased' => 1, 'product_location_id' => ['IDZ']],
            ],
        ],
        'shop_id' => 9,
        'code' => 3,
        'timestamp' => 1,
    ], JSON_THROW_ON_ERROR);

    $authorization = app(ShopeePushSignatureVerifier::class)->sign(url(route('shopee.push', [], false)), $body);

    $this->call('POST', route('shopee.push'), [], [], [], [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(0);
});

it('does not add reservation after awb printed on processed push', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'SKU-AWB-DONE']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'AWB-DONE-1',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(
        null,
        'AWB-DONE-1',
        'PROCESSED',
        [
            'item_list' => [
                ['model_sku' => 'SKU-AWB-DONE', 'model_quantity_purchased' => 2],
            ],
        ],
        null,
        $warehouse->id,
    );

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('reserves ready to ship shopee push when awb not printed', function () {
    config([
        'services.shopee_push.partner_key' => 'test-partner-key',
        'services.shopee_push.verify_signature' => true,
        'services.shopee_push.shadow_enabled' => false,
        'services.shopee_push.store_inbox' => false,
    ]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Test WH',
    ]);

    $shopeeItemId = 77070001;
    $shopeeModelId = 77070002;
    $item = Item::factory()->create([
        'code' => 'SKU-RTS',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    $body = json_encode([
        'data' => [
            'ordersn' => 'RTS-PUSH-1',
            'status' => 'READY_TO_SHIP',
            'item_list' => [
                [
                    'model_sku' => 'SKU-RTS',
                    'item_id' => $shopeeItemId,
                    'model_id' => $shopeeModelId,
                    'model_quantity_purchased' => 1,
                    'product_location_id' => ['IDZ'],
                ],
            ],
        ],
        'shop_id' => 9,
        'code' => 3,
        'timestamp' => 1,
    ], JSON_THROW_ON_ERROR);

    $authorization = app(ShopeePushSignatureVerifier::class)->sign(url(route('shopee.push', [], false)), $body);

    $this->call('POST', route('shopee.push'), [], [], [], [
        'HTTP_AUTHORIZATION' => $authorization,
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(1.0)
        ->and(MarketplaceOnOrderReservation::count())->toBe(1);
});