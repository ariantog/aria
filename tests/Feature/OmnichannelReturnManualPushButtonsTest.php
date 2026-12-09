<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceListingStockPush;
use App\Models\OmnichannelReturnJubelioStockPush;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\JubelioService;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Models\MarketplaceWebhookEvent;
use App\Services\Marketplace\OmnichannelReturnManualAllChannelsListingPush;
use App\Services\Marketplace\OmnichannelReturnManualJubelioStockPush;
use App\Services\Marketplace\OmnichannelReturnManualMarketplaceListingPush;
use App\Services\Marketplace\OmnichannelReturnManualShopeeListingPush;
use App\Services\Shopee\ShopeeListingStockReader;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Mockery\MockInterface;
use App\Services\Shopee\ShopeeListingStockWriter;
use Illuminate\Support\Facades\Http;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'services.jubelio.active' => true,
    ]);
});

function omnichannelOrdersSuperadmin(): User
{
    return User::query()->find(1) ?? User::factory()->create(['id' => 1]);
}

function seedReturnPushButtonsFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'RET-PUSH-SKU',
        'jubelio_item_id' => 50001,
        'shopee_item_id' => 88011,
        'shopee_model_id' => 99011,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 12,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 3,
        'jubelio_store_name' => 'Online',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'BSD Online',
        'bin_id' => 1,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 8011,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Online',
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '8011',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $warehouse->id,
    ]);

    $returnTxn = Transaction::factory()->create([
        'type' => Transaction::TYPE_RETURN,
        'invoice' => 'RT-RETPUSH',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $customer->id,
        'receiver_id' => $warehouse->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_RETURN, 50000),
    ]);
    $returnTxn->details()->create([
        'date' => $returnTxn->date,
        'transaction_type' => Transaction::TYPE_RETURN,
        'sender_id' => $customer->id,
        'receiver_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 1,
        'price' => 50000,
        'discount' => 0,
        'total' => 50000,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RETPUSH',
        'shop_ref' => '8011',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_return_transaction_id' => $returnTxn->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 8011,
        'external_order_sn' => 'RETPUSH',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                ['sku' => 'RET-PUSH-SKU', 'qty' => 1, 'amount' => 50000],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'customer', 'item', 'order', 'returnTxn');
}

function fakeJubelioTokenForReturnPush(): void
{
    config([
        'services.jubelio.url' => 'https://api.jubelio.com/login',
        'services.jubelio.email' => 'test@example.com',
        'services.jubelio.password' => 'secret',
        'services.jubelio.verify_ssl' => false,
    ]);

    Setting::create([
        'group' => 'Jubelio',
        'name' => 'Jubelio Token',
        'slug' => JubelioService::TOKEN_SETTING_SLUG,
        'value' => [
            'token' => 'test-token',
            'expires_at' => now()->addHours(5)->toDateTimeString(),
        ],
    ]);
}

it('jubelio manual push returns warning when integration inactive', function () {
    config(['services.jubelio.active' => false]);
    $fixture = seedReturnPushButtonsFixture();

    $stats = app(OmnichannelReturnManualJubelioStockPush::class)->push($fixture['order']);

    expect($stats['inactive'] ?? false)->toBeTrue()
        ->and($stats['pushed'])->toBe(0);

    expect(OmnichannelReturnJubelioStockPush::query()
        ->where('marketplace_channel_order_id', $fixture['order']->id)
        ->where('outcome', 'warning')
        ->exists())->toBeTrue();

    actingAs(omnichannelOrdersSuperadmin())
        ->post(route('omnichannel.returns.push-jubelio-stock', $fixture['order']))
        ->assertRedirect()
        ->assertSessionHas('warning');
});

it('jubelio push route requires omnichannel orders permission', function () {
    $fixture = seedReturnPushButtonsFixture();
    $user = User::factory()->create();

    actingAs($user)
        ->post(route('omnichannel.returns.push-jubelio-stock', $fixture['order']))
        ->assertForbidden();
});

it('jubelio manual push adjusts receiver stock on posted return', function () {
    fakeJubelioTokenForReturnPush();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response([
            'item_adj_id' => 99221,
        ], 200),
    ]);

    $fixture = seedReturnPushButtonsFixture();
    $user = omnichannelOrdersSuperadmin();

    actingAs($user);
    $stats = app(OmnichannelReturnManualJubelioStockPush::class)->push($fixture['order']);

    expect($stats['pushed'])->toBe(1)
        ->and($stats['errors'])->toBe([]);

    expect((int) $fixture['returnTxn']->fresh()->b_submit_by)->toBe(1);
});

it('marketplace listing manual push sends shopee sellable for line skus', function () {
    $fixture = seedReturnPushButtonsFixture();

    Http::fake([
        '*' => Http::response(['response' => []], 200),
    ]);

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(7);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->once()
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $stats = app(OmnichannelReturnManualMarketplaceListingPush::class)->push($fixture['order']);

    expect($stats['pushed'])->toBe(1)
        ->and($stats['errors'])->toBe([]);

    expect(MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_MARKETPLACE)
        ->where('outcome', 'success')
        ->exists())->toBeTrue();
});

it('return listing canPush checks do not call live TikTok order detail API', function () {
    config(['marketplace.post_sell.fetch_tiktok_lines_on_post' => true]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop_ref' => 'tik-ret-shop',
        'platform_location_id' => 'loc-1',
        'platform_warehouse_id' => 'wh-1',
        'warehouse_id' => $warehouse->id,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TT-RET-NO-LIVE',
        'shop_ref' => 'tik-ret-shop',
        'order_status' => 'CANCEL',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'TT-RET-NO-LIVE',
        'shop_ref' => 'tik-ret-shop',
        'idempotency_key' => 'tt-ret-canpush-no-live',
        'event_type' => 'order_status_change',
        'payload' => [
            'data' => [
                'order_id' => 'TT-RET-NO-LIVE',
                'line_items' => [[
                    'seller_sku' => 'RET-PUSH-SKU',
                    'quantity' => 1,
                    'product_id' => 'PROD-1',
                    'sku_id' => 'SKU-1',
                ]],
            ],
        ],
        'received_at' => now(),
    ]);

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('getOrderDetail');
    });

    expect(app(OmnichannelReturnManualAllChannelsListingPush::class)->canPush($order))->toBeTrue()
        ->and(app(OmnichannelReturnManualMarketplaceListingPush::class)->canPush($order))->toBeTrue()
        ->and(app(OmnichannelReturnManualShopeeListingPush::class)->canPush($order))->toBeFalse();
});

it('returns index shows jubelio and marketplace listing push buttons when eligible', function () {
    $fixture = seedReturnPushButtonsFixture();

    actingAs(omnichannelOrdersSuperadmin())
        ->get(route('omnichannel.returns.index', ['status' => 'all']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-push-jubelio-stock-'.$fixture['order']->id.'"', false)
        ->assertSee('data-testid="omnichannel-returns-push-marketplace-listing-'.$fixture['order']->id.'"', false);
});

it('marketplace listing push route flashes success', function () {
    $fixture = seedReturnPushButtonsFixture();

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    actingAs(omnichannelOrdersSuperadmin())
        ->post(route('omnichannel.returns.push-marketplace-listing', $fixture['order']))
        ->assertRedirect()
        ->assertSessionHas('success');
});

it('records failed jubelio push and shows retry hint on returns index', function () {
    fakeJubelioTokenForReturnPush();
    Http::fake([
        'https://api2.jubelio.com/inventory/adjustments/warehouse' => Http::response([
            'message' => 'stock adjustment rejected',
        ], 200),
    ]);

    $fixture = seedReturnPushButtonsFixture();

    actingAs(omnichannelOrdersSuperadmin());
    $stats = app(OmnichannelReturnManualJubelioStockPush::class)->push($fixture['order']);

    expect($stats['pushed'])->toBe(0)
        ->and($stats['errors'])->not->toBe([]);

    $audit = OmnichannelReturnJubelioStockPush::query()
        ->where('marketplace_channel_order_id', $fixture['order']->id)
        ->where('return_transaction_id', $fixture['returnTxn']->id)
        ->where('outcome', 'failed')
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->error_message)->not->toBe('');

    actingAs(omnichannelOrdersSuperadmin())
        ->get(route('omnichannel.returns.index', ['status' => 'all']))
        ->assertOk()
        ->assertSee('Retry Jubelio stock', false)
        ->assertSee('data-testid="omnichannel-returns-jubelio-stock-error-'.$fixture['order']->id.'"', false)
        ->assertSee('stock adjustment rejected', false);
});

it('records failed marketplace listing push and shows retry hint on returns index', function () {
    $fixture = seedReturnPushButtonsFixture();

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(3);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->once()
            ->andReturn([
                'ok' => false,
                'http_status' => 400,
                'snippet' => 'bad request',
                'error' => 'Shopee rejected qty',
            ]);
    });

    actingAs(omnichannelOrdersSuperadmin())
        ->post(route('omnichannel.returns.push-marketplace-listing', $fixture['order']))
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_MARKETPLACE)
        ->where('outcome', 'failed')
        ->where('error_message', 'like', '%Shopee rejected%')
        ->exists())->toBeTrue();

    actingAs(omnichannelOrdersSuperadmin())
        ->get(route('omnichannel.returns.index', ['status' => 'all']))
        ->assertOk()
        ->assertSee('Retry marketplace listing', false)
        ->assertSee('data-testid="omnichannel-returns-marketplace-listing-error-'.$fixture['order']->id.'"', false)
        ->assertSee('Shopee rejected qty', false);
});