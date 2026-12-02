<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeStockOpenApiService;
use App\Services\TikTokShop\TikTokShopOAuthService;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-key',
        'marketplace.listing_push.allowlist_item_ids' => [],
    ]);
});

function seedTxListingUser(): User
{
    User::factory()->create();
    $user = User::factory()->create();
    Permission::firstOrCreate(['name' => 'transactions-show']);
    $user->givePermissionTo(['transactions-show', 'omnichannel-listing-push']);

    return $user;
}

function seedTxListingWarehousePair(): array
{
    $sender = Addrbook::factory()->warehouse()->create(['name' => 'WH Sender Map']);
    $receiver = Addrbook::factory()->warehouse()->create(['name' => 'WH Receiver Map']);
    $customer = Addrbook::factory()->customer()->create();

    $item = Item::factory()->create([
        'code' => 'TX-LST-1',
        'shopee_item_id' => 88010,
        'shopee_model_id' => 99010,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $sender->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 0,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $receiver->id,
        'item_id' => $item->id,
        'quantity' => 15,
        'on_order' => 0,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '7010',
        'platform_location_id' => 'IDS',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $sender->id,
    ]);
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '7011',
        'platform_location_id' => 'IDR',
        'platform_warehouse_id' => '1',
        'warehouse_id' => $receiver->id,
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeStockOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_stock',
            'name' => 'Shopee Stock OAuth',
            'value' => [
                'access_token' => 'token',
                'refresh_token' => 'refresh',
                'shop_id' => 7010,
                'expires_at' => now()->addHours(4)->toIso8601String(),
            ],
        ]
    );

    return compact('sender', 'receiver', 'customer', 'item');
}

function seedTxListingDetail(Transaction $transaction, Item $item): void
{
    $transaction->details()->create([
        'date' => $transaction->date,
        'transaction_type' => (int) $transaction->type,
        'sender_id' => $transaction->sender_id,
        'receiver_id' => $transaction->receiver_id,
        'item_id' => $item->id,
        'quantity' => 2,
        'price' => 1000,
        'discount' => 0,
        'total' => 2000,
    ]);
}

function fakeShopeeListingHttp(): void
{
    Http::fake([
        '*product/update_stock*' => Http::response([
            'error' => '',
            'message' => '',
            'response' => ['failure_list' => []],
        ], 200),
        '*get_model_list*' => Http::response([
            'error' => '',
            'response' => ['model' => [['stock_info_v2' => ['summary_info' => ['total_available_stock' => 5]]]]],
        ], 200),
    ]);
}

function fakeTikTokListingHttp(): void
{
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.api_base_url' => 'https://open-api.tiktokglobalshop.com',
        'tiktok_shop.product_api_version' => '202502',
        'tiktok_shop.inventory_api_version' => '202309',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => TikTokShopOAuthService::OAUTH_SETTING_SLUG],
        [
            'group' => 'tiktok_shop',
            'name' => 'TikTok Shop OAuth',
            'value' => [
                'access_token' => 'live-access-token',
                'refresh_token' => 'refresh-token',
                'expires_at' => now()->addHours(4)->toIso8601String(),
            ],
        ]
    );

    Http::fake([
        'https://open-api.tiktokglobalshop.com/product/202309/products/*/inventory/update*' => Http::response([
            'code' => 0,
            'message' => 'Success',
            'data' => [],
        ], 200),
    ]);
}

function seedTxListingTikTokMapping(array $fixture): void
{
    $fixture['item']->update([
        'tiktok_shop_product_id' => 'prod-tx-list',
        'tiktok_shop_sku_id' => 'sku-tx-list',
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        'shop_ref' => 'tts-shop',
        'shop_cipher' => 'cipher-tx',
        'platform_warehouse_id' => 'wh-tts-1',
        'warehouse_id' => $fixture['sender']->id,
        'commerce_platform' => 'TOKOPEDIA',
    ]);
}

describe('transaction marketplace listing sync UI', function () {
    it('shows one push button for manual sell with mapped sender warehouse', function () {
        $fixture = seedTxListingWarehousePair();
        $user = seedTxListingUser();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->get(route('transactions.show', $transaction))
            ->assertSuccessful()
            ->assertSee('data-testid="tx-marketplace-listing-sync"', false)
            ->assertSee('WH Sender Map', false)
            ->assertSee('Push Shopee', false)
            ->assertSee('data-testid="tx-marketplace-listing-push-1-shopee"', false);
    });

    it('hides marketplace listing sync for jubelio cron submit_type', function () {
        $fixture = seedTxListingWarehousePair();
        $user = seedTxListingUser();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        $html = actingAs($user)
            ->get(route('transactions.show', $transaction))
            ->assertSuccessful()
            ->getContent();

        expect($html)->not->toContain('tx-marketplace-listing-sync');
    });

    it('shows two push buttons for manual move with both warehouses mapped', function () {
        $fixture = seedTxListingWarehousePair();
        $user = seedTxListingUser();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_MOVE,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['receiver']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->get(route('transactions.show', $transaction))
            ->assertSuccessful()
            ->assertSee('data-testid="tx-marketplace-listing-push-1-shopee"', false)
            ->assertSee('data-testid="tx-marketplace-listing-push-2-shopee"', false);
    });
});

describe('transaction marketplace listing sync POST', function () {
    it('pushes sell lines without pilot allowlist via shopee http without changing warehouse_item', function () {
        $fixture = seedTxListingWarehousePair();
        config(['marketplace.listing_push.allowlist_item_ids' => [999_999]]);
        $user = seedTxListingUser();
        fakeShopeeListingHttp();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'invoice' => 'INV-LST-SELL',
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        $before = (int) WarehouseItem::query()
            ->where('warehouse_id', $fixture['sender']->id)
            ->where('item_id', $fixture['item']->id)
            ->value('quantity');

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), [
                'side' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        expect((int) WarehouseItem::query()
            ->where('warehouse_id', $fixture['sender']->id)
            ->where('item_id', $fixture['item']->id)
            ->value('quantity'))->toBe($before);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'update_stock'));

        expect(MarketplaceListingStockPush::query()
            ->where('item_id', $fixture['item']->id)
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->where('outcome', 'success')
            ->exists())->toBeTrue();
    });

    it('pushes buy receiver side without pilot allowlist', function () {
        $fixture = seedTxListingWarehousePair();
        config(['marketplace.listing_push.allowlist_item_ids' => []]);
        $user = seedTxListingUser();
        fakeShopeeListingHttp();

        $supplier = Addrbook::factory()->supplier()->create();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_BUY,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'sender_id' => $supplier->id,
            'receiver_id' => $fixture['receiver']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), ['side' => 2])
            ->assertRedirect()
            ->assertSessionHas('success');

        expect(MarketplaceListingStockPush::query()
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->where('outcome', 'success')
            ->exists())->toBeTrue();
    });

    it('pushes move sender and receiver sides independently without pilot allowlist', function () {
        $fixture = seedTxListingWarehousePair();
        config(['marketplace.listing_push.allowlist_item_ids' => [999_999]]);
        $user = seedTxListingUser();
        fakeShopeeListingHttp();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_MOVE,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['receiver']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), ['side' => 1])
            ->assertSessionHas('success');

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), ['side' => 2])
            ->assertSessionHas('success');

        $rows = MarketplaceListingStockPush::query()
            ->where('item_id', $fixture['item']->id)
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->where('outcome', 'success')
            ->count();

        expect($rows)->toBeGreaterThanOrEqual(2);
    });

    it('pushes tiktok listing inventory when mapped without changing warehouse_item', function () {
        $fixture = seedTxListingWarehousePair();
        seedTxListingTikTokMapping($fixture);
        $user = seedTxListingUser();
        fakeShopeeListingHttp();
        fakeTikTokListingHttp();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        $before = (int) WarehouseItem::query()
            ->where('warehouse_id', $fixture['sender']->id)
            ->where('item_id', $fixture['item']->id)
            ->value('quantity');

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), ['side' => 1])
            ->assertRedirect()
            ->assertSessionHas('success');

        expect((int) WarehouseItem::query()
            ->where('warehouse_id', $fixture['sender']->id)
            ->where('item_id', $fixture['item']->id)
            ->value('quantity'))->toBe($before);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'inventory/update'));

        expect(MarketplaceListingStockPush::query()
            ->where('item_id', $fixture['item']->id)
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_TIKTOK)
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->where('outcome', 'success')
            ->exists())->toBeTrue();
    });

    it('persists error_message when shopee listing push fails', function () {
        $fixture = seedTxListingWarehousePair();
        $user = seedTxListingUser();

        Http::fake([
            '*product/update_stock*' => Http::response(['error' => 'error_invalid_stock'], 200),
            '*get_model_list*' => Http::response([
                'error' => '',
                'response' => ['model' => [['stock_info_v2' => ['summary_info' => ['total_available_stock' => 5]]]]],
            ], 200),
        ]);

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'invoice' => 'INV-LST-FAIL',
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), [
                'side' => 1,
                'channel' => 'shopee',
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $row = MarketplaceListingStockPush::query()
            ->where('item_id', $fixture['item']->id)
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_SHOPEE)
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->where('outcome', 'failed')
            ->first();

        expect($row)->not->toBeNull()
            ->and($row->error_message)->not->toBeNull()
            ->and($row->error_message)->not->toBe('');
    });

    it('retries only shopee channel without touching tiktok mapping', function () {
        $fixture = seedTxListingWarehousePair();
        seedTxListingTikTokMapping($fixture);
        $user = seedTxListingUser();
        fakeShopeeListingHttp();
        fakeTikTokListingHttp();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), [
                'side' => 1,
                'channel' => 'shopee',
            ])
            ->assertSessionHas('success');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'update_stock'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'inventory/update'));

        expect(MarketplaceListingStockPush::query()
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_TIKTOK)
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->exists())->toBeFalse();
    });

    it('shows failed status and retry label on transaction show after failed push', function () {
        $fixture = seedTxListingWarehousePair();
        $user = seedTxListingUser();

        MarketplaceListingStockPush::query()->create([
            'item_id' => $fixture['item']->id,
            'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
            'shop_ref' => '7010',
            'platform_location_id' => 'IDS',
            'trigger' => MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL,
            'idempotency_key' => 'test-fail-ui-'.uniqid(),
            'order_ref' => 'INV-UI-FAIL',
            'requested_qty' => 10,
            'outcome' => 'failed',
            'error_message' => 'Shopee update_stock rejected.',
        ]);

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'invoice' => 'INV-UI-FAIL',
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->get(route('transactions.show', $transaction))
            ->assertSuccessful()
            ->assertSee('data-testid="tx-marketplace-listing-status-1-shopee"', false)
            ->assertSee('failed', false)
            ->assertSee('Shopee update_stock rejected.', false)
            ->assertSee('Retry Shopee', false);
    });
});