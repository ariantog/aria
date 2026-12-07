<?php

use App\Jobs\PersistShopeePushInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Shopeesync;
use App\Models\Jubeliosync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelReturnShopeeListingCorrector;
use App\Services\Marketplace\OmnichannelReturnVerifyBundleSettings;
use App\Services\Marketplace\OmnichannelReturnVerifyListingPush;
use App\Services\Shopee\ShopeeListingStockReader;
use App\Services\Shopee\ShopeeListingStockWriter;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.listing_push.return_listing_sync' => false,
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
    ]);
});

function seedReturnListingPilotItem(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'LST-PILOT-M',
        'shopee_item_id' => 88001,
        'shopee_model_id' => 99001,
        'tiktok_shop_product_id' => 'tp1',
        'tiktok_shop_sku_id' => 'tsk1',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 12,
        'on_order' => 2,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 7001,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Online',
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '7001',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop_ref' => 'tt-shop-1',
        'shop_cipher' => 'cipher-1',
        'platform_warehouse_id' => 'wh-9',
        'warehouse_id' => $warehouse->id,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-LSTRET',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 50000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'LSTRET',
        'shop_ref' => '7001',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $sell->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    return compact('warehouse', 'customer', 'item', 'order', 'sell');
}

it('shopee return webhook listing correct pushes linked sku without stock push item allowlist', function () {
    $fixture = seedReturnListingPilotItem();
    config(['marketplace.listing_push.return_listing_sync' => true]);

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $whRow = WarehouseItem::query()
        ->where('item_id', $fixture['item']->id)
        ->where('warehouse_id', $fixture['warehouse']->id)
        ->first();

    $beforeQty = (int) $whRow->quantity;
    $beforeOnOrder = (int) $whRow->on_order;

    $payload = [
        'code' => 3,
        'shop_id' => 7001,
        'data' => [
            'ordersn' => 'LSTRET',
            'status' => 'TO_RETURN',
            'item_list' => [
                [
                    'model_sku' => 'LST-PILOT-M',
                    'model_quantity_purchased' => 1,
                ],
            ],
        ],
    ];

    $stats = app(OmnichannelReturnShopeeListingCorrector::class)->applyFromPush($payload);

    expect($stats['pushed'])->toBeGreaterThanOrEqual(1);

    $whRow->refresh();
    expect((int) $whRow->quantity)->toBe($beforeQty)
        ->and((int) $whRow->on_order)->toBe($beforeOnOrder);

    expect(MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_WEBHOPEE_CORRECT)
        ->where('outcome', 'success')
        ->exists())->toBeTrue();
});

it('queues return listing correction from persist shopee push job', function () {
    $fixture = seedReturnListingPilotItem();
    config(['marketplace.listing_push.return_listing_sync' => true]);

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $job = new PersistShopeePushInboxJob([
        'code' => 3,
        'shop_id' => 7001,
        'data' => [
            'ordersn' => 'LSTRET',
            'status' => 'TO_RETURN',
            'item_list' => [
                ['model_sku' => 'LST-PILOT-M', 'model_quantity_purchased' => 1],
            ],
        ],
    ]);

    $job->handle(
        app(\App\Services\Marketplace\ShopeeOrderStatusIngest::class),
        app(\App\Services\Marketplace\MarketplaceWebhookRecorder::class),
        app(\App\Services\Marketplace\MarketplaceWebhookStatusPresenter::class),
        app(\App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator::class),
        app(OmnichannelReturnShopeeListingCorrector::class),
        app(\App\Services\Marketplace\ShopeeFlexiEscrowSellPoster::class),
        app(\App\Services\Marketplace\ShopeeSyncInvoicePrefix::class),
    );

    expect(MarketplaceListingStockPush::query()
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_WEBHOPEE_CORRECT)
        ->exists())->toBeTrue();
});

it('verify with listing sync pushes shopee listing and posts return when enabled', function () {
    $user = User::factory()->create(['id' => 1]);
    $fixture = seedReturnListingPilotItem();

    config([
        'marketplace.listing_push.return_listing_sync' => true,
        'marketplace.post_return.require_physical_verify' => true,
    ]);

    \App\Models\MarketplaceOrderShadow::create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 7001,
        'external_order_sn' => 'LSTRET',
        'channel_status' => 'TO_RETURN',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'LST-PILOT-M',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88001,
                    'shopee_model_id' => 99001,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $response = actingAs($user)
        ->post(route('omnichannel.returns.verify', $fixture['order']));

    $response->assertRedirect();
    expect($response->getSession()->has('success') || $response->getSession()->has('warning'))
        ->toBeTrue('flash: '.json_encode($response->getSession()->all()));

    expect(Transaction::query()->where('invoice', 'RT-SP-LSTRET')->exists())->toBeTrue();

    expect(MarketplaceListingStockPush::query()
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_VERIFY_ALL_CHANNELS)
        ->where('channel', 'shopee')
        ->where('outcome', 'success')
        ->exists())->toBeTrue();
});

it('verify controller chains listing push messaging when flag on', function () {
    $user = User::factory()->create(['id' => 1]);
    $fixture = seedReturnListingPilotItem();

    config(['marketplace.listing_push.return_listing_sync' => true]);

    \App\Models\MarketplaceOrderShadow::create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 7001,
        'external_order_sn' => 'LSTRET',
        'channel_status' => 'TO_RETURN',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [['sku' => 'LST-PILOT-M', 'qty' => 1, 'amount' => 50000]],
        ],
        'last_event_at' => now(),
    ]);

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $response = actingAs($user)
        ->post(route('omnichannel.returns.verify', $fixture['order']));

    $response->assertRedirect();
    expect($response->getSession()->has('success') || $response->getSession()->has('warning'))
        ->toBeTrue('flash: '.json_encode($response->getSession()->all()));
});

describe('automatic Shopee return listing defaults off', function () {
    it('keeps auto listing off without env flag or fulfillment UI toggle', function () {
        $settings = app(OmnichannelReturnVerifyBundleSettings::class);

        expect(config('marketplace.listing_push.return_listing_sync'))->toBeFalse()
            ->and($settings->bundleEnabled())->toBeFalse()
            ->and($settings->autoListingEnabled())->toBeFalse()
            ->and(app(OmnichannelReturnShopeeListingCorrector::class)->enabled())->toBeFalse()
            ->and(app(OmnichannelReturnVerifyListingPush::class)->verifyPushEnabled())->toBeFalse();
    });

    it('no-ops shopee TO_RETURN code 3 webhook listing correct when auto listing is off', function () {
        $this->mock(MarketplaceListingStockPusher::class, function ($mock) {
            $mock->shouldNotReceive('pushShopeeShopSellableForItem');
        });

        $payload = [
            'code' => 3,
            'shop_id' => 7001,
            'data' => [
                'ordersn' => 'DEFOFF-RET',
                'status' => 'TO_RETURN',
                'item_list' => [
                    ['model_sku' => 'ANY-SKU', 'model_quantity_purchased' => 1],
                ],
            ],
        ];

        $stats = app(OmnichannelReturnShopeeListingCorrector::class)->applyFromPush($payload);

        expect($stats)->toBe(['pushed' => 0, 'skipped' => 0, 'errors' => []]);
    });

    it('verify HTTP posts RETURN but does not invoke listing stock pusher when auto listing is off', function () {
        $user = User::factory()->create(['id' => 1]);
        $fixture = seedReturnListingPilotItem();

        \App\Models\MarketplaceOrderShadow::create([
            'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'shop_id' => 7001,
            'external_order_sn' => 'LSTRET',
            'channel_status' => 'TO_RETURN',
            'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
            'line_summary' => [
                'lines' => [[
                    'sku' => 'LST-PILOT-M',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88001,
                    'shopee_model_id' => 99001,
                ]],
            ],
            'last_event_at' => now(),
        ]);

        $this->mock(MarketplaceListingStockPusher::class, function ($mock) {
            $mock->shouldNotReceive('pushShopeeShopSellableForItem');
            $mock->shouldNotReceive('pushAllChannelsForReturnLines');
            $mock->shouldNotReceive('pushManualShopeeForReturnLines');
            $mock->shouldNotReceive('pushManualAllChannelsForReturnLines');
        });

        $response = actingAs($user)
            ->post(route('omnichannel.returns.verify', $fixture['order']));

        $response->assertRedirect();
        expect($response->getSession()->has('success') || $response->getSession()->has('warning'))
            ->toBeTrue('flash: '.json_encode($response->getSession()->all()));

        expect($fixture['order']->fresh()->return_verified_at)->not->toBeNull();
        expect(Transaction::query()->where('type', Transaction::TYPE_RETURN)->exists())->toBeTrue();
        expect(MarketplaceListingStockPush::query()->exists())->toBeFalse();
    });
});