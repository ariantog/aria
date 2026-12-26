<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.channels' => ['tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => false,
        'marketplace.post_return.channels' => ['tiktok'],
    ]);
});

it('posts tiktok return with buyer total when cancelled lines have zero sale_price and sell used total_amount', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'GLOVE-14-BLACK-M',
        'price' => 0,
        'tiktok_shop_product_id' => 'PROD-COD-CANCEL',
        'tiktok_shop_sku_id' => 'SKU-COD-CANCEL',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    $storeId = 32327;
    $shopRef = '7495540735365777507';

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => $storeId,
        'jubelio_store_name' => 'TikTok Online',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        $shopRef,
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '587910839762585149';
    $sellInvoice = 'TT-'.$orderRef.'-'.$storeId;

    $webhookPayload = [
        'data' => [
            'order_id' => $orderRef,
            'order_status' => 'CANCELLED',
            'sub_total' => '109000',
            'total_amount' => '112110',
            'line_items' => [[
                'seller_sku' => 'GLOVE-14-BLACK-M',
                'quantity' => 1,
                'sale_price' => '0',
                'product_id' => 'PROD-COD-CANCEL',
                'sku_id' => 'SKU-COD-CANCEL',
            ]],
        ],
    ];

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'idempotency_key' => 'tt-return-total-cancel',
        'received_at' => now(),
        'signature_ok' => true,
        'payload' => $webhookPayload,
    ]);

    $sellOrder = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now()->subHour(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]));

    expect(app(OmnichannelShippedOrderPoster::class)->postOrder($sellOrder->fresh(), false)['posted'])->toBeTrue();

    $sell = Transaction::query()->where('invoice', $sellInvoice)->first();
    expect($sell)->not->toBeNull()
        ->and((int) $sell->total)->toBe(-112110)
        ->and((float) $sell->adjustment)->toBe(112110.0);

    $sellOrder->refresh();
    $sellOrder->forceFill([
        'order_status' => 'CANCELLED',
        'posted_transaction_id' => $sell->id,
        'posted_at' => now()->subMinutes(30),
        'expected_sell_invoice' => $sellInvoice,
        'last_event_at' => now(),
    ])->save();
    $returnOrder = $sellOrder->fresh();

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'idempotency_key' => 'tt-return-total-cancel-status',
        'received_at' => now(),
        'signature_ok' => true,
        'payload' => $webhookPayload,
    ]);

    $result = app(OmnichannelReturnOrderPoster::class)->postOrder($returnOrder->fresh(), false);

    expect($result['posted'])->toBeTrue()
        ->and($result['error'])->toBeNull();

    $returnTxn = Transaction::query()->where('invoice', 'RT-'.$sellInvoice)->first();
    expect($returnTxn)->not->toBeNull()
        ->and((int) $returnTxn->total)->toBe(112110)
        ->and((float) $returnTxn->adjustment)->toBe(112110.0)
        ->and($returnTxn->description)->toBe($sellInvoice);

    $returnOrder->refresh();
    expect((int) $returnOrder->posted_return_transaction_id)->toBe((int) $returnTxn->id);
});