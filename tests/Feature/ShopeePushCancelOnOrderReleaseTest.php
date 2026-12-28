<?php

use App\Jobs\PersistShopeePushInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Shopeesync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\ShopeeFlexiEscrowSellPoster;
use App\Services\Marketplace\ShopeeOrderStatusIngest;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use App\Services\Marketplace\ShopeeSyncInvoicePrefix;
use App\Services\Marketplace\MarketplaceWebhookStatusPresenter;

beforeEach(function () {
    config([
        'services.shopee_push.shadow_enabled' => false,
        'services.shopee_push.store_inbox' => false,
        'services.shopee_push.precreate_jubelio_queue' => false,
        'marketplace.on_order.enabled' => true,
        'marketplace.webhook.unified_storage' => true,
    ]);
});

it('releases on_order when shopee queued push delivers terminal cancel after reserve', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Test WH',
    ]);

    $shopeeItemId = 88002001;
    $shopeeModelId = 88002002;
    $item = Item::factory()->create([
        'code' => 'SKU-SHP-CANCEL',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    $orderRef = 'SHP-CANCEL-ON-ORDER';

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    WarehouseItem::query()->create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 2,
    ]);

    $payload = [
        'data' => [
            'ordersn' => $orderRef,
            'status' => 'CANCELLED',
            'item_list' => [
                [
                    'model_sku' => 'SKU-SHP-CANCEL',
                    'item_id' => $shopeeItemId,
                    'model_id' => $shopeeModelId,
                    'model_quantity_purchased' => 2,
                    'product_location_id' => ['IDZ'],
                ],
            ],
        ],
        'shop_id' => 9,
        'code' => 3,
        'timestamp' => 1_700_000_500,
    ];

    (new PersistShopeePushInboxJob($payload, true))->handle(
        app(ShopeeOrderStatusIngest::class),
        app(MarketplaceWebhookRecorder::class),
        app(MarketplaceWebhookStatusPresenter::class),
        app(ShopeePushWebhookOnOrderApplicator::class),
        app(ShopeeFlexiEscrowSellPoster::class),
        app(ShopeeSyncInvoicePrefix::class),
    );

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();

    expect($order)->not->toBeNull()
        ->and($order->order_status)->toBe('CANCELLED')
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});