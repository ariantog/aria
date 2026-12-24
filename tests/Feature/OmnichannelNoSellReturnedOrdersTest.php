<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelChannelOrderManualSellPrefillService;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelReturnQueueReconciler;
use App\Services\PermissionGenerator;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 365,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok', 'tokopedia'],
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => false,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);

    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::findOrCreate('omnichannel-orders', 'web');
    Permission::findOrCreate('transactions-type-sell', 'web');
    Permission::findOrCreate('transactions-type-return', 'web');
    Permission::findOrCreate('transactions-create', 'web');
});

function seedNoSellCancelledTikTokFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'BAG-15-PINK',
        'price' => 193920,
        'tiktok_shop_product_id' => '173631117341197671',
        'tiktok_shop_sku_id' => '173631117341197671',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 32327,
        'jubelio_store_name' => 'TikTok WTC',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '32327',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => '587631117341197671',
        'shop_ref' => '32327',
        'order_status' => 'CANCELLED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'ready_to_ship_cleared_at' => now()->subDay(),
        'awb_printed_at' => now()->subDays(15),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(16),
        'marketplace_ordered_at' => now()->subDays(16),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => 'tiktok',
        'shop_id' => 32327,
        'external_order_sn' => '587631117341197671',
        'channel_status' => 'CANCELLED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'BAG-15-PINK',
                'qty' => 1,
                'amount' => 193920,
                'tiktok_shop_product_id' => '173631117341197671',
                'tiktok_shop_sku_id' => '173631117341197671',
            ]],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'customer', 'item', 'order');
}

function omnichannelSellReturnUser(): User
{
    $user = User::factory()->create(['id' => 1]);
    $user->givePermissionTo(['omnichannel-orders', 'transactions-type-sell', 'transactions-type-return', 'transactions-create']);

    return $user;
}

it('shows manual sell entry on cancelled tiktok order detail without native post offer', function () {
    ['order' => $order] = seedNoSellCancelledTikTokFixture();
    $user = omnichannelSellReturnUser();

    $sellEligibility = app(OmnichannelPostSellEligibility::class);
    expect($sellEligibility->canOfferManualPost($order))->toBeFalse();

    actingAs($user)
        ->get(route('omnichannel.tiktok.show', '587631117341197671'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-stock-post-panel"', false)
        ->assertSee('data-testid="omnichannel-manual-sell-entry"', false)
        ->assertSee('Buat SELL manual', false);
});

it('prefills transactions create from create manual sell route for cancelled tiktok order', function () {
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item, 'order' => $order] = seedNoSellCancelledTikTokFixture();
    $user = omnichannelSellReturnUser();

    $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    expect($invoice)->toBe('TT-587631117341197671-32327');

    $prefill = app(OmnichannelChannelOrderManualSellPrefillService::class)->build($order);
    expect($prefill['success'] ?? false)->toBeTrue($prefill['message'] ?? 'build failed');

    $response = actingAs($user)
        ->post(route('omnichannel.orders.create-manual-sell', [
            'channel' => 'tiktok',
            'orderRef' => '587631117341197671',
        ]));

    expect(session('error'))->toBeNull();
    $response->assertRedirect(route('transactions.create', ['type' => 'sell']));

    actingAs($user)
        ->get(route('transactions.create', ['type' => 'sell']))
        ->assertOk()
        ->assertSee($invoice, false)
        ->assertSee('BAG-15-PINK', false);
});

it('allows verify return after manual sell with submit type manual', function () {
    ['warehouse' => $warehouse, 'customer' => $customer, 'item' => $item, 'order' => $order] = seedNoSellCancelledTikTokFixture();
    $user = omnichannelSellReturnUser();

    $sellInvoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    $qtyBefore = (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 193920),
        'date' => now()->toDateString(),
    ]);

    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 193920,
        'total' => 193920,
        'date' => now()->toDateString(),
    ]);

    expect(app(OmnichannelPostReturnEligibility::class)->rejectReason($order->fresh()))
        ->toBeNull();

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect((int) $order->posted_return_transaction_id)->toBeGreaterThan(0);

    $qtyAfterSellOnly = (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');

    // Manual sell in test is not posted through TransactionService — verify posts RETURN (+1).
    $returnTxn = Transaction::query()->find($order->posted_return_transaction_id);
    expect($returnTxn)->not->toBeNull()
        ->and((int) $returnTxn->type)->toBe(Transaction::TYPE_RETURN);
});

it('dismisses cancelled return without sell from returns index', function () {
    ['warehouse' => $warehouse, 'item' => $item, 'order' => $order] = seedNoSellCancelledTikTokFixture();
    $user = omnichannelSellReturnUser();

    $reconciler = app(OmnichannelReturnQueueReconciler::class);
    expect($reconciler->canDismissWithoutSell($order))->toBeTrue();

    $qtyBefore = (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['invoice' => '587631117341197671']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-dismiss-no-sell-'.$order->id.'"', false);

    post(route('omnichannel.returns.dismiss', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->return_dismissed_at)->not->toBeNull()
        ->and(app(OmnichannelMarketplaceReturnWorkflow::class)->workflowStatus($order))
        ->toBe(OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED);

    $qtyAfter = (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->value('quantity');

    expect($qtyAfter)->toBe($qtyBefore)
        ->and(Transaction::query()->where('invoice', 'TT-587631117341197671-32327')->exists())->toBeFalse();
});

it('builds manual sell prefill via service for cancelled shopee order', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'SHP-NO-SELL-1',
        'price' => 50000,
        'shopee_item_id' => 111,
        'shopee_model_id' => 222,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '88001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SHP-CANCEL-NO-SELL',
        'shop_ref' => '88001',
        'order_status' => 'CANCELLED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 88001,
        'external_order_sn' => 'SHP-CANCEL-NO-SELL',
        'channel_status' => 'CANCELLED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'SHP-NO-SELL-1',
                'qty' => 1,
                'amount' => 50000,
                'shopee_item_id' => 111,
                'shopee_model_id' => 222,
            ]],
        ],
        'last_event_at' => now(),
    ]);

    $built = app(OmnichannelChannelOrderManualSellPrefillService::class)->build($order);
    expect($built['success'] ?? false)->toBeTrue()
        ->and($built['prefill']['invoice'] ?? '')->toBe('SP-SHP-CANCEL-NO-SELL')
        ->and(collect($built['prefill']['items'] ?? [])->first()['code'] ?? '')->toBe('SHP-NO-SELL-1');
});
