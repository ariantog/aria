<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\TransactionMarketplaceListingSyncRun;
use App\Models\TransactionMarketplaceListingSyncRunLine;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\TransactionMarketplaceListingPush;
use App\Services\Marketplace\TransactionMarketplaceListingSyncRunRecorder;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeStockOpenApiService;
use App\Services\TikTokShop\TikTokShopOAuthService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use function Pest\Laravel\artisan;
use Spatie\Permission\Models\Permission;
use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-key',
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
    it('shows unified push button for manual sell with mapped sender warehouse', function () {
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
            ->assertSee('data-testid="tx-marketplace-listing-push-all-1"', false)
            ->assertDontSee('data-testid="tx-marketplace-listing-push-1-shopee"', false);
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

    it('shows unified push for manual buy with mapped receiver warehouse', function () {
        $fixture = seedTxListingWarehousePair();
        $user = seedTxListingUser();

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_BUY,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'sender_id' => $fixture['customer']->id,
            'receiver_id' => $fixture['receiver']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->get(route('transactions.show', $transaction))
            ->assertSuccessful()
            ->assertSee('data-testid="tx-marketplace-listing-sync"', false)
            ->assertSee('data-testid="tx-marketplace-listing-push-all-2"', false)
            ->assertDontSee('data-testid="tx-marketplace-listing-push-all-1"', false);
    });

    it('shows unified push per side for manual move with both warehouses mapped', function () {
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
            ->assertSee('data-testid="tx-marketplace-listing-push-all-1"', false)
            ->assertSee('data-testid="tx-marketplace-listing-push-all-2"', false);
    });
});

describe('transaction marketplace listing sync line cases', function () {
    it('case 1 does not call marketplace apis when no line is linked', function () {
        $fixture = seedTxListingWarehousePair();
        $user = seedTxListingUser();
        Http::fake();

        $unlinked = Item::factory()->create([
            'code' => 'TX-UNLINKED',
            'shopee_item_id' => null,
            'shopee_model_id' => null,
            'tiktok_shop_product_id' => null,
            'tiktok_shop_sku_id' => null,
        ]);

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $unlinked);

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), ['side' => 1])
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertNothingSent();

        $run = TransactionMarketplaceListingSyncRun::query()->where('transaction_id', $transaction->id)->first();
        expect($run)->not->toBeNull()
            ->and($run->outcome)->toBe(TransactionMarketplaceListingSyncRun::OUTCOME_NO_LINKED);
    });

    it('case 2 syncs only linked lines and logs skipped unlinked skus', function () {
        $fixture = seedTxListingWarehousePair();
        seedTxListingTikTokMapping($fixture);
        $user = seedTxListingUser();
        fakeShopeeListingHttp();
        fakeTikTokListingHttp();

        $unlinked = Item::factory()->create([
            'code' => 'TX-SKIP-ME',
            'shopee_item_id' => null,
            'shopee_model_id' => null,
        ]);

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'invoice' => 'INV-MIX-LINK',
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);
        seedTxListingDetail($transaction, $unlinked);

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), ['side' => 1])
            ->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, 'TX-SKIP-ME') || str_contains($msg, 'dilewati'));

        expect(MarketplaceListingStockPush::query()
            ->where('item_id', $fixture['item']->id)
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->exists())->toBeTrue();

        expect(MarketplaceListingStockPush::query()
            ->where('item_id', $unlinked->id)
            ->exists())->toBeFalse();

        $skipLine = TransactionMarketplaceListingSyncRunLine::query()
            ->where('item_id', $unlinked->id)
            ->where('outcome', TransactionMarketplaceListingSyncRunLine::OUTCOME_SKIPPED_NOT_LINKED)
            ->first();

        expect($skipLine)->not->toBeNull()
            ->and($skipLine->item_code)->toBe('TX-SKIP-ME');

        actingAs($user)
            ->get(route('transactions.show', $transaction))
            ->assertSee('data-testid="tx-marketplace-listing-skipped-unlinked-1"', false)
            ->assertSee('TX-SKIP-ME', false);
    });

    it('case 3 logs partial failure and retries failed channel only', function () {
        $fixture = seedTxListingWarehousePair();
        seedTxListingTikTokMapping($fixture);
        $user = seedTxListingUser();

        fakeTikTokListingHttp();

        Http::fake([
            '*product/update_stock*' => Http::sequence()
                ->push(['error' => 'error_invalid_stock'], 200)
                ->push([
                    'error' => '',
                    'message' => '',
                    'response' => ['failure_list' => []],
                ], 200),
            '*get_model_list*' => Http::response([
                'error' => '',
                'response' => ['model' => [['stock_info_v2' => ['summary_info' => ['total_available_stock' => 5]]]]],
            ], 200),
            'https://open-api.tiktokglobalshop.com/product/202309/products/*/inventory/update*' => Http::response([
                'code' => 0,
                'message' => 'Success',
                'data' => [],
            ], 200),
        ]);

        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
            'invoice' => 'INV-PARTIAL',
            'sender_id' => $fixture['sender']->id,
            'receiver_id' => $fixture['customer']->id,
        ]);
        seedTxListingDetail($transaction, $fixture['item']);

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), [
                'side' => 1,
                'mode' => TransactionMarketplaceListingPush::MODE_ALL,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $run = TransactionMarketplaceListingSyncRun::query()->where('transaction_id', $transaction->id)->first();
        expect($run)->not->toBeNull()
            ->and($run->outcome)->toBe(TransactionMarketplaceListingSyncRun::OUTCOME_PARTIAL);

        expect(TransactionMarketplaceListingSyncRunLine::query()
            ->where('sync_run_id', $run->id)
            ->where('channel', 'shopee')
            ->where('outcome', TransactionMarketplaceListingSyncRunLine::OUTCOME_FAILED)
            ->exists())->toBeTrue();

        actingAs($user)
            ->get(route('transactions.show', $transaction))
            ->assertSee('data-testid="tx-marketplace-listing-retry-failed-1"', false);

        $failedPairs = app(TransactionMarketplaceListingSyncRunRecorder::class)
            ->failedPairsForRetry((int) $transaction->id, 1);
        expect($failedPairs)->not->toBeEmpty();

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), [
                'side' => 1,
                'mode' => TransactionMarketplaceListingPush::MODE_FAILED_ONLY,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        expect(MarketplaceListingStockPush::query()
            ->where('item_id', $fixture['item']->id)
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_SHOPEE)
            ->where('outcome', 'success')
            ->exists())->toBeTrue();
    });
});

describe('transaction marketplace listing sync POST', function () {
    it('pushes sell lines via shopee http without changing warehouse_item', function () {
        $fixture = seedTxListingWarehousePair();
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

        actingAs($user)
            ->post(route('transactions.marketplace-listing-sync', $transaction), ['side' => 1])
            ->assertRedirect()
            ->assertSessionHas('success');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'inventory/update'));

        expect(MarketplaceListingStockPush::query()
            ->where('item_id', $fixture['item']->id)
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_TIKTOK)
            ->where('trigger', MarketplaceListingStockPusher::TRIGGER_TRANSACTION_MANUAL)
            ->where('outcome', 'success')
            ->exists())->toBeTrue();
    });

    it('shows partial panel status and retry button after failed push', function () {
        $fixture = seedTxListingWarehousePair();
        $user = seedTxListingUser();

        $run = TransactionMarketplaceListingSyncRun::query()->create([
            'transaction_id' => 0,
            'side' => 1,
            'warehouse_id' => $fixture['sender']->id,
            'outcome' => TransactionMarketplaceListingSyncRun::OUTCOME_PARTIAL,
            'summary_message' => 'Shopee update_stock rejected.',
        ]);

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

        TransactionMarketplaceListingSyncRun::query()->whereKey($run->id)->update([
            'transaction_id' => $transaction->id,
        ]);

        TransactionMarketplaceListingSyncRunLine::query()->create([
            'sync_run_id' => $run->id,
            'item_id' => $fixture['item']->id,
            'item_code' => $fixture['item']->code,
            'channel' => 'shopee',
            'outcome' => TransactionMarketplaceListingSyncRunLine::OUTCOME_FAILED,
            'detail' => 'Shopee update_stock rejected.',
        ]);

        actingAs($user)
            ->get(route('transactions.show', $transaction))
            ->assertSuccessful()
            ->assertSee('data-testid="tx-marketplace-listing-panel-status-1"', false)
            ->assertSee('partial', false)
            ->assertSee('Shopee update_stock rejected.', false)
            ->assertSee('data-testid="tx-marketplace-listing-retry-failed-1"', false);
    });
});

describe('transaction marketplace listing sync migrations', function () {
    it('runs install migration path on sqlite after dropping tables', function () {
        Schema::dropIfExists('transaction_marketplace_listing_sync_run_lines');
        Schema::dropIfExists('transaction_marketplace_listing_sync_runs');

        DB::table('migrations')->where('migration', 'like', '%210000_install_transaction_marketplace_listing_sync_runs_table%')->delete();
        DB::table('migrations')->where('migration', 'like', '%211000_ensure_txn_mp_list_sync_lines_foreign_key%')->delete();

        artisan('migrate', [
            '--path' => 'database/migrations/2026_12_05_210000_install_transaction_marketplace_listing_sync_runs_table.php',
            '--force' => true,
        ])->assertSuccessful();

        expect(Schema::hasTable('transaction_marketplace_listing_sync_runs'))->toBeTrue()
            ->and(Schema::hasTable('transaction_marketplace_listing_sync_run_lines'))->toBeTrue();

        $run = TransactionMarketplaceListingSyncRun::query()->create([
            'transaction_id' => 1,
            'side' => 1,
            'warehouse_id' => 1,
            'outcome' => TransactionMarketplaceListingSyncRun::OUTCOME_SUCCESS,
        ]);

        TransactionMarketplaceListingSyncRunLine::query()->create([
            'sync_run_id' => $run->id,
            'item_id' => 1,
            'item_code' => 'MIG-OK',
            'channel' => 'shopee',
            'outcome' => TransactionMarketplaceListingSyncRunLine::OUTCOME_SUCCESS,
        ]);

        expect(TransactionMarketplaceListingSyncRunLine::query()->count())->toBe(1);
    });
});