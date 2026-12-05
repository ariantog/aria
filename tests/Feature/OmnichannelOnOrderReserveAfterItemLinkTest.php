<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Artisan;
use App\Services\Shopee\ShopeeItemLinkApplier;
use App\Services\TikTokShop\TikTokShopItemLinkApplier;

beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
    ]);
});

it('reserves on_order when shopee item link is saved for eligible open order', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'LINK-RESERVE-SHOPEE-1';
    $shopeeItemId = 88001001;
    $shopeeModelId = 88001002;

    $item = Item::factory()->create([
        'code' => 'SKU-LINK-RES-SH',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    $now = now();
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'READY_TO_SHIP',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'SKU-LINK-RES-SH',
                    'qty' => 2,
                    'shopee_item_id' => $shopeeItemId,
                    'shopee_model_id' => $shopeeModelId,
                ],
            ],
        ],
        'last_event_at' => $now,
    ]);

    app(ShopeeItemLinkApplier::class)->apply(
        $item,
        $shopeeItemId,
        $shopeeModelId,
        prefetchedModels: [
            ['model_id' => $shopeeModelId, 'model_sku' => 'SKU-LINK-RES-SH'],
        ],
    );

    expect((int) $item->fresh()->shopee_item_id)->toBe($shopeeItemId)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(2.0);
});

it('is idempotent when shopee link save is retried', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'LINK-RESERVE-SHOPEE-IDEM';
    $shopeeItemId = 88002001;
    $shopeeModelId = 88002002;

    $item = Item::factory()->create([
        'code' => 'SKU-LINK-IDEM',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    $now = now();
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'line_summary' => [
            'lines' => [[
                'sku' => 'SKU-LINK-IDEM',
                'qty' => 1,
                'shopee_item_id' => $shopeeItemId,
                'shopee_model_id' => $shopeeModelId,
            ]],
        ],
        'last_event_at' => $now,
    ]);

    $applier = app(ShopeeItemLinkApplier::class);
    $models = [['model_id' => $shopeeModelId, 'model_sku' => 'SKU-LINK-IDEM']];
    $applier->apply($item, $shopeeItemId, $shopeeModelId, prefetchedModels: $models);
    $applier->apply($item->fresh(), $shopeeItemId, $shopeeModelId, prefetchedModels: $models);

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(1.0);
});

it('reserves on_order when tiktok item link is saved', function () {
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_24_120000_add_tiktok_shop_item_link_columns_to_items.php']);
    if (! Schema::hasTable('marketplace_webhook_events')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'LINK-RESERVE-TTS-1';
    $productId = 'PROD-AUTO-RES-LINK';
    $skuId = 'SKU-AUTO-RES-LINK';

    $item = Item::factory()->create([
        'code' => 'TT-AUTO-RESERVE',
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $now = now();
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'external_order_sn' => $orderRef,
        'line_summary' => [
            'lines' => [[
                'sku' => '',
                'qty' => 3,
                'tiktok_shop_product_id' => $productId,
                'tiktok_shop_sku_id' => $skuId,
            ]],
        ],
        'last_event_at' => $now,
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-1',
        'idempotency_key' => 'tt-link-reserve-lines',
        'received_at' => $now,
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'AWAITING_SHIPMENT',
                'line_items' => [[
                    'seller_sku' => '',
                    'quantity' => 3,
                    'product_id' => $productId,
                    'sku_id' => $skuId,
                ]],
            ],
        ],
    ]);

    app(TikTokShopItemLinkApplier::class)->apply($item, $productId, $skuId);

    expect($item->fresh()->tiktok_shop_product_id)->toBe($productId)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(3.0);
});

it('does not reserve when order is already posted', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'LINK-RESERVE-POSTED';
    $shopeeItemId = 88003001;
    $shopeeModelId = 88003002;

    $item = Item::factory()->create([
        'code' => 'SKU-POSTED-SKIP',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    $now = now();
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 999001,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'line_summary' => [
            'lines' => [[
                'sku' => 'SKU-POSTED-SKIP',
                'qty' => 1,
                'shopee_item_id' => $shopeeItemId,
                'shopee_model_id' => $shopeeModelId,
            ]],
        ],
        'last_event_at' => $now,
    ]);

    app(ShopeeItemLinkApplier::class)->apply(
        $item,
        $shopeeItemId,
        $shopeeModelId,
        prefetchedModels: [['model_id' => $shopeeModelId, 'model_sku' => 'SKU-POSTED-SKIP']],
    );

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});