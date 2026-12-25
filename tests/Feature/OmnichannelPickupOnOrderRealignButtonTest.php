<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOrderPostFixActions;
use App\Services\Marketplace\OmnichannelOrderStockPostPresenter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_160000_add_post_sell_block_reason_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);
});

function pickupRealignOrdersUser(): User
{
    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    return $user;
}

const STALE_RESERVATION_BLOCK = 'Reservasi on_order masih di gudang lain setelah refresh pickup — jalankan omnichannel:reconcile-on-order atau perbarui pickup di Shopee.';

it('realigns shopee on_order reservations to mapped gudang via maintainer POST', function () {
    $oldWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $newWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $newWarehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'CITOS',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '76610113',
        (int) $newWarehouse->id,
        (int) $customer->id,
    );

    $item = Item::factory()->create(['code' => 'PICKUP-REALIGN-SKU']);
    WarehouseItem::create([
        'warehouse_id' => $oldWarehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 2,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $newWarehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $orderRef = 'SHOPEE-PICKUP-REALIGN-1';

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $oldWarehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $newWarehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
        'post_sell_block_reason' => STALE_RESERVATION_BLOCK,
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 76610113,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'PICKUP-REALIGN-SKU',
                    'qty' => 2,
                    'amount' => 100000,
                    'shopee_item_id' => 88001,
                    'shopee_model_id' => 44001,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $user = pickupRealignOrdersUser();

    $fixActions = app(OmnichannelOrderPostFixActions::class)->forOrder(
        $order->fresh(),
        STALE_RESERVATION_BLOCK,
        [],
        $user,
    );
    $realignAction = collect($fixActions)->firstWhere('id', 'realign-pickup-on-order');
    expect($realignAction)->not->toBeNull()
        ->and($realignAction['method'] ?? null)->toBe('post')
        ->and($realignAction['label'])->toBe('Pindahkan reservasi ke gudang order');

    $this->actingAs($user)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-post-fix-realign-pickup-on-order"', false)
        ->assertSee('Pindahkan reservasi ke gudang order', false);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.realign-pickup-on-order', [
            'channel' => 'shopee',
            'orderRef' => $orderRef,
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(
        MarketplaceOnOrderReservation::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->where('order_ref', $orderRef)
            ->where('warehouse_id', $oldWarehouse->id)
            ->exists(),
    )->toBeFalse();

    $moved = MarketplaceOnOrderReservation::query()
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
        ->where('order_ref', $orderRef)
        ->where('warehouse_id', $newWarehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect($moved)->not->toBeNull()
        ->and((float) $moved->qty)->toBe(2.0);

    expect((float) WarehouseItem::query()
        ->where('warehouse_id', $oldWarehouse->id)
        ->where('item_id', $item->id)
        ->value('on_order'))->toBe(0.0);

    expect((float) WarehouseItem::query()
        ->where('warehouse_id', $newWarehouse->id)
        ->where('item_id', $item->id)
        ->value('on_order'))->toBe(2.0);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'shopee', $user);
    $afterFix = collect($presented['order_fix_actions'] ?? [])->firstWhere('id', 'realign-pickup-on-order');
    expect($afterFix)->toBeNull();
});

it('shows realign fix action on stock panel when shadow lines exist and post_sell_block_reason is empty', function () {
    $oldWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $newWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $newWarehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'CITOS',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '76610114',
        (int) $newWarehouse->id,
        (int) $customer->id,
    );

    $item = Item::factory()->create([
        'code' => 'PICKUP-REALIGN-SKU-2',
        'shopee_item_id' => 88002,
        'shopee_model_id' => 44002,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $oldWarehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 1,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $newWarehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $orderRef = 'SHOPEE-PICKUP-REALIGN-2';

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $oldWarehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '76610114',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $newWarehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
        'post_sell_block_reason' => null,
    ]));

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 76610114,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'PICKUP-REALIGN-SKU-2',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88002,
                    'shopee_model_id' => 44002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $user = pickupRealignOrdersUser();

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'shopee', $user);

    expect($presented['post_sell_block_reason'] ?? '')->toBe('')
        ->and($presented['lines'] ?? [])->not->toBeEmpty()
        ->and(collect($presented['order_fix_actions'] ?? [])->firstWhere('id', 'realign-pickup-on-order'))
        ->not->toBeNull();

    $this->actingAs($user)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-stock-post-table"', false)
        ->assertSee('data-testid="omnichannel-order-post-fix-actions-strip"', false)
        ->assertSee('data-testid="omnichannel-post-fix-realign-pickup-on-order"', false)
        ->assertSee('Pindahkan reservasi ke gudang order', false);
});
