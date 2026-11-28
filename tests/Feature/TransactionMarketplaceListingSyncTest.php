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
            ->assertSee('Push listing — WH Sender Map', false)
            ->assertSee('data-testid="tx-marketplace-listing-push-sender"', false);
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
            ->assertSee('data-testid="tx-marketplace-listing-push-sender"', false)
            ->assertSee('data-testid="tx-marketplace-listing-push-receiver"', false);
    });
});

describe('transaction marketplace listing sync POST', function () {
    it('pushes allowlisted sell lines via shopee http without changing warehouse_item', function () {
        $fixture = seedTxListingWarehousePair();
        config(['marketplace.listing_push.allowlist_item_ids' => [$fixture['item']->id]]);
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

    it('pushes buy receiver side for allowlisted item', function () {
        $fixture = seedTxListingWarehousePair();
        config(['marketplace.listing_push.allowlist_item_ids' => [$fixture['item']->id]]);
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

    it('pushes move sender and receiver sides independently', function () {
        $fixture = seedTxListingWarehousePair();
        config(['marketplace.listing_push.allowlist_item_ids' => [$fixture['item']->id]]);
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
});