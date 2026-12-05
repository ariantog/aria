<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use App\Services\PermissionGenerator;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config(['marketplace.on_order.enabled' => false]);
});

it('does not regress shopee ready_to_ship from stale shadow processed on finish pipeline', function () {
    // User order 2612054BY5NJSV — Ambil data must not revert Siap kirim after enrich.
    $orderRef = '2612054BY5NJSV';
    $shopRef = '76610113';

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'awb_scanned_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    app(OmnichannelOrdersPageRefreshService::class)->finishRefreshPipeline($order);

    $order->refresh();
    expect($order->order_status)->toBe('READY_TO_SHIP')
        ->and(app(MarketplaceChannelOrderOpsBucket::class)->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('promotes shopee processed to ready_to_ship after pipeline when awb printed', function () {
    $orderRef = 'PIPELINE-PROMOTE-S';
    $shopRef = '76610113';

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    app(OmnichannelOrdersPageRefreshService::class)->finishRefreshPipeline($order);

    expect($order->fresh()->order_status)->toBe('READY_TO_SHIP');
});

it('does not regress tiktok awaiting_collection from stale shadow awaiting_shipment', function () {
    $orderRef = 'PIPELINE-TT-NO-DOWN';

    MarketplaceOrderShadow::query()->create([
        'channel' => 'tiktok',
        'shop_id' => 0,
        'external_order_sn' => $orderRef,
        'channel_status' => 'AWAITING_SHIPMENT',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-tp-1',
        'order_status' => 'AWAITING_COLLECTION',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    app(OmnichannelOrdersPageRefreshService::class)->finishRefreshPipeline($order);

    expect($order->fresh()->order_status)->toBe('AWAITING_COLLECTION');
});

it('promotes tiktok awaiting_shipment after pipeline when awb printed', function () {
    $orderRef = 'PIPELINE-PROMOTE-T';

    MarketplaceOrderShadow::query()->create([
        'channel' => 'tiktok',
        'shop_id' => 0,
        'external_order_sn' => $orderRef,
        'channel_status' => 'AWAITING_SHIPMENT',
        'compare_status' => MarketplaceOrderShadow::COMPARE_MATCHED,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-tt-1',
        'order_status' => 'AWAITING_SHIPMENT',
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    app(OmnichannelOrdersPageRefreshService::class)->finishRefreshPipeline($order);

    expect($order->fresh()->order_status)->toBe('AWAITING_COLLECTION');
});