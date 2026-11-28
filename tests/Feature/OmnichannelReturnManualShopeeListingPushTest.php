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
use App\Services\Marketplace\OmnichannelReturnManualShopeeListingPush;
use App\Services\Shopee\ShopeeListingStockReader;
use App\Services\Shopee\ShopeeListingStockWriter;
use Illuminate\Support\Facades\Http;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.listing_push.allowlist_item_ids' => [],
        'marketplace.listing_push.return_listing_sync' => false,
    ]);
});

function seedManualShopeeReturnPush(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'MAN-SHOPEE-M',
        'shopee_item_id' => 88010,
        'shopee_model_id' => 99010,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 7010,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1,
        'shopee_warehouse_name' => 'Online',
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '7010',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $warehouse->id,
    ]);

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-MANRET',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 50000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'MANRET',
        'shop_ref' => '7010',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $sell->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 7010,
        'external_order_sn' => 'MANRET',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                ['sku' => 'MAN-SHOPEE-M', 'qty' => 1, 'amount' => 50000],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'item', 'order');
}

it('manual shopee listing push bypasses pilot allowlist', function () {
    $fixture = seedManualShopeeReturnPush();
    config(['marketplace.listing_push.allowlist_item_ids' => [999_999]]);

    Http::fake([
        '*' => Http::response(['response' => []], 200),
    ]);

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(5, 8);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->once()
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $stats = app(OmnichannelReturnManualShopeeListingPush::class)->push($fixture['order']);

    expect($stats['pushed'])->toBe(1)
        ->and($stats['errors'])->toBe([]);

    expect(MarketplaceListingStockPush::query()
        ->where('item_id', $fixture['item']->id)
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_SHOPEE)
        ->where('outcome', 'success')
        ->exists())->toBeTrue();

    expect((int) WarehouseItem::query()
        ->where('warehouse_id', $fixture['warehouse']->id)
        ->where('item_id', $fixture['item']->id)
        ->value('quantity'))->toBe(8);
});

it('returns controller push shopee listing route flashes pushed counts', function () {
    $user = User::factory()->create(['id' => 1]);
    $fixture = seedManualShopeeReturnPush();

    $this->mock(ShopeeListingStockReader::class, function ($mock) {
        $mock->shouldReceive('locationSellable')->andReturn(null);
    });

    $this->mock(ShopeeListingStockWriter::class, function ($mock) {
        $mock->shouldReceive('pushLocationStock')
            ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => 'ok', 'error' => null]);
    });

    $response = actingAs($user)
        ->post(route('omnichannel.returns.push-shopee-listing', $fixture['order']));

    $response->assertRedirect()
        ->assertSessionHas('success');

    expect($response->getSession()->get('success'))->toContain('pushed');
});

it('shows push shopee listing button on returns index for eligible shopee row', function () {
    $user = User::factory()->create(['id' => 1]);
    $fixture = seedManualShopeeReturnPush();

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'all']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-push-shopee-listing-'.$fixture['order']->id.'"', false);
});