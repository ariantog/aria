<?php

use App\Models\Addrbook;
use App\Models\Item;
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
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => false,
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

it('aligns partial return qty when seller_sku differs from aria item code and filters non-returned sibling sku', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $keptItem = Item::factory()->create([
        'code' => 'ARIA-KEPT-SKU',
        'legacy_code' => 'ETALASE-KEPT',
        'price' => 55000,
    ]);
    $returnedItem = Item::factory()->create([
        'code' => 'ARIA-CONVERTED-SKU',
        'legacy_code' => 'OLD-LEGACY-SELLER-SKU',
        'price' => 45000,
    ]);

    \App\Models\ItemMarketplaceLink::query()->create([
        'item_id' => $keptItem->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '32327',
        'tiktok_shop_product_id' => 'KEPT-PROD',
        'tiktok_shop_sku_id' => 'KEPT-SKU',
    ]);
    \App\Models\ItemMarketplaceLink::query()->create([
        'item_id' => $returnedItem->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '32327',
        'tiktok_shop_product_id' => 'RET2-PROD',
        'tiktok_shop_sku_id' => 'RET2-SKU',
    ]);

    foreach ([$keptItem, $returnedItem] as $item) {
        \App\Models\WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'on_order' => 0,
        ]);
    }

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        '32327',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '588999999999999995';
    $sellInvoice = 'TT-'.$orderRef.'-32327';
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 145000),
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $keptItem->id,
        'quantity' => 1,
        'price' => 55000,
        'total' => 55000,
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $sell->id,
        'item_id' => $returnedItem->id,
        'quantity' => 2,
        'price' => 45000,
        'total' => 90000,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $sellInvoice,
        'posted_transaction_id' => $sell->id,
        'return_verified_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(3),
    ]);

    \App\Models\MarketplaceOrderShadow::query()->create([
        'channel' => 'tiktok',
        'shop_id' => 32327,
        'external_order_sn' => $orderRef,
        'channel_status' => 'COMPLETED',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'ETALASE-KEPT',
                    'qty' => 1,
                    'tiktok_shop_product_id' => 'KEPT-PROD',
                    'tiktok_shop_sku_id' => 'KEPT-SKU',
                ],
                [
                    'sku' => 'OLD-LEGACY-SELLER-SKU',
                    'qty' => 2,
                    'tiktok_shop_product_id' => 'RET2-PROD',
                    'tiktok_shop_sku_id' => 'RET2-SKU',
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'partial-return-diff-sku',
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'COMPLETED',
                'return_line_items' => [[
                    'seller_sku' => 'OLD-LEGACY-SELLER-SKU',
                    'return_quantity' => 1,
                    'product_id' => 'RET2-PROD',
                    'sku_id' => 'RET2-SKU',
                ]],
                'line_items' => [
                    [
                        'seller_sku' => 'ETALASE-KEPT',
                        'quantity' => 1,
                        'product_id' => 'KEPT-PROD',
                        'sku_id' => 'KEPT-SKU',
                    ],
                    [
                        'seller_sku' => 'OLD-LEGACY-SELLER-SKU',
                        'quantity' => 2,
                        'product_id' => 'RET2-PROD',
                        'sku_id' => 'RET2-SKU',
                    ],
                ],
            ],
        ],
    ]);

    // Also verify SELL line resolution on an unposted order still reads full purchased line_items (not 1pc return_line_items).
    $sellLines = app(\App\Services\Marketplace\OmnichannelPostSellLineResolver::class)->persistedLinesForOrder($order);
    expect($sellLines)->toHaveCount(2);

    $built = app(OmnichannelReturnPartialPrefillService::class)->build($order);
    expect($built['success'])->toBeTrue()
        ->and($built['prefill']['items'])->toHaveCount(1)
        ->and($built['prefill']['items'][0]['code'])->toBe('ARIA-CONVERTED-SKU')
        ->and((float) $built['prefill']['items'][0]['quantity'])->toBe(1.0)
        ->and((float) $built['prefill']['items'][0]['subtotal'])->toBe(45000.0);

    $posted = app(\App\Services\Marketplace\OmnichannelReturnOrderPoster::class)->postOrder($order->fresh(), false);
    expect($posted['posted'])->toBeTrue();

    $returnTxn = Transaction::query()
        ->where('type', Transaction::TYPE_RETURN)
        ->where('invoice', 'RT-'.$sellInvoice)
        ->first();
    expect($returnTxn)->not->toBeNull();

    $returnDetails = TransactionDetail::query()->where('transaction_id', $returnTxn->id)->get();
    expect($returnDetails)->toHaveCount(1)
        ->and((int) $returnDetails->first()->item_id)->toBe((int) $returnedItem->id)
        ->and((float) $returnDetails->first()->quantity)->toBe(1.0);

    // Duplicate RT- guard blocks Partial prefill even if posted_return_transaction_id were cleared.
    $order->forceFill(['posted_return_transaction_id' => 0])->save();
    $secondBuild = app(OmnichannelReturnPartialPrefillService::class)->build($order->fresh(), fromOrderDetail: true);
    expect($secondBuild['success'])->toBeFalse()
        ->and($secondBuild['message'])->toBe('Transaksi retur sudah ada.');
});

it('aligns tiktok display_status unit-row partial return and shopee returned_qty partial return to 1pc', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $ttItem = Item::factory()->create([
        'code' => 'TT-DISPLAY-CANCEL-SKU',
        'price' => 50000,
        'tiktok_shop_product_id' => 'DISP-PROD',
        'tiktok_shop_sku_id' => 'DISP-SKU',
    ]);
    $spItem = Item::factory()->create([
        'code' => 'SP-RETURNED-QTY-SKU',
        'price' => 60000,
        'shopee_item_id' => 910001,
        'shopee_model_id' => 910002,
    ]);

    seedNativeShopCustomerMapping(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, '32327', (int) $warehouse->id, (int) $customer->id);
    seedNativeShopCustomerMapping(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, '9001', (int) $warehouse->id, (int) $customer->id);

    // 1) TikTok 1 COMPLETED + 1 CANCELLED unit row (no return_line_items)
    $ttRef = '588999999999999996';
    $ttSellInv = 'TT-'.$ttRef.'-32327';
    $ttSell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $ttSellInv,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 100000),
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $ttSell->id,
        'item_id' => $ttItem->id,
        'quantity' => 2,
        'price' => 50000,
        'total' => 100000,
    ]);
    $ttOrder = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $ttRef,
        'shop_ref' => '32327',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $ttSellInv,
        'posted_transaction_id' => $ttSell->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);
    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $ttRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'tt-disp-cancel-1of2',
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_status' => 'COMPLETED',
                'line_items' => [
                    ['seller_sku' => 'TT-DISPLAY-CANCEL-SKU', 'quantity' => 1, 'product_id' => 'DISP-PROD', 'sku_id' => 'DISP-SKU', 'display_status' => 'COMPLETED'],
                    ['seller_sku' => 'TT-DISPLAY-CANCEL-SKU', 'quantity' => 1, 'product_id' => 'DISP-PROD', 'sku_id' => 'DISP-SKU', 'display_status' => 'CANCELLED'],
                ],
            ],
        ],
    ]);

    $ttBuilt = app(OmnichannelReturnPartialPrefillService::class)->build($ttOrder);
    expect($ttBuilt['success'])->toBeTrue()
        ->and((float) $ttBuilt['prefill']['items'][0]['quantity'])->toBe(1.0)
        ->and((float) $ttBuilt['prefill']['items'][0]['subtotal'])->toBe(50000.0);

    // 2) Shopee COMPLETED with model_quantity_purchased=2 and returned_qty=1
    $spRef = '261225SHPRETQTY1';
    $spSellInv = 'SP-'.$spRef;
    $spSell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $spSellInv,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 120000),
    ]);
    TransactionDetail::factory()->create([
        'transaction_id' => $spSell->id,
        'item_id' => $spItem->id,
        'quantity' => 2,
        'price' => 60000,
        'total' => 120000,
    ]);
    $spOrder = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $spRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => $spSellInv,
        'posted_transaction_id' => $spSell->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);
    \App\Models\MarketplaceOrderShadow::query()->create([
        'channel' => \App\Models\MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $spRef,
        'channel_status' => 'COMPLETED',
        'compare_status' => \App\Models\MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'SP-RETURNED-QTY-SKU',
                'qty' => 2,
                'shopee_item_id' => 910001,
                'shopee_model_id' => 910002,
            ]],
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [[
                    'order_sn' => $spRef,
                    'item_list' => [[
                        'item_sku' => 'SP-RETURNED-QTY-SKU',
                        'item_id' => 910001,
                        'model_id' => 910002,
                        'model_quantity_purchased' => 2,
                        'returned_qty' => 1,
                    ]],
                ]],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $spBuilt = app(OmnichannelReturnPartialPrefillService::class)->build($spOrder);
    expect($spBuilt['success'])->toBeTrue()
        ->and((float) $spBuilt['prefill']['items'][0]['quantity'])->toBe(1.0)
        ->and((float) $spBuilt['prefill']['items'][0]['subtotal'])->toBe(60000.0);
});
