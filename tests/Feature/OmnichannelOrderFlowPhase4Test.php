<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderAwbDocumentState;
use App\Services\Marketplace\MarketplaceChannelOrderAwbErrorState;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceOnOrderCancelRelease;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderListingSyncSettings;
use App\Services\Marketplace\OmnichannelOnOrderPendingLineService;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
    ]);
});

it('crossChannelEnabled is false when db key unset', function () {
    $store = app(OmnichannelSettingStore::class);
    if ($store->tableExists()) {
        \App\Models\OmnichannelSetting::query()
            ->where('key', OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC)
            ->delete();
    }

    expect(app(OmnichannelOnOrderListingSyncSettings::class)->crossChannelEnabled())->toBeFalse()
        ->and(app(OmnichannelOnOrderListingSyncSettings::class)->flexiEnabled())->toBeFalse();
});

it('flexiEnabled stays off when env flexi listing sync is true but db toggle unset', function () {
    config(['marketplace.flexi.on_order_listing_sync' => true]);

    $store = app(OmnichannelSettingStore::class);
    if ($store->tableExists()) {
        \App\Models\OmnichannelSetting::query()
            ->where('key', OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC)
            ->delete();
    }

    expect(app(OmnichannelOnOrderListingSyncSettings::class)->flexiEnabled())->toBeFalse();
});

it('does not run cross channel listing sync when late pending line resolves and toggle is off', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        test()->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '0',
    );

    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'PH4-LATE-LINK-OFF';
    $shopeeItemId = 99120001;
    $shopeeModelId = 99120002;

    $item = Item::factory()->create([
        'code' => 'SKU-PH4-LATE-OFF',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'peer-tts-ph4-off',
        'shop_cipher' => 'cipher-ph4-off',
        'platform_warehouse_id' => 'w1',
    ]);

    $now = now();
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '89',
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
                'sku' => 'SKU-PH4-LATE-OFF',
                'qty' => 1,
                'shopee_item_id' => $shopeeItemId,
                'shopee_model_id' => $shopeeModelId,
            ],
        ],
    );

    expect(app(OmnichannelOnOrderListingSyncSettings::class)->crossChannelEnabled())->toBeFalse();

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')->never();
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    $item->shopee_item_id = $shopeeItemId;
    $item->shopee_model_id = $shopeeModelId;
    $item->save();

    app(OmnichannelOnOrderPendingLineService::class)->resolveForLinkedItem($item, ['shopee_item_id', 'shopee_model_id']);

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1);
});

it('does not run cross channel listing sync after cancel release when toggle is off', function () {
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '0',
    );

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'peer-cancel-ph4-off',
        'shop_cipher' => 'c',
        'platform_warehouse_id' => 'w1',
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PH4-CANCEL-REL-OFF',
        'shop_ref' => '78',
        'order_status' => 'CANCELLED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 2,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PH4-CANCEL-REL-OFF',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')->never();
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    expect(app(OmnichannelOnOrderListingSyncSettings::class)->crossChannelEnabled())->toBeFalse();

    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'PH4-CANCEL-REL-OFF',
    );
});

it('runs cross channel listing sync when late pending line resolves after item link', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        test()->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );

    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'PH4-LATE-LINK-1';
    $shopeeItemId = 99110001;
    $shopeeModelId = 99110002;

    $item = Item::factory()->create([
        'code' => 'SKU-PH4-LATE',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'peer-tts-ph4',
        'shop_cipher' => 'cipher-ph4',
        'platform_warehouse_id' => 'w1',
    ]);

    $now = now();
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '88',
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
                'sku' => 'SKU-PH4-LATE',
                'qty' => 1,
                'shopee_item_id' => $shopeeItemId,
                'shopee_model_id' => $shopeeModelId,
            ],
        ],
    );

    expect(MarketplaceOnOrderPendingLine::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(0);

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')->once()->andReturn([
        'pushed' => 1,
        'skipped' => 0,
        'errors' => [],
    ]);
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    expect(app(OmnichannelOnOrderListingSyncSettings::class)->crossChannelEnabled())->toBeTrue();

    $item->shopee_item_id = $shopeeItemId;
    $item->shopee_model_id = $shopeeModelId;
    $item->save();

    app(OmnichannelOnOrderPendingLineService::class)->resolveForLinkedItem($item, ['shopee_item_id', 'shopee_model_id']);

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1);
});

it('runs cross channel listing sync after cancel release when toggle is on', function () {
    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC,
        '1',
    );

    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'peer-cancel-ph4',
        'shop_cipher' => 'c',
        'platform_warehouse_id' => 'w1',
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PH4-CANCEL-REL',
        'shop_ref' => '77',
        'order_status' => 'CANCELLED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 2,
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PH4-CANCEL-REL',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')->once()->andReturn([
        'pushed' => 1,
        'skipped' => 0,
        'errors' => [],
    ]);
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'PH4-CANCEL-REL',
    );
});

it('persists awb_failed on prepare failure and clears when document becomes ready', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'error_status')) {
        test()->markTestSkipped('workflow columns missing');
    }

    $orderRef = 'PH4-AWB-ERR-1';
    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(MarketplaceChannelOrderAwbErrorState::class)->persistFailure(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        $orderRef,
        'Shopee menolak create_shipping_document',
    );

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order->error_status)->toBe(MarketplaceChannelOrderWorkflowStatus::ERROR_AWB_FAILED)
        ->and($order->error_message)->toContain('create_shipping_document');

    if (Schema::hasColumn('marketplace_channel_orders', 'awb_document_ready_at')) {
        app(MarketplaceChannelOrderAwbDocumentState::class)->markDocumentReady(
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            [$orderRef],
        );
    } else {
        app(MarketplaceChannelOrderAwbErrorState::class)->clearForSuccessfulAwb(
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            [$orderRef],
        );
    }

    $order = $order->fresh();
    expect($order->error_status)->toBeNull()
        ->and($order->error_message)->toBeNull();
});