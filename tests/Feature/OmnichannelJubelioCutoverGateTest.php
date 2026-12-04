<?php

use App\Actions\Jubelio\ProcessJubelioOrder;
use App\Models\Jubelioorder;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Marketplace\OmnichannelJubelioCutoverGate;
use App\Services\Marketplace\ShopeeJubelioQueuePrecreator;

it('always stops feeding jubelio queue from omnichannel', function () {
    expect(app(OmnichannelJubelioCutoverGate::class)->stopFeedingJubelioQueue())->toBeTrue();
});

it('disables shopee precreate even when shopee precreate env is on', function () {
    config(['services.shopee_push.precreate_jubelio_queue' => true]);

    expect(app(ShopeeJubelioQueuePrecreator::class)->enabled())->toBeFalse();
});

it('detects native marketplace invoices', function () {
    $gate = app(OmnichannelJubelioCutoverGate::class);

    expect($gate->isNativeMarketplaceInvoice('SP-ORD-1'))->toBeTrue()
        ->and($gate->isNativeMarketplaceInvoice('TT-ORD-2'))->toBeTrue()
        ->and($gate->isNativeMarketplaceInvoice('INV-LEGACY'))->toBeFalse();
});

it('process jubelio order skips native sp push row without jubelio api or transaction', function () {
    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'shopee-push:CUTOVER-1',
        'source' => Jubelioorder::SOURCE_SHOPEE_PUSH,
        'invoice' => 'SP-CUTOVER-1',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $result = app(ProcessJubelioOrder::class)->execute($order);

    expect($result['success'])->toBeTrue()
        ->and($result['message'])->toContain('Native omnichannel')
        ->and(Transaction::where('invoice', 'SP-CUTOVER-1')->count())->toBe(0);

    $order->refresh();
    expect($order->status)->toBe(2)
        ->and($order->error_type)->toBe(JubelioOrderSyncStatus::ERROR_SKIPPED)
        ->and($order->isSuccessful())->toBeFalse();
});

it('native poster posts after jubelio defers sp sell without transaction', function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);

    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();
    $customer = \App\Models\Addrbook::factory()->customer()->create();
    $item = \App\Models\Item::factory()->create([
        'code' => 'NATIVE-DEFER-SKU',
        'price' => 12000,
        'shopee_item_id' => 77001,
        'shopee_model_id' => 77002,
    ]);

    \App\Models\WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'CITOS',
        'bin_id' => 0,
    ]);

    $orderRef = 'DEFER-NATIVE-1';
    $channelOrder = createMarketplaceChannelOrder([
        'channel' => \App\Services\Marketplace\MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    \App\Models\MarketplaceOrderShadow::create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'NATIVE-DEFER-SKU',
                    'qty' => 1,
                    'amount' => 12000,
                    'shopee_item_id' => 77001,
                    'shopee_model_id' => 77002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $jubelio = Jubelioorder::create([
        'jubelio_order_id' => 'shopee-push:DEFER-NATIVE-1',
        'source' => Jubelioorder::SOURCE_SHOPEE_PUSH,
        'invoice' => 'SP-'.$orderRef,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    app(ProcessJubelioOrder::class)->execute($jubelio);
    $jubelio->refresh();

    expect($jubelio->error_type)->toBe(JubelioOrderSyncStatus::ERROR_SKIPPED)
        ->and(Transaction::where('invoice', 'SP-'.$orderRef)->count())->toBe(0);

    $result = app(\App\Services\Marketplace\OmnichannelShippedOrderPoster::class)->postOrder($channelOrder->fresh(), false);

    expect($result['posted'])->toBeTrue()
        ->and(Transaction::where('invoice', 'SP-'.$orderRef)->count())->toBe(1);
});

it('jubelio defer slice only processes jubelio-blocked native invoices up to limit', function () {
    config(['marketplace.post_sell.channels' => ['shopee']]);

    foreach (range(1, 3) as $i) {
        Jubelioorder::create([
            'jubelio_order_id' => 'orphan-'.$i,
            'source' => Jubelioorder::SOURCE_SHOPEE_PUSH,
            'invoice' => 'INV-NON-NATIVE-'.$i,
            'type' => 'SELL',
            'order_status' => 'SHIPPED',
            'status' => 0,
        ]);
    }

    $blockedInvoice = 'SP-SLICE-BLOCKED';
    Jubelioorder::create([
        'jubelio_order_id' => 'slice-blocked',
        'source' => Jubelioorder::SOURCE_SHOPEE_PUSH,
        'invoice' => $blockedInvoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    expect(app(\App\Services\Marketplace\MarketplaceSellPostGuard::class)
        ->reconcilePendingJubelioNativeMarketplaceDefers(1))
        ->toBe(1);

    foreach (range(1, 3) as $i) {
        expect(Jubelioorder::query()->where('invoice', 'INV-NON-NATIVE-'.$i)->value('status'))->toBe(0);
    }

    $blocked = Jubelioorder::query()->where('invoice', $blockedInvoice)->first();
    expect($blocked->status)->toBe(2)
        ->and($blocked->error_type)->toBe(JubelioOrderSyncStatus::ERROR_SKIPPED);
});

it('native post cron defers pending jubelio sp row then posts once', function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);

    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();
    $customer = \App\Models\Addrbook::factory()->customer()->create();
    $item = \App\Models\Item::factory()->create([
        'code' => 'PENDING-DEFER-SKU',
        'price' => 11000,
        'shopee_item_id' => 99001,
        'shopee_model_id' => 99002,
    ]);

    \App\Models\WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'CITOS',
        'bin_id' => 0,
    ]);

    $orderRef = 'PENDING-DEFER-CRON';
    createMarketplaceChannelOrder([
        'channel' => \App\Services\Marketplace\MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    \App\Models\MarketplaceOrderShadow::create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'PENDING-DEFER-SKU',
                    'qty' => 1,
                    'amount' => 11000,
                    'shopee_item_id' => 99001,
                    'shopee_model_id' => 99002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    Jubelioorder::create([
        'jubelio_order_id' => 'legacy-pending-defer',
        'source' => Jubelioorder::SOURCE_SHOPEE_PUSH,
        'invoice' => 'SP-'.$orderRef,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
        'run_count' => 0,
    ]);

    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $this->artisan('omnichannel:post-shipped-orders', ['--order-ref' => $orderRef])
        ->assertSuccessful();

    $jubelio = Jubelioorder::query()->where('invoice', 'SP-'.$orderRef)->first();
    expect($jubelio)->not->toBeNull()
        ->and($jubelio->status)->toBe(2)
        ->and($jubelio->error_type)->toBe(JubelioOrderSyncStatus::ERROR_SKIPPED)
        ->and(Transaction::where('invoice', 'SP-'.$orderRef)->count())->toBe(1);
});

it('reclassifies legacy success defer so native cron can post', function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);

    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();
    $customer = \App\Models\Addrbook::factory()->customer()->create();
    $item = \App\Models\Item::factory()->create([
        'code' => 'LEGACY-DEFER-SKU',
        'price' => 9000,
        'shopee_item_id' => 88001,
        'shopee_model_id' => 88002,
    ]);

    \App\Models\WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'CITOS',
        'bin_id' => 0,
    ]);

    $orderRef = 'LEGACY-DEFER-1';
    $channelOrder = createMarketplaceChannelOrder([
        'channel' => \App\Services\Marketplace\MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    \App\Models\MarketplaceOrderShadow::create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'LEGACY-DEFER-SKU',
                    'qty' => 1,
                    'amount' => 9000,
                    'shopee_item_id' => 88001,
                    'shopee_model_id' => 88002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    Jubelioorder::create([
        'jubelio_order_id' => 'legacy-defer',
        'source' => Jubelioorder::SOURCE_SHOPEE_PUSH,
        'invoice' => 'SP-'.$orderRef,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 2,
        'error_type' => JubelioOrderSyncStatus::SUCCESS,
        'error' => JubelioOrderSyncStatus::MESSAGE_NATIVE_SELL_DEFERRED,
        'run_count' => 1,
    ]);

    $fixed = app(\App\Services\Marketplace\MarketplaceSellPostGuard::class)
        ->reconcileMisclassifiedNativeDeferSuccess(50);

    expect($fixed)->toBe(1);

    $result = app(\App\Services\Marketplace\OmnichannelShippedOrderPoster::class)->postOrder($channelOrder->fresh(), false);

    expect($result['posted'])->toBeTrue()
        ->and(Transaction::where('invoice', 'SP-'.$orderRef)->count())->toBe(1);
});