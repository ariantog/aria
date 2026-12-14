<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher;
use App\Services\Marketplace\OmnichannelLegacyHandoffReturnFollowUp;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\Marketplace\ShopeeOrderShadowRecorder;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config(['marketplace.on_order.enabled' => false]);
    Bus::fake();

    foreach ([
        'database/migrations/2026_12_05_200000_add_ready_to_ship_cleared_columns_to_marketplace_channel_orders.php',
        'database/migrations/2026_11_28_220000_add_return_verify_columns_to_marketplace_channel_orders.php',
    ] as $path) {
        $this->artisan('migrate', ['--path' => $path]);
    }
});

it('refreshOne on shopee TO_RETURN does not create transactions', function () {
    $orderRef = '261210HU04FEXY';

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 88002,
        'external_order_sn' => $orderRef,
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => ['lines' => [['sku' => 'X', 'qty' => 1]]],
        'last_event_at' => now(),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '88002',
        'order_status' => 'TO_RETURN',
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
        'marketplace_ordered_at' => now()->subDays(3),
    ]);

    $txCountBefore = Transaction::query()->count();

    $this->mock(ShopeeOrderShadowRecorder::class, function ($mock): void {
        $mock->shouldReceive('recordFromPush')->once();
    });
    $this->mock(MarketplaceChannelOrderDetailEnricher::class, function ($mock): void {
        $mock->shouldReceive('enrichOrder')->once();
    });

    app(OmnichannelOrdersPageRefreshService::class)->refreshOne($order);

    expect(Transaction::query()->count())->toBe($txCountBefore);
});

it('legacy courier handoff sets ready_to_ship_cleared without RETURN or auto verify', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    config(['marketplace.ready_to_ship_clear.legacy_handoff_min_age_days' => 7]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'HU04-SKU-M',
        'price' => 125000,
        'shopee_item_id' => 880261210,
        'shopee_model_id' => 990261210,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '88002',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => '261210HU04FEXY-HANDOFF',
        'shop_ref' => '88002',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'marketplace_ordered_at' => now()->subDays(30),
        'last_event_at' => now()->subDays(5),
        'first_received_at' => now()->subDays(30),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update(['ops_bucket_code' => 'other']);

    $txCountBefore = Transaction::query()->count();

    app(OmnichannelReadyToShipClearService::class)->clear($user, $order->fresh());

    $order->refresh();

    expect($order->ready_to_ship_cleared_at)->not->toBeNull()
        ->and($order->return_verified_at)->toBeNull()
        ->and(Transaction::query()->count())->toBe($txCountBefore)
        ->and(Transaction::query()->where('invoice', 'like', 'RT-SP-%')->exists())->toBeFalse();

    app(OmnichannelLegacyHandoffReturnFollowUp::class)->afterLegacyHandoff($user, $order->fresh());

    expect($order->fresh()->return_verified_at)->toBeNull()
        ->and(Transaction::query()->count())->toBe($txCountBefore);
});