<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\Marketplace\ShopeeFlexiAwbStagingMoveCoordinator;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.flexi.auto_staging_move' => true,
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 100,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
                'shops' => [
                    '9999' => [
                        'shop_id' => 9999,
                        'access_token' => 'access-flexi',
                        'refresh_token' => 'refresh-flexi',
                        'expires_at' => now()->addHours(2)->toIso8601String(),
                    ],
                ],
            ],
        ]
    );

    if (! User::query()->whereKey(User::SUPERADMIN_ID)->exists()) {
        User::factory()->create(['id' => User::SUPERADMIN_ID]);
    }
});

function flexiWorkflowSeed(): array
{
    ShopeeFlexiShop::query()->create([
        'shop_id' => 9999,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'Flexi Pickup']);
    $staging = Addrbook::factory()->warehouse()->create(['name' => 'Flexi Staging', 'arrangement_enabled' => true]);
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'SKU-FLEXI-FLOW',
        'price' => 50000,
        'shopee_item_id' => 88001,
        'shopee_model_id' => 88002,
    ]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID,
        (string) $staging->id,
    );

    foreach ([$pickup, $staging] as $wh) {
        WarehouseItem::create([
            'warehouse_id' => $wh->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'on_order' => 0,
        ]);
    }

    Shopeesync::create([
        'warehouse_id' => $pickup->id,
        'shop_id' => 9999,
        'shopee_location_id' => 'MY',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'MY',
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '9999',
        (int) $pickup->id,
        (int) $customer->id,
    );

    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $pickup->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '9999',
        'customer_id' => $customer->id,
        'platform_warehouse_id' => '1',
        'platform_location_id' => '',
        'shop_cipher' => '',
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'FLEXI-WF-001',
        'shop_ref' => '9999',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $pickup->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9999,
        'external_order_sn' => 'FLEXI-WF-001',
        'channel_status' => 'READY_TO_SHIP',
        'compare_status' => 'pending',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'SKU-FLEXI-FLOW',
                    'qty' => 2,
                    'amount' => 100000,
                    'shopee_item_id' => 88001,
                    'shopee_model_id' => 88002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('pickup', 'staging', 'customer', 'item', 'order');
}

it('does not reserve on_order or move stock when flexi order enriches', function () {
    $data = flexiWorkflowSeed();

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(
        9999,
        'FLEXI-WF-001',
        'READY_TO_SHIP',
        [
            'item_list' => [
                [
                    'model_sku' => 'SKU-FLEXI-FLOW',
                    'item_id' => 88001,
                    'model_id' => 88002,
                    'model_quantity_purchased' => 2,
                ],
            ],
        ],
        null,
        $data['pickup']->id,
    );

    expect(MarketplaceOnOrderReservation::count())->toBe(0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $data['pickup']->id)
            ->where('item_id', $data['item']->id)
            ->value('on_order'))->toBe(0.0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $data['pickup']->id)
            ->where('item_id', $data['item']->id)
            ->value('quantity'))->toBe(10.0)
        ->and(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(0);
});

it('posts idempotent flexi staging move after minta awb coordinator runs', function () {
    $data = flexiWorkflowSeed();

    $error = app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(9999, 'FLEXI-WF-001');
    expect($error)->toBeNull();

    $move = Transaction::query()
        ->where('type', Transaction::TYPE_MOVE)
        ->where('invoice', 'FLEXI-STG-FLEXI-WF-001')
        ->first();

    expect($move)->not->toBeNull()
        ->and((int) $move->sender_id)->toBe($data['pickup']->id)
        ->and((int) $move->receiver_id)->toBe($data['staging']->id)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $data['pickup']->id)
            ->where('item_id', $data['item']->id)
            ->value('quantity'))->toBe(8.0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $data['staging']->id)
            ->where('item_id', $data['item']->id)
            ->value('quantity'))->toBe(12.0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $data['pickup']->id)
            ->where('item_id', $data['item']->id)
            ->value('on_order'))->toBe(0.0);

    $errorAgain = app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(9999, 'FLEXI-WF-001');
    expect($errorAgain)->toBeNull()
        ->and(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(1);
});

it('does not make flexi sell eligible before indonesia domestic completed', function () {
    $data = flexiWorkflowSeed();

    $eligibility = app(OmnichannelPostSellEligibility::class);
    expect($eligibility->isEligibleForPosting($data['order']->fresh()))->toBeFalse();

    $data['order']->update(['order_status' => 'SHIPPED', 'ready_to_ship_cleared_at' => now()]);
    expect($eligibility->isEligibleForPosting($data['order']->fresh()))->toBeFalse();

    Http::fake(function (\Illuminate\Http\Client\Request $request) {
        $url = $request->url();
        if (str_contains($url, 'get_order_detail') && str_contains($url, 'shop_id=100')) {
            return Http::response([
                'error' => '',
                'response' => ['order_list' => [['order_sn' => 'FLEXI-WF-001', 'order_status' => 'COMPLETED']]],
            ]);
        }

        return Http::response([], 404);
    });

    // Completed: no longer waiting for the order, but still for Shopee's rupiah escrow amount.
    $data['order']->update(['order_status' => 'COMPLETED']);
    expect($eligibility->isEligibleForPosting($data['order']->fresh()))->toBeFalse()
        ->and($eligibility->rejectReason($data['order']->fresh()))->toBe(OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW);
});

it('posts the flexi sell from staging with the rupiah escrow amount after move and completed', function () {
    $data = flexiWorkflowSeed();

    app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(9999, 'FLEXI-WF-001');

    Http::fake(function (\Illuminate\Http\Client\Request $request) {
        $url = $request->url();
        if (str_contains($url, 'get_order_detail') && str_contains($url, 'shop_id=100')) {
            return Http::response([
                'error' => '',
                'response' => ['order_list' => [['order_sn' => 'FLEXI-WF-001', 'order_status' => 'COMPLETED']]],
            ]);
        }

        if (str_contains($url, 'get_order_detail')) {
            return Http::response(['error' => '', 'response' => ['order_list' => [[
                'order_sn' => 'FLEXI-WF-001',
                'order_status' => 'COMPLETED',
                'currency' => 'MYR',
                'total_amount' => 45.80,
                'item_list' => [['model_sku' => 'SKU-FLEXI-FLOW', 'model_quantity_purchased' => 2, 'model_discounted_price' => 22.90]],
            ]]]]);
        }
        if (str_contains($url, 'get_escrow_detail')) {
            return Http::response(['error' => '', 'response' => ['order_income' => [
                'pri_currency' => 'IDR', 'aff_currency' => 'MYR', 'escrow_amount' => 38.10, 'escrow_amount_pri' => 141000,
            ]]]);
        }

        return Http::response([], 404);
    });

    $data['order']->update(['order_status' => 'COMPLETED']);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($data['order']->fresh(), false);

    expect($result['posted'])->toBeTrue();

    $sell = Transaction::query()
        ->where('type', Transaction::TYPE_SELL)
        ->where('invoice', 'SPMY-FLEXI-WF-001')
        ->first();

    expect($sell)->not->toBeNull()
        ->and((int) $sell->sender_id)->toBe($data['staging']->id)
        ->and(abs((float) $sell->total))->toBe(141000.0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $data['staging']->id)
            ->where('item_id', $data['item']->id)
            ->value('quantity'))->toBe(10.0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $data['pickup']->id)
            ->where('item_id', $data['item']->id)
            ->value('quantity'))->toBe(8.0)
        ->and((float) WarehouseItem::query()
            ->where('warehouse_id', $data['staging']->id)
            ->where('item_id', $data['item']->id)
            ->value('on_order'))->toBe(0.0);
});

it('keeps domestic shopee indonesia on_order reservation on enrich', function () {
    $pickup = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'SKU-DOM-ON', 'shopee_item_id' => 1, 'shopee_model_id' => 2]);
    WarehouseItem::create([
        'warehouse_id' => $pickup->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'DOM-ON-001',
        'shop_ref' => '42',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(
        42,
        'DOM-ON-001',
        'READY_TO_SHIP',
        [
            'item_list' => [
                [
                    'model_sku' => 'SKU-DOM-ON',
                    'item_id' => 1,
                    'model_id' => 2,
                    'model_quantity_purchased' => 1,
                ],
            ],
        ],
        null,
        $pickup->id,
    );

    expect((float) WarehouseItem::query()
        ->where('warehouse_id', $pickup->id)
        ->where('item_id', $item->id)
        ->value('on_order'))->toBe(1.0)
        ->and(Transaction::query()->where('type', Transaction::TYPE_MOVE)->count())->toBe(0);
});
