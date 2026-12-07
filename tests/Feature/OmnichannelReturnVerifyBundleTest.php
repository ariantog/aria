<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceOrderShadow;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelReturnVerifyBundleSettings;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Shopee\ShopeeListingStockReader;
use App\Services\Shopee\ShopeeListingStockWriter;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.listing_push.allowlist_item_ids' => [999_999],
        'marketplace.listing_push.return_listing_sync' => false,
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.max_age_days' => 30,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
});

function seedReturnVerifyBundleFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'BNDL-RET-M',
        'price' => 50000,
        'shopee_item_id' => 88030,
        'shopee_model_id' => 99030,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 4,
        'on_order' => 0,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 7030,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Online',
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '7030',
        (int) $warehouse->id,
        (int) $customer->id,
        [
            'platform_location_id' => 'IDZ',
            'platform_warehouse_id' => '1',
        ],
    );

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
        'invoice' => 'SP-BNDLRET',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 50000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BNDLRET',
        'shop_ref' => '7030',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $sell->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 7030,
        'external_order_sn' => 'BNDLRET',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'BNDL-RET-M',
                'qty' => 1,
                'amount' => 50000,
                'shopee_item_id' => 88030,
                'shopee_model_id' => 99030,
            ]],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'customer', 'item', 'order', 'sell');
}

it('verify bundle posts return then pushes all channel listing when toggle on', function () {
    $user = User::factory()->create(['id' => 1]);
    $fixture = seedReturnVerifyBundleFixture();

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_RETURN_VERIFY_BUNDLE_POST_AND_LISTING,
        '1',
    );

    expect(app(OmnichannelReturnVerifyBundleSettings::class)->bundleEnabled())->toBeTrue();

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->once()
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $response = actingAs($user)
        ->post(route('omnichannel.returns.verify', $fixture['order']));

    $response->assertRedirect();
    expect($response->getSession()->has('success') || $response->getSession()->has('warning'))
        ->toBeTrue('flash: '.json_encode($response->getSession()->all()));

    expect(Transaction::query()->where('type', Transaction::TYPE_RETURN)->exists())->toBeTrue()
        ->and((int) WarehouseItem::query()
            ->where('warehouse_id', $fixture['warehouse']->id)
            ->where('item_id', $fixture['item']->id)
            ->value('quantity'))->toBe(5);

    expect(MarketplaceListingStockPush::query()
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_ALL_CHANNELS)
        ->where('outcome', 'success')
        ->exists())->toBeTrue();
});

it('verify without listing toggle still posts return when OMNICHANNEL_POST_RETURNS is false', function () {
    config(['marketplace.post_return.enabled' => false]);

    $user = User::factory()->create(['id' => 1]);
    $fixture = seedReturnVerifyBundleFixture();

    expect(app(OmnichannelReturnVerifyBundleSettings::class)->bundleEnabled())->toBeFalse();

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $fixture['order']))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(Transaction::query()->where('type', Transaction::TYPE_RETURN)->exists())->toBeTrue()
        ->and((int) WarehouseItem::query()
            ->where('warehouse_id', $fixture['warehouse']->id)
            ->where('item_id', $fixture['item']->id)
            ->value('quantity'))->toBe(5);
});

it('saves return verify bundle toggle from fulfillment settings', function () {
    $user = User::factory()->create(['id' => 1]);

    $this->actingAs($user)
        ->post(route('omnichannel.settings.return-verify-bundle.update'), [
            'return_verify_bundle_post_and_listing' => '1',
        ])
        ->assertRedirect(route('omnichannel.settings.index', ['tab' => 'fulfillment']));

    expect(app(OmnichannelSettingStore::class)->getString(
        OmnichannelSettingStore::KEY_RETURN_VERIFY_BUNDLE_POST_AND_LISTING,
    ))->toBe('1')
        ->and(app(OmnichannelReturnVerifyBundleSettings::class)->bundleEnabled())->toBeTrue();
});