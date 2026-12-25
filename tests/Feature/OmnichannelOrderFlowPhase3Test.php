<?php

use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderDataCompleteness;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowResolver;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderCrossChannelListingSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.webhook.unified_storage' => true,
        'marketplace.on_order.enabled' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => true,
    ]);
});

it('skips cron enrich for push-complete channel orders', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $orderRef = 'CRON-SKIP-COMPLETE-P3';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '90001',
        'platform_warehouse_id' => 'WH-1',
        'platform_location_id' => 'LOC',
        'platform_warehouse_name' => 'Online',
        'warehouse_id' => $warehouse->id,
        'customer_id' => Addrbook::factory()->customer()->create()->id,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '90001',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'shipping_agent' => 'JNE',
        'detail_enriched_at' => now(),
        'commerce_platform' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $completeness = app(MarketplaceChannelOrderDataCompleteness::class);
    $incompleteQuery = $completeness->incompleteOrdersQuery(
        MarketplaceChannelOrder::query()->where('order_ref', $orderRef),
    );
    $incompleteCount = $incompleteQuery->count();
    expect($incompleteCount)->toBe(0);

    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);
    Artisan::call('omnichannel:enrich-channel-orders', ['--limit' => 10, '--dispatch' => true]);
    Bus::assertNotDispatched(EnrichMarketplaceChannelOrderJob::class);
});

it('does not fail shopee webhook ingest under sync queue when enrich job runs', function () {
    config(['queue.default' => 'sync']);
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    $recorder = app(MarketplaceWebhookRecorder::class);
    $recorder->recordShopee(
        ['data' => ['ordersn' => 'SHOPEE-SYNC-ENRICH-P3', 'order_status' => 'UNPAID']],
        true,
        76610113,
        3,
        'SHOPEE-SYNC-ENRICH-P3',
        'UNPAID',
    );

    expect(MarketplaceChannelOrder::query()->where('order_ref', 'SHOPEE-SYNC-ENRICH-P3')->exists())->toBeTrue();
    Bus::assertDispatched(EnrichMarketplaceChannelOrderJob::class);
});

it('flags multi-item unlinked line with error_status while reserving linked sku', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        test()->markTestSkipped('workflow_status missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $linked = Item::factory()->create([
        'code' => 'P3-MULTI-LINKED',
        'shopee_item_id' => 8803001,
        'shopee_model_id' => 8803002,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $linked->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $orderRef = 'SHOPEE-MULTI-UNLINKED-P3';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 76610113,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'P3-MULTI-LINKED',
                    'qty' => 1,
                    'shopee_item_id' => 8803001,
                    'shopee_model_id' => 8803002,
                ],
                [
                    'sku' => 'P3-MISSING-SKU',
                    'qty' => 2,
                    'shopee_item_id' => 8803999,
                    'shopee_model_id' => 8803998,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    app(\App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator::class)->applyLines(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        $orderRef,
        $warehouse->id,
        [
            ['sku' => 'P3-MULTI-LINKED', 'qty' => 1, 'shopee_item_id' => 8803001, 'shopee_model_id' => 8803002],
            ['sku' => 'P3-MISSING-SKU', 'qty' => 2, 'shopee_item_id' => 8803999, 'shopee_model_id' => 8803998],
        ],
    );

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(1)
        ->and(MarketplaceOnOrderPendingLine::query()->where('order_ref', $orderRef)->whereNull('resolved_at')->count())->toBe(1);

    app(MarketplaceChannelOrderWorkflowResolver::class)->refreshOrder($order->fresh());
    $order->refresh();
    expect($order->error_status)->toBe(MarketplaceChannelOrderWorkflowStatus::ERROR_UNLINKED_ITEM)
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS)
        ->and($order->error_message)->toContain('P3-MISSING-SKU');
});

it('routes post-awb tiktok buyer cancel request to request batal workflow', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'workflow_status')) {
        test()->markTestSkipped('workflow_status missing');
    }

    $now = now();
    $orderRef = 'TT-BUYER-CANCEL-P3';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-tt',
        'order_status' => 'AWAITING_COLLECTION',
        'commerce_platform' => 'TOKOPEDIA',
        'awb_document_requested_at' => $now,
        'awb_printed_at' => $now,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-tt',
        'idempotency_key' => 'tt-buyer-cancel-p3',
        'received_at' => $now,
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'AWAITING_COLLECTION',
                'is_buyer_request_cancel' => true,
            ],
        ],
    ]);

    $workflow = app(MarketplaceChannelOrderWorkflowResolver::class);
    expect($workflow->resolveWorkflowStatus($order->fresh()))
        ->toBe(MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL);
});

it('retains on_order for request cancel and releases on terminal cancelled', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();
    $orderRef = 'ON-ORDER-CANCEL-P3';
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 2,
    ]);
    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '1',
        'order_status' => 'IN_CANCEL',
        'awb_printed_at' => now(),
        'workflow_status' => MarketplaceChannelOrderWorkflowStatus::REQUEST_CANCEL,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(2.0);

    $order->order_status = 'CANCELLED';
    $order->save();

    expect(MarketplaceOnOrderReservation::query()->where('order_ref', $orderRef)->count())->toBe(0)
        ->and((float) WarehouseItem::query()->where('item_id', $item->id)->value('on_order'))->toBe(0.0);
});

it('does not push cross-channel listing sync when settings toggle is off', function () {
    config(['marketplace.on_order.cross_channel_listing_sync' => false]);

    $pusher = \Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldNotReceive('pushSellableForWarehouseItem');
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(OmnichannelOnOrderCrossChannelListingSync::class)->pushAfterReserve(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop-1',
        Addrbook::factory()->warehouse()->create()->id,
        [Item::factory()->create()->id],
        'ORDER-LISTING-OFF',
    );
});
