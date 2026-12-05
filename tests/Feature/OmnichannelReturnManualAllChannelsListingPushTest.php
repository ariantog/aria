<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelReturnManualAllChannelsListingPush;
use App\Services\Shopee\ShopeeListingStockReader;
use App\Services\Shopee\ShopeeListingStockWriter;
use App\Services\Marketplace\TikTokListingStockWriter;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.listing_push.allowlist_item_ids' => [999_999],
        'marketplace.listing_push.return_listing_sync' => false,
    ]);
});

function seedManualAllChannelsReturnPush(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'MAN-ALLCH-M',
        'shopee_item_id' => 88020,
        'shopee_model_id' => 99020,
        'tiktok_shop_product_id' => 'ttp-man',
        'tiktok_shop_sku_id' => 'tts-man',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 9,
        'on_order' => 0,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 7020,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Online',
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '7020',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $warehouse->id,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop_ref' => 'tt-man',
        'shop_cipher' => 'cipher-man',
        'platform_warehouse_id' => 'wh-man',
        'warehouse_id' => $warehouse->id,
    ]);

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-MANALL',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 50000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'MANALL',
        'shop_ref' => '7020',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $sell->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 7020,
        'external_order_sn' => 'MANALL',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                ['sku' => 'MAN-ALLCH-M', 'qty' => 1, 'amount' => 50000],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'item', 'order');
}

it('manual all channels listing push bypasses pilot allowlist', function () {
    $fixture = seedManualAllChannelsReturnPush();

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->once()
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $this->mock(TikTokListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushSellable')
            ->once()
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $stats = app(OmnichannelReturnManualAllChannelsListingPush::class)->push($fixture['order']);

    expect($stats['pushed'])->toBe(2)
        ->and($stats['errors'])->toBe([]);

    expect(MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_ALL_CHANNELS)
        ->where('outcome', 'success')
        ->count())->toBe(2);

    expect((int) WarehouseItem::query()
        ->where('warehouse_id', $fixture['warehouse']->id)
        ->where('item_id', $fixture['item']->id)
        ->value('quantity'))->toBe(9);
});

it('returns controller push all channels listing route flashes pushed counts', function () {
    $user = User::factory()->create(['id' => 1]);
    $fixture = seedManualAllChannelsReturnPush();

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $this->mock(TikTokListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushSellable')
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $response = actingAs($user)
        ->post(route('omnichannel.returns.push-all-channels-listing', $fixture['order']));

    $response->assertRedirect()
        ->assertSessionHas('success');

    expect($response->getSession()->get('success'))->toContain('pushed');
});

it('shows push all channels listing button on returns index for eligible row', function () {
    $user = User::factory()->create(['id' => 1]);
    $fixture = seedManualAllChannelsReturnPush();

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'all']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-push-all-channels-listing-'.$fixture['order']->id.'"', false);
});