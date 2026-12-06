<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOrderStockPostPresenter;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_sell.fallback_jubelio_customer' => true,
    ]);
});

function repairPostSellUser(?array $extraPermissions = null): User
{
    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');
    if ($extraPermissions !== null) {
        foreach ($extraPermissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $user->givePermissionTo($permission);
        }
    }

    return $user;
}

function seedRepairPostSellFixture(string $orderRef = 'REPAIR-POST-1'): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'REPAIR-SKU-1',
        'price' => 50000,
        'tiktok_shop_product_id' => 'PROD-REP-1',
        'tiktok_shop_sku_id' => 'SKU-REP-1',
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
        'jubelio_store_name' => 'TikTok Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'IN_TRANSIT',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'REPAIR-SKU-1',
                    'qty' => 1,
                    'tiktok_shop_product_id' => 'PROD-REP-1',
                    'tiktok_shop_sku_id' => 'SKU-REP-1',
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'customer', 'item', 'order');
}

it('clears stale persisted duplicate block in presenter when no sell exists', function () {
    ['order' => $order] = seedRepairPostSellFixture('STALE-DUP-NO-TXN');

    expect(Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason'))->toBeTrue();

    $order->forceFill([
        'post_sell_block_reason' => 'Transaction sudah ada.',
        'post_sell_kpi_error' => true,
        'has_sell_invoice' => false,
    ])->saveQuietly();

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');

    expect($presented['post_sell_block_reason'])->toBeNull();
});

it('maps jubelio-only block to jubelio pending message not transaction sudah ada', function () {
    ['order' => $order] = seedRepairPostSellFixture('JUBELIO-MSG-ONLY');

    $this->mock(MarketplaceSellPostGuard::class, function ($mock): void {
        $mock->shouldReceive('nativeAlreadyPosted')->andReturn(false);
        $mock->shouldReceive('jubelioQueueBlocksNative')->andReturn(true);
        $mock->shouldReceive('resolveCanonicalSellInvoice')->andReturn('TT-JUBELIO-MSG-ONLY');
    });

    $reason = app(OmnichannelPostSellEligibility::class)->rejectReason($order->fresh());

    expect($reason)->toBe(OmnichannelPostSellEligibility::REJECT_JUBELIO_QUEUE)
        ->and($reason)->not->toBe('Transaction sudah ada.');
});

it('refreshes post sell flags via repair endpoint', function () {
    ['order' => $order] = seedRepairPostSellFixture('REPAIR-ENDPOINT-1');
    $user = repairPostSellUser();

    $order->forceFill([
        'post_sell_block_reason' => 'Transaction sudah ada.',
        'post_sell_kpi_error' => true,
        'has_sell_invoice' => true,
    ])->saveQuietly();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.refresh-post-sell-status', [
            'channel' => 'tiktok',
            'orderRef' => $order->order_ref,
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();

    expect($order->post_sell_block_reason)->toBeNull()
        ->and((bool) $order->post_sell_kpi_error)->toBeFalse();
});

it('defers jubelio queue so manual post diagnose can pass', function () {
    ['order' => $order] = seedRepairPostSellFixture('DEFER-JUBELIO-1');
    $user = repairPostSellUser(['omnichannel-tools']);

    $invoice = app(OmnichannelPostSellEligibility::class)->resolveInvoice($order);

    Jubelioorder::query()->create([
        'jubelio_order_id' => 'defer-jubelio-1',
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
        'error_type' => 0,
        'error' => null,
        'run_count' => 0,
        'source' => 1,
        'jubelio_store_id' => 1,
        'jubelio_location_id' => 8,
    ]);

    expect(app(OmnichannelPostSellEligibility::class)->rejectReason($order->fresh()))
        ->not->toBe('Transaction sudah ada.');

    $this->actingAs($user)
        ->post(route('omnichannel.orders.defer-jubelio-for-native', [
            'channel' => 'tiktok',
            'orderRef' => $order->order_ref,
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());
    $order->refresh();

    $poster = app(\App\Services\Marketplace\OmnichannelShippedOrderPoster::class);
    expect($poster->diagnosePrimarySkipReason($order))->toBe('(would post)')
        ->and(app(OmnichannelPostSellEligibility::class)->canOfferManualPost($order))->toBeTrue();
});