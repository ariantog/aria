<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.max_age_days' => 30,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
});

function seedPartialReturnFixture(bool $withSell = true): array
{
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WHS-PARTIAL-RETURN']);
    $customer = Addrbook::factory()->customer()->create(['name' => 'CUST-PARTIAL-RETURN']);

    $itemA = Item::factory()->create([
        'code' => 'RET-PARTIAL-A',
        'price' => 40000,
        'shopee_item_id' => 88012,
        'shopee_model_id' => 99012,
    ]);
    $itemB = Item::factory()->create([
        'code' => 'RET-PARTIAL-B',
        'price' => 30000,
        'shopee_item_id' => 88013,
        'shopee_model_id' => 99013,
    ]);

    foreach ([$itemA, $itemB] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'on_order' => 0,
        ]);
    }

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Return',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '9012',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    if ($withSell) {
        Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL,
            'invoice' => 'SP-PARTIAL',
            'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
            'sender_id' => $warehouse->id,
            'receiver_id' => $customer->id,
            'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 110000),
        ]);
    }

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PARTIAL',
        'shop_ref' => '9012',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9012,
        'external_order_sn' => 'PARTIAL',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'RET-PARTIAL-A',
                    'qty' => 2,
                    'amount' => 80000,
                    'shopee_item_id' => 88012,
                    'shopee_model_id' => 99012,
                ],
                [
                    'sku' => 'RET-PARTIAL-B',
                    'qty' => 1,
                    'amount' => 30000,
                    'shopee_item_id' => 88013,
                    'shopee_model_id' => 99013,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'customer', 'itemA', 'itemB', 'order');
}

function seedPartialReturnPartialSellOnlyFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WHS-PARTIAL-RETURN']);
    $customer = Addrbook::factory()->customer()->create(['name' => 'CUST-PARTIAL-RETURN']);

    $itemA = Item::factory()->create([
        'code' => 'RET-PARTIAL-A',
        'price' => 40000,
        'shopee_item_id' => 88012,
        'shopee_model_id' => 99012,
    ]);
    $itemB = Item::factory()->create([
        'code' => 'RET-PARTIAL-B',
        'price' => 30000,
        'shopee_item_id' => 88013,
        'shopee_model_id' => 99013,
    ]);

    foreach ([$itemA, $itemB] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'on_order' => 0,
        ]);
    }

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Return',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '9012',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-PARTIAL',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 110000),
    ]);

    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $itemA->id,
        'quantity' => 2,
        'price' => 40000,
        'total' => 80000,
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $itemB->id,
        'quantity' => 1,
        'price' => 30000,
        'total' => 30000,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'PARTIAL',
        'shop_ref' => '9012',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    return compact('warehouse', 'customer', 'itemA', 'itemB', 'order');
}

it('redirects partial return to transaction create with marketplace lines prefilled', function () {
    $user = User::factory()->create(['id' => 1]);
    ['customer' => $customer, 'warehouse' => $warehouse, 'order' => $order] = seedPartialReturnFixture();

    actingAs($user)
        ->get(route('omnichannel.returns.partial-return', $order))
        ->assertRedirect(route('transactions.create', ['type' => 'return']));

    actingAs($user)
        ->get(route('transactions.create', ['type' => 'return']))
        ->assertOk()
        ->assertSee('RET-PARTIAL-A', false)
        ->assertSee('RET-PARTIAL-B', false)
        ->assertSee('RT-SP-PARTIAL', false)
        ->assertSee($customer->name, false)
        ->assertSee($warehouse->name, false)
        ->assertSee('partial return', false);
});

it('shows partial action on returns index when verify is available', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedPartialReturnFixture();

    actingAs($user)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertSee('data-testid="omnichannel-returns-partial-'.$order->id.'"', false);
});

it('prefills partial return from sell lines when marketplace shadow is empty', function () {
    $user = User::factory()->create(['id' => 1]);
    ['warehouse' => $warehouse, 'customer' => $customer, 'itemA' => $itemA, 'itemB' => $itemB, 'order' => $order] = seedPartialReturnPartialSellOnlyFixture();

    actingAs($user)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertSee('data-testid="omnichannel-returns-partial-'.$order->id.'"', false);

    actingAs($user)
        ->get(route('omnichannel.returns.partial-return', $order))
        ->assertRedirect(route('transactions.create', ['type' => 'return']));

    actingAs($user)
        ->get(route('transactions.create', ['type' => 'return']))
        ->assertOk()
        ->assertSee('RET-PARTIAL-A', false)
        ->assertSee('RET-PARTIAL-B', false);
});

it('shows verify but not partial when user lacks return transaction permission', function () {
    Permission::findOrCreate('omnichannel-orders', 'web');
    Permission::findOrCreate('transactions-view', 'web');
    Permission::findOrCreate('transactions-create', 'web');
    Permission::findOrCreate('transactions-type-return', 'web');

    $user = User::factory()->create(['id' => 50]);
    $user->givePermissionTo('omnichannel-orders');
    $user->syncPermissions(['omnichannel-orders']);
    ['order' => $order] = seedPartialReturnFixture();

    actingAs($user)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertDontSee('data-testid="omnichannel-returns-partial-'.$order->id.'"', false);
});

it('hides verify and partial when a return transaction already exists on the sell invoice', function () {
    $user = User::factory()->create(['id' => 1]);
    ['warehouse' => $warehouse, 'customer' => $customer, 'order' => $order] = seedPartialReturnFixture();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_RETURN,
        'invoice' => 'RT-SP-PARTIAL',
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'sender_id' => $customer->id,
        'receiver_id' => $warehouse->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_RETURN, 40000),
    ]);

    actingAs($user)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertDontSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertDontSee('data-testid="omnichannel-returns-partial-'.$order->id.'"', false);
});

it('rejects partial return when linked sell is missing', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedPartialReturnFixture(withSell: false);

    actingAs($user)
        ->get(route('omnichannel.returns.partial-return', $order))
        ->assertRedirect()
        ->assertSessionHas('error');
});
