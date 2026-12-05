<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderPendingLineService;
use App\Services\Marketplace\OmnichannelOnOrderReserveAfterItemLinkService;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use App\Services\Shopee\ShopeeItemLinkApplier;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        $this->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    config(['marketplace.on_order.enabled' => true]);
});

it('queues pending row when on_order reserve cannot resolve linked item', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'PEND-QUEUE-SHOPEE-1';
    $shopeeItemId = 99001001;
    $shopeeModelId = 99001002;

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => Item::factory()->create()->id,
        'quantity' => 1,
        'on_order' => 0,
    ]);

    app(ShopeePushWebhookOnOrderApplicator::class)->applyLines(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        $orderRef,
        $warehouse->id,
        [
            [
                'sku' => 'UNLINKED-SKU-PQ',
                'qty' => 3,
                'shopee_item_id' => $shopeeItemId,
                'shopee_model_id' => $shopeeModelId,
            ],
        ],
    );

    expect(MarketplaceOnOrderPendingLine::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(0)
        ->and((float) WarehouseItem::query()->sum('on_order'))->toBe(0.0);
});

it('reserves once after item link and marks pending resolved', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'PEND-RESOLVE-SHOPEE-1';
    $shopeeItemId = 99002001;
    $shopeeModelId = 99002002;

    $item = Item::factory()->create([
        'code' => 'SKU-PEND-RESOLVE',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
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

    app(ShopeePushWebhookOnOrderApplicator::class)->applyLines(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        $orderRef,
        $warehouse->id,
        [
            [
                'sku' => 'SKU-PEND-RESOLVE',
                'qty' => 2,
                'shopee_item_id' => $shopeeItemId,
                'shopee_model_id' => $shopeeModelId,
            ],
        ],
    );

    $pending = MarketplaceOnOrderPendingLine::query()->where('order_ref', $orderRef)->first();
    expect($pending)->not->toBeNull()
        ->and($pending->resolved_at)->toBeNull();

    app(ShopeeItemLinkApplier::class)->apply(
        $item,
        $shopeeItemId,
        $shopeeModelId,
        prefetchedModels: [
            ['model_id' => $shopeeModelId, 'model_sku' => 'SKU-PEND-RESOLVE'],
        ],
    );

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(2.0)
        ->and($pending->fresh()->resolved_at)->not->toBeNull()
        ->and((int) $pending->fresh()->item_id)->toBe((int) $item->id);
});

it('does not double reserve when hook-on-link already created reservation', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'PEND-NO-DOUBLE-1';
    $shopeeItemId = 99003001;
    $shopeeModelId = 99003002;

    $item = Item::factory()->create([
        'code' => 'SKU-PEND-NODBL',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 4,
    ]);
    WarehouseItem::applyOnOrderDelta($warehouse->id, $item->id, 4);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
        'seller_sku' => 'SKU-PEND-NODBL',
        'qty' => 4,
    ]);

    $resolved = app(OmnichannelOnOrderPendingLineService::class)->resolveForLinkedItem($item, [
        'shopee_item_id',
        'shopee_model_id',
    ]);

    expect($resolved)->toBe(1)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(4.0)
        ->and(MarketplaceOnOrderPendingLine::query()->where('order_ref', $orderRef)->whereNotNull('resolved_at')->count())->toBe(1);
});

it('pending queue upsert is idempotent on duplicate ingest', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $line = [
        'sku' => 'SKU-PEND-IDEM',
        'qty' => 2,
        'shopee_item_id' => 99004001,
        'shopee_model_id' => 99004002,
    ];

    $service = app(OmnichannelOnOrderPendingLineService::class);
    $service->queueUnlinkedLine(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'PEND-IDEM-1', $warehouse->id, $line);
    $service->queueUnlinkedLine(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, 'PEND-IDEM-1', $warehouse->id, $line);

    expect(MarketplaceOnOrderPendingLine::query()->where('order_ref', 'PEND-IDEM-1')->count())->toBe(1);
});

it('does not bump on_order when late link resolves pending on shipped shopee order', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'PEND-SHIPPED-SHOPEE-1';
    $shopeeItemId = 99006001;
    $shopeeModelId = 99006002;

    $item = Item::factory()->create([
        'code' => 'SKU-PEND-SHIPPED',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    $now = now();
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
        'seller_sku' => 'SKU-PEND-SHIPPED',
        'qty' => 2,
    ]);

    app(\App\Services\Shopee\ShopeeItemLinkApplier::class)->apply(
        $item,
        $shopeeItemId,
        $shopeeModelId,
        prefetchedModels: [
            ['model_id' => $shopeeModelId, 'model_sku' => 'SKU-PEND-SHIPPED'],
        ],
    );

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0)
        ->and(MarketplaceOnOrderPendingLine::query()->where('order_ref', $orderRef)->whereNotNull('resolved_at')->count())->toBe(1);
});

it('does not bump on_order when late link resolves pending on tiktok in transit order', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'PEND-INTRANSIT-TTS-1';
    $productId = 'PROD-PEND-INTRANSIT';
    $skuId = 'SKU-PEND-INTRANSIT';

    $item = Item::factory()->create([
        'code' => 'SKU-PEND-TTS-TRANSIT',
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 6,
        'on_order' => 0,
    ]);

    $now = now();
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => $productId,
        'tiktok_shop_sku_id' => $skuId,
        'seller_sku' => 'SKU-PEND-TTS-TRANSIT',
        'qty' => 2,
    ]);

    app(\App\Services\TikTokShop\TikTokShopItemLinkApplier::class)->apply(
        $item,
        $productId,
        $skuId,
    );

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0)
        ->and(MarketplaceOnOrderPendingLine::query()->where('order_ref', $orderRef)->whereNotNull('resolved_at')->count())->toBe(1);
});

it('reserve after item link service stays idempotent alongside pending resolve', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'PEND-IDEM-LINK-1';
    $shopeeItemId = 99005001;
    $shopeeModelId = 99005002;

    $item = Item::factory()->create([
        'code' => 'SKU-PEND-IDEM-LINK',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);
    WarehouseItem::applyOnOrderDelta($warehouse->id, $item->id, 1);

    app(OmnichannelOnOrderReserveAfterItemLinkService::class)->reserveForOrderRefs([$orderRef]);
    app(OmnichannelOnOrderPendingLineService::class)->resolveForLinkedItem($item, ['shopee_item_id', 'shopee_model_id']);
    app(OmnichannelOnOrderReserveAfterItemLinkService::class)->reserveForOrderRefs([$orderRef]);

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(1.0);
});