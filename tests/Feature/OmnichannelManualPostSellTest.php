<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
});

function seedManualPostFixture(array $orderOverrides = []): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'MANUAL-SKU-1',
        'price' => 50000,
        'tiktok_shop_product_id' => 'PROD-MANUAL-1',
        'tiktok_shop_sku_id' => 'SKU-MANUAL-1',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $defaultRef = $orderOverrides['order_ref'] ?? 'MANUAL-POST-1';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras(array_merge([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $defaultRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ], $orderOverrides)));

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $defaultRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    return compact('warehouse', 'customer', 'item', 'order');
}

function omnichannelOrdersUser(): User
{
    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    return $user;
}

it('shows manual post button on channel order detail when eligible', function () {
    seedManualPostFixture(['order_ref' => 'BTN-SHOW-1']);

    $admin = omnichannelOrdersUser();

    $this->actingAs($admin)
        ->get(route('omnichannel.tiktok.show', 'BTN-SHOW-1'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-manual-post-sell"', false)
        ->assertSee('Buat Transaksi Manual', false);
});

it('posts sell via manual post route', function () {
    ['order' => $order] = seedManualPostFixture();

    $admin = omnichannelOrdersUser();

    $this->actingAs($admin)
        ->post(route('omnichannel.orders.post-sell', ['channel' => 'tiktok', 'orderRef' => $order->order_ref]))
        ->assertRedirect(route('omnichannel.tiktok.show', $order->order_ref))
        ->assertSessionHas('success');

    $order->refresh();

    expect((int) $order->posted_transaction_id)->toBeGreaterThan(0)
        ->and(Transaction::query()->whereKey($order->posted_transaction_id)->exists())->toBeTrue();
});

it('shows enabled manual post button in order drawer partial when gates pass', function () {
    seedManualPostFixture(['order_ref' => 'DRAWER-POST-OK']);

    $admin = omnichannelOrdersUser();

    $html = $this->actingAs($admin)
        ->get(route('omnichannel.orders.show', ['channel' => 'tiktok', 'orderRef' => 'DRAWER-POST-OK']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-manual-post-sell"', false)
        ->assertSee('Buat Transaksi Manual', false)
        ->getContent();

    expect($html)->not->toMatch('/data-testid="omnichannel-manual-post-sell"[^>]*disabled/i');
});

it('shows disabled manual post in drawer when sku is unlinked', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = 'DRAWER-UNLINKED-1';
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
        'post_sell_block_reason' => 'SKU belum terhubung Shopee: model_id 44001.',
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'COMPLETED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'UNLINKED-DRAWER-SKU',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88001,
                    'shopee_model_id' => 44001,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $admin = omnichannelOrdersUser();

    $html = $this->actingAs($admin)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-manual-post-sell"', false)
        ->assertSee('Buat Transaksi Manual', false)
        ->getContent();

    expect($html)->toMatch('/data-testid="omnichannel-order-manual-post-actions"[\s\S]*disabled[\s\S]*data-testid="omnichannel-manual-post-sell"/s');
});

it('allows manual post for shopee instant ready to ship with awb printed', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'INSTANT-RTS-SKU',
        'price' => 50000,
        'shopee_item_id' => 88003,
        'shopee_model_id' => 99003,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = 'RTS-INSTANT-POST-1';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_printed_at' => now(),
        'shipping_agent' => 'Instant',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'READY_TO_SHIP',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'INSTANT-RTS-SKU',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88003,
                    'shopee_model_id' => 99003,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $eligibility = app(OmnichannelPostSellEligibility::class);
    expect($eligibility->canOfferManualPost($order->fresh()))->toBeTrue()
        ->and($eligibility->isEligibleForPosting($order->fresh()))->toBeFalse();

    $admin = omnichannelOrdersUser();

    $this->actingAs($admin)
        ->post(route('omnichannel.orders.post-sell', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertRedirect(route('omnichannel.shopee.show', $orderRef))
        ->assertSessionHas('success');

    expect((int) $order->fresh()->posted_transaction_id)->toBeGreaterThan(0);
});

it('allows instant manual post override when shopee order_status is processed after awb print', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'INSTANT-PROC-SKU',
        'price' => 50000,
        'shopee_item_id' => 88004,
        'shopee_model_id' => 99004,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '261203UH3RU99V';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'awb_printed_at' => now(),
        'shipping_agent' => 'Shopee Instant',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'INSTANT-PROC-SKU',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88004,
                    'shopee_model_id' => 99004,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $eligibility = app(OmnichannelPostSellEligibility::class);
    expect($eligibility->passesReadyToShipInstantManualOverride($order->fresh()))->toBeTrue()
        ->and($eligibility->canOfferManualPost($order->fresh()))->toBeTrue();

    $admin = omnichannelOrdersUser();

    $this->actingAs($admin)
        ->post(route('omnichannel.orders.post-sell', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertRedirect(route('omnichannel.shopee.show', $orderRef))
        ->assertSessionHas('success');
});

it('hides manual post actions on shopee detail when native sell invoice exists with stale posted_transaction_id', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '261203VMQCD2KR';
    $invoice = 'SP-'.$orderRef;

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $invoice,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
        'post_sell_kpi_error' => true,
        'post_sell_block_reason' => 'Transaction sudah ada.',
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $admin = omnichannelOrdersUser();

    $this->actingAs($admin)
        ->get(route('omnichannel.shopee.show', $orderRef))
        ->assertOk()
        ->assertDontSee('data-testid="omnichannel-order-manual-post-actions"', false)
        ->assertDontSee('Buat Transaksi Manual', false);
});

it('hides manual post actions in order drawer when shopee sell exists but posted_transaction_id is unset', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = 'DRAWER-NATIVE-SELL-1';
    $invoice = 'SP-'.$orderRef;

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $invoice,
        'posted_transaction_id' => $txn->id,
        'posted_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
        'post_sell_block_reason' => 'Transaction sudah ada.',
    ]);

    $admin = omnichannelOrdersUser();

    $this->actingAs($admin)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->assertDontSee('data-testid="omnichannel-order-manual-post-actions"', false)
        ->assertDontSee('Buat Transaksi Manual', false);
});

it('refuses manual post when already posted', function () {
    ['order' => $order, 'warehouse' => $warehouse, 'customer' => $customer] = seedManualPostFixture();

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'TT-'.$order->order_ref,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order->update([
        'posted_transaction_id' => $txn->id,
        'posted_at' => now(),
    ]);

    expect(app(OmnichannelPostSellEligibility::class)->canOfferManualPost($order->fresh()))->toBeFalse();

    $admin = omnichannelOrdersUser();

    $this->actingAs($admin)
        ->post(route('omnichannel.orders.post-sell', ['channel' => 'tiktok', 'orderRef' => $order->order_ref]))
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(MarketplaceChannelOrder::query()->whereKey($order->id)->value('posted_transaction_id'))
        ->toBe($txn->id);
});
