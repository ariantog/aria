<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Omnichannel;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelReturnPartialPrefillService;
use App\Services\Marketplace\TikTokPostShipReturnDetector;
use App\Services\PermissionGenerator;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);

    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::findOrCreate('omnichannel-orders', 'web');
    Permission::findOrCreate('transactions-type-return', 'web');
    Permission::findOrCreate('transactions-create', 'web');
});

it('lists COMPLETED tiktok partial return on returns index when return_line_items webhook exists', function () {
    $orderRef = '588999999999999991';
    $sellInvoice = 'TT-'.$orderRef.'-32327';
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '32327',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $sellInvoice,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
        'marketplace_ordered_at' => now()->subDays(5),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'partial-return-completed',
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_status' => 'COMPLETED',
                'return_line_items' => [[
                    'seller_sku' => 'PARTIAL-2OF2-SKU',
                    'return_quantity' => 1,
                ]],
                'line_items' => [
                    [
                        'seller_sku' => 'PARTIAL-2OF2-SKU',
                        'quantity' => 1,
                        'display_status' => 'COMPLETED',
                    ],
                    [
                        'seller_sku' => 'PARTIAL-2OF2-SKU',
                        'quantity' => 1,
                        'display_status' => 'CANCELLED',
                    ],
                ],
            ],
        ],
    ]);

    $detector = app(TikTokPostShipReturnDetector::class);
    expect($detector->orderHasPostShipReturnSignal($order))->toBeTrue()
        ->and(app(OmnichannelPostReturnEligibility::class)->passesReturnGate($order))->toBeTrue();

    $admin = User::factory()->create();
    $admin->givePermissionTo(array_values(Omnichannel::getPermissions()));

    $listed = app(OmnichannelMarketplaceReturnWorkflow::class)
        ->listQuery(['channel' => 'all', 'status' => 'all', 'per_page' => 50], $admin)
        ->whereKey($order->id)
        ->exists();

    expect($listed)->toBeTrue();
});

it('prefills partial return with unit price for same sku sell qty two when no marketplace overlay', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create(['code' => 'SAME-SKU-2PC', 'price' => 50000]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '9012',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '588888888888888801';
    $sellInvoice = 'TT-'.$orderRef.'-9012';
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 100000),
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $item->id,
        'quantity' => 2,
        'price' => 50000,
        'total' => 100000,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9012',
        'order_status' => 'CANCEL',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $sellInvoice,
        'posted_transaction_id' => $sell->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    $built = app(OmnichannelReturnPartialPrefillService::class)->build($order);
    expect($built['success'])->toBeTrue();
    $row = $built['prefill']['items'][0] ?? [];
    expect((float) ($row['quantity'] ?? 0))->toBe(2.0)
        ->and((float) ($row['price'] ?? 0))->toBe(50000.0)
        ->and((float) ($row['subtotal'] ?? 0))->toBe(100000.0);
});

it('offers partial return from order detail when sell exists and order is COMPLETED without return row', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['omnichannel-orders', 'transactions-type-return', 'transactions-create']);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'ORDER-DETAIL-RET',
        'price' => 42000,
        'tiktok_shop_product_id' => 'OD-PROD',
        'tiktok_shop_sku_id' => 'OD-SKU',
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '32327',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = 'ORDER-DETAIL-PARTIAL-1';
    $sellInvoice = 'TT-'.$orderRef.'-32327';
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 84000),
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $item->id,
        'quantity' => 2,
        'price' => 42000,
        'total' => 84000,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $sellInvoice,
        'posted_transaction_id' => $sell->id,
        'posted_at' => now()->subDays(2),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(5),
        'marketplace_ordered_at' => now()->subDays(6),
    ]);

    $entry = app(\App\Services\Marketplace\OmnichannelChannelOrderPartialReturnEntryService::class)
        ->offerState($order, $user, 'tiktok', $orderRef);
    expect($entry)->toMatchArray([
        'can_offer' => true,
        'block_reason' => null,
    ])->and($entry['url'])->not->toBeNull();

    $page = actingAs($user)
        ->get(route('omnichannel.tiktok.show', $orderRef))
        ->assertOk();

    $html = $page->getContent();
    expect($html)->toContain('omnichannel-partial-return-entry');

    actingAs($user)
        ->post(route('omnichannel.orders.create-partial-return', ['channel' => 'tiktok', 'orderRef' => $orderRef]))
        ->assertRedirectToRoute('transactions.create', ['type' => 'return']);

    actingAs($user)
        ->get(route('transactions.create', ['type' => 'return']))
        ->assertOk()
        ->assertSee('RT-'.$sellInvoice, false)
        ->assertSee('ORDER-DETAIL-RET', false);
});