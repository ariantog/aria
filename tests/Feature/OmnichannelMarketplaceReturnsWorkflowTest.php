<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\OmnichannelReturnOrderPoster;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok', 'tokopedia'],
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.dry_run' => false,
        'marketplace.post_return.require_physical_verify' => true,
        'marketplace.post_return.max_age_days' => 30,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
});

function seedMarketplaceReturnVerifyFixture(): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'RET-SKU-1',
        'price' => 50000,
        'shopee_item_id' => 88002,
        'shopee_model_id' => 99002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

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
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-241128RET',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'total' => Transaction::signedAmount(Transaction::TYPE_SELL, 100000),
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => '241128RET',
        'shop_ref' => '9001',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $sell->id,
        'posted_at' => now()->subDay(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => '241128RET',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'RET-SKU-1',
                    'qty' => 2,
                    'amount' => 100000,
                    'shopee_item_id' => 88002,
                    'shopee_model_id' => 99002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return compact('warehouse', 'customer', 'item', 'order', 'sell');
}

it('returns list page renders for omnichannel orders permission', function () {
    $user = User::factory()->create(['id' => 1]);

    actingAs($user)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-page"', false);
});

it('blocks cron post before physical verify', function () {
    ['order' => $order] = seedMarketplaceReturnVerifyFixture();

    $stats = app(OmnichannelReturnOrderPoster::class)->runBatch(null, 5, false);

    expect($stats['processed'])->toBe(0)
        ->and($stats['posted'])->toBe(0)
        ->and(Transaction::query()->where('invoice', 'RT-SP-241128RET')->exists())->toBeFalse();

    expect(app(OmnichannelPostReturnEligibility::class)->rejectReason($order->fresh()))
        ->toBe('Belum diverifikasi penerimaan fisik.');
});

it('verify then post return from workflow', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedMarketplaceReturnVerifyFixture();

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    expect($workflow->verify($order, $user, 'Barang diterima gudang'))->toBeTrue();

    $order->refresh();
    expect($order->return_verified_at)->not->toBeNull()
        ->and((int) $order->return_verified_by)->toBe((int) $user->id);

    expect($workflow->verify($order, $user, 'ignored note'))->toBeFalse();

    $stats = app(OmnichannelReturnOrderPoster::class)->runBatch(null, 5, false);
    expect($stats['posted'])->toBe(1);

    expect(Transaction::query()->where('invoice', 'RT-SP-241128RET')->exists())->toBeTrue();
});

it('verify posts return after backfilling sell for TO_RETURN without native sell like 261203UPN7XP6R', function () {
    $user = User::factory()->create(['id' => 1]);
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'UPN7-SKU-M',
        'price' => 75000,
        'shopee_item_id' => 880261203,
        'shopee_model_id' => 990261203,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '88002',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => '261203UPN7XP6R',
        'shop_ref' => '88002',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'awb_printed_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(5),
        'marketplace_ordered_at' => now()->subDays(5),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 88002,
        'external_order_sn' => '261203UPN7XP6R',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'UPN7-SKU-M',
                'qty' => 1,
                'amount' => 75000,
                'shopee_item_id' => 880261203,
                'shopee_model_id' => 990261203,
            ]],
        ],
        'last_event_at' => now(),
    ]);

    $sellInvoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    expect(Transaction::query()->where('invoice', $sellInvoice)->exists())->toBeFalse();

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'pending_verification',
            'invoice' => '261203UPN7XP6R',
            'per_page' => 20,
        ]))
        ->assertOk()
        ->assertDontSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertSee('data-testid="omnichannel-returns-manual-sell-'.$order->id.'"', false);

    post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    $returnInvoice = 'RT-'.$sellInvoice;

    expect($order->return_verified_at)->not->toBeNull()
        ->and((int) $order->posted_transaction_id)->toBeGreaterThan(0)
        ->and(Transaction::query()->where('invoice', $sellInvoice)->where('type', Transaction::TYPE_SELL)->exists())->toBeTrue()
        ->and(Transaction::query()->where('invoice', $returnInvoice)->exists())->toBeTrue()
        ->and((int) $order->posted_return_transaction_id)->toBeGreaterThan(0);
});

it('verify backfills sell and posts return for TO_RETURN after stock gate when AWB was already printed', function () {
    $user = User::factory()->create(['id' => 1]);
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'STOCK-AWB-RET',
        'price' => 99000,
        'shopee_item_id' => 880991,
        'shopee_model_id' => 990991,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 0,
    ]);

    seedNativeShopCustomerMapping(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '88099',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => '261214STOCKAWB',
        'shop_ref' => '88099',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'awb_printed_at' => now()->subDays(3),
        'post_sell_block_reason' => 'Stok tidak cukup: STOCK-AWB-RET',
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(4),
        'marketplace_ordered_at' => now()->subDays(4),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 88099,
        'external_order_sn' => '261214STOCKAWB',
        'channel_status' => 'TO_RETURN',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'STOCK-AWB-RET',
                'qty' => 1,
                'amount' => 99000,
                'shopee_item_id' => 880991,
                'shopee_model_id' => 990991,
            ]],
        ],
        'last_event_at' => now(),
    ]);

    $sellInvoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    expect(app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->rejectReason($order->fresh()))
        ->toBe(\App\Services\Marketplace\OmnichannelPostSellEligibility::REJECT_SHIPPED_GATE);

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    $returnInvoice = 'RT-'.$sellInvoice;

    expect($order->return_verified_at)->not->toBeNull()
        ->and(Transaction::query()->where('invoice', $sellInvoice)->where('type', Transaction::TYPE_SELL)->exists())->toBeTrue()
        ->and(Transaction::query()->where('invoice', $returnInvoice)->exists())->toBeTrue();
});

it('verify posts return with linked sell payable not marketplace line list amounts', function () {
    $user = User::factory()->create(['id' => 1]);
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'RET-VALUE-SKU',
        'price' => 50000,
        'shopee_item_id' => 88002,
        'shopee_model_id' => 99002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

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
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '241128VALUERET';

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'RET-VALUE-SKU',
                'qty' => 2,
                'amount' => 169000,
                'shopee_item_id' => 88002,
                'shopee_model_id' => 99002,
            ]],
            'line_count' => 1,
            'total_amount' => 129000,
        ],
        'last_event_at' => now(),
    ]);

    $sellOrder = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now()->subHour(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(2),
    ]));

    expect(app(OmnichannelShippedOrderPoster::class)->postOrder($sellOrder->fresh(), false)['posted'])->toBeTrue();

    $sell = Transaction::query()->where('invoice', 'SP-'.$orderRef)->first();
    expect($sell)->not->toBeNull()
        ->and(abs((int) $sell->total))->toBe(129000)
        ->and((float) $sell->adjustment)->toBe(-40000.0);

    $sellOrder->refresh();
    $sellOrder->forceFill([
        'order_status' => 'TO_RETURN',
        'last_event_at' => now(),
    ])->save();

    MarketplaceOrderShadow::query()
        ->where('external_order_sn', $orderRef)
        ->update(['channel_status' => 'TO_RETURN']);

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $sellOrder))
        ->assertRedirect()
        ->assertSessionHas('success');

    $returnTxn = Transaction::query()->where('invoice', 'RT-SP-'.$orderRef)->first();
    expect($returnTxn)->not->toBeNull()
        ->and(abs((int) $returnTxn->total))->toBe(129000)
        ->and((float) $returnTxn->adjustment)->toBe(-40000.0);

    $returnDetail = TransactionDetail::query()->where('transaction_id', $returnTxn->id)->first();
    expect($returnDetail)->not->toBeNull()
        ->and((float) $returnDetail->price)->toBe(84500.0)
        ->and((float) $returnDetail->total)->toBe(169000.0);
});

it('invoice search on returns index bypasses workflow status tab filter', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedMarketplaceReturnVerifyFixture();
    $orderRef = (string) $order->order_ref;
    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'pending_verification', 'channel' => 'all']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false);

    post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->return_verified_at)->not->toBeNull();

    $rowTestId = 'data-testid="omnichannel-returns-row-'.$order->id.'"';

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'pending_verification', 'channel' => 'all']))
        ->assertOk()
        ->assertDontSee($rowTestId, false);

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'pending_verification',
            'channel' => 'all',
            'invoice' => $orderRef,
        ]))
        ->assertOk()
        ->assertSee($rowTestId, false);

    $withInvoice = $workflow->listQuery([
        'status' => 'pending_verification',
        'channel' => 'all',
        'invoice' => $orderRef,
    ]);
    expect($withInvoice->whereKey($order->id)->exists())->toBeTrue();

    $withoutInvoice = $workflow->listQuery([
        'status' => 'pending_verification',
        'channel' => 'all',
        'invoice' => '',
    ]);
    expect($withoutInvoice->whereKey($order->id)->exists())->toBeFalse();
});

it('verify button on returns page posts return in one step', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedMarketplaceReturnVerifyFixture();

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'pending_verification']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertDontSee('data-testid="omnichannel-returns-post-'.$order->id.'"', false);

    post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->return_verified_at)->not->toBeNull()
        ->and(Transaction::query()->where('invoice', 'RT-SP-241128RET')->exists())->toBeTrue();
});

it('detects shopee TO_RETURN and tiktok cancel as return signals', function () {
    $eligibility = app(OmnichannelPostReturnEligibility::class);
    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);

    $shopee = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SIG-SHOPEE',
        'order_status' => 'TO_RETURN',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    $tiktok = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'SIG-TT',
        'order_status' => 'CANCELLED',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    $tokopedia = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'SIG-TKP',
        'order_status' => 'CANCEL',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    expect($workflow->hasReturnSignal($shopee))->toBeTrue()
        ->and($eligibility->passesReturnGate($shopee))->toBeTrue()
        ->and($workflow->hasReturnSignal($tiktok))->toBeTrue()
        ->and($workflow->hasReturnSignal($tokopedia))->toBeTrue()
        ->and($eligibility->passesChannelAllowlist($tokopedia))->toBeTrue();
});

it('keeps posted return visible when marketplace status moves to COMPLETED', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedMarketplaceReturnVerifyFixture();
    $returnTxn = Transaction::factory()->create([
        'type' => Transaction::TYPE_RETURN,
        'invoice' => 'RT-SP-241128RET',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
    ]);

    $order->forceFill([
        'return_verified_at' => now()->subDays(5),
        'return_verified_by' => (int) $user->id,
        'posted_return_transaction_id' => $returnTxn->id,
        'posted_return_at' => now()->subDays(4),
        'order_status' => 'COMPLETED',
        'last_event_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(45),
        'first_received_at' => now()->subDays(45),
    ])->save();

    $orderRef = (string) $order->order_ref;
    $rowTestId = 'data-testid="omnichannel-returns-row-'.$order->id.'"';

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'posted', 'channel' => 'all']))
        ->assertOk()
        ->assertSee($rowTestId, false);

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'all', 'channel' => 'all']))
        ->assertOk()
        ->assertSee($rowTestId, false);

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'pending_verification',
            'channel' => 'all',
            'invoice' => $orderRef,
        ]))
        ->assertOk()
        ->assertSee($rowTestId, false);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    expect($workflow->listQuery(['status' => 'posted', 'channel' => 'all', 'invoice' => ''])
        ->whereKey($order->id)->exists())->toBeTrue();
});

it('does not list COMPLETED shopee sell without return on default returns tabs but finds row by invoice search', function () {
    $user = User::factory()->create(['id' => 1]);
    $orderRef = '261202TJVBK6KY';
    $expectedSellInvoice = 'SP-'.$orderRef;

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'expected_sell_invoice' => $expectedSellInvoice,
        'posted_transaction_id' => 999,
        'posted_return_transaction_id' => 0,
        'return_verified_at' => null,
        'return_dismissed_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    $rowTestId = 'data-testid="omnichannel-returns-row-'.$order->id.'"';

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'pending_verification', 'channel' => 'all']))
        ->assertOk()
        ->assertDontSee($rowTestId, false);

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'all', 'channel' => 'all']))
        ->assertOk()
        ->assertDontSee($rowTestId, false);

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'pending_verification',
            'channel' => 'all',
            'invoice' => $orderRef,
        ]))
        ->assertOk()
        ->assertSee($rowTestId, false);

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'pending_verification',
            'channel' => 'all',
            'invoice' => $expectedSellInvoice,
        ]))
        ->assertOk()
        ->assertSee($rowTestId, false);
});

it('finds COMPLETED order with existing RETURN via invoice search when posted_return was not backfilled', function () {
    $user = User::factory()->create(['id' => 1]);
    $orderRef = '261202TJVBK6KY';
    $sellInvoice = 'SP-'.$orderRef;
    $returnInvoice = 'RT-'.$sellInvoice;

    Transaction::factory()->create([
        'type' => Transaction::TYPE_RETURN,
        'invoice' => $returnInvoice,
        'description' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'expected_sell_invoice' => $sellInvoice,
        'posted_transaction_id' => 1,
        'posted_return_transaction_id' => 0,
        'return_verified_at' => null,
        'return_dismissed_at' => null,
        'last_event_at' => now()->subDays(60),
        'first_received_at' => now()->subDays(60),
        'marketplace_ordered_at' => now()->subDays(60),
    ]);

    $rowTestId = 'data-testid="omnichannel-returns-row-'.$order->id.'"';

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'all', 'channel' => 'all']))
        ->assertOk()
        ->assertDontSee($rowTestId, false);

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'all',
            'channel' => 'all',
            'invoice' => $orderRef,
        ]))
        ->assertOk()
        ->assertSee($rowTestId, false);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    expect($workflow->listQuery(['status' => 'all', 'channel' => 'all', 'invoice' => $orderRef])
        ->whereKey($order->id)->exists())->toBeTrue();
});

it('invoice search on returns index skips tab stats recount', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedMarketplaceReturnVerifyFixture();

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'pending_verification',
            'invoice' => (string) $order->order_ref,
        ]))
        ->assertOk()
        ->assertSee('>—<', false);
});

it('returns index skips tab stats by default for production load time', function () {
    $user = User::factory()->create(['id' => 1]);
    seedMarketplaceReturnVerifyFixture();

    config(['marketplace.post_return.index_skip_tab_stats' => true]);

    actingAs($user)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-tab-stats-loading"', false);
});

it('returns stats json endpoint returns integer tab counts', function () {
    $user = User::factory()->create(['id' => 1]);
    seedMarketplaceReturnVerifyFixture();

    actingAs($user)
        ->getJson(route('omnichannel.returns.stats'))
        ->assertOk()
        ->assertJsonStructure([
            'pending_verification',
            'verified',
            'posted',
            'dismissed',
            'all',
        ])
        ->assertJson(fn ($json) => $json
            ->whereType('pending_verification', 'integer')
            ->whereType('verified', 'integer')
            ->whereType('posted', 'integer')
            ->whereType('dismissed', 'integer')
            ->whereType('all', 'integer')
        );
});

it('returns stats json returns null placeholders when invoice filter is set', function () {
    $user = User::factory()->create(['id' => 1]);
    ['order' => $order] = seedMarketplaceReturnVerifyFixture();

    actingAs($user)
        ->getJson(route('omnichannel.returns.stats', ['invoice' => (string) $order->order_ref]))
        ->assertOk()
        ->assertJson([
            'pending_verification' => null,
            'verified' => null,
            'posted' => null,
            'dismissed' => null,
            'all' => null,
        ]);
});

it('allows verify for COMPLETED tiktok without webhook signal only when ops confirms', function () {
    $user = User::factory()->create(['id' => 1]);
    $orderRef = '587599000000001';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'COMPLETED',
        'expected_sell_invoice' => 'TT-'.$orderRef.'-1',
        'posted_transaction_id' => 1,
        'return_verified_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(3),
    ]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    $eligibility = app(OmnichannelPostReturnEligibility::class);

    expect($workflow->hasReturnSignal($order))->toBeFalse()
        ->and($eligibility->passesReturnGate($order))->toBeFalse()
        ->and($workflow->requiresCompletedReturnVerifyConfirm($order))->toBeTrue()
        ->and($workflow->passesReturnGateForVerify($order, false))->toBeFalse()
        ->and($workflow->passesReturnGateForVerify($order, true))->toBeTrue();

    expect($workflow->listQuery(['status' => 'pending_verification', 'channel' => 'tiktok'])
        ->whereKey($order->id)->exists())->toBeFalse();

    $rowTestId = 'data-testid="omnichannel-returns-row-'.$order->id.'"';

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('error', 'Order belum memenuhi sinyal return marketplace.');

    expect($order->fresh()->return_verified_at)->toBeNull();

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order), ['confirm_completed_return' => '1'])
        ->assertRedirect()
        ->assertSessionMissing('error');

    expect($order->fresh()->return_verified_at)->not->toBeNull();

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'pending_verification',
            'channel' => 'all',
            'invoice' => $orderRef,
        ]))
        ->assertOk()
        ->assertSee($rowTestId, false)
        ->assertDontSee('data-testid="omnichannel-returns-confirm-completed-'.$order->id.'"', false);
});

it('lists tiktok cancel after in-transit sell on pending verification tab', function () {
    $user = User::factory()->create(['id' => 1]);
    $orderRef = '587512117488747520';
    $sellInvoice = 'TT-'.$orderRef.'-32327';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'CANCEL',
        'expected_sell_invoice' => $sellInvoice,
        'posted_transaction_id' => 661661,
        'posted_return_transaction_id' => 0,
        'return_verified_at' => null,
        'return_dismissed_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
        'marketplace_ordered_at' => now()->subDays(5),
    ]);

    // TikTok had reported the parcel in transit before the cancel.
    \App\Models\MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'idempotency_key' => 'tiktok:'.$orderRef.':IN_TRANSIT',
        'event_type' => '1',
        'shop_ref' => '7495540735365777507',
        'order_ref' => $orderRef,
        'order_status' => 'IN_TRANSIT',
        'signature_ok' => true,
        'payload' => ['data' => ['order_id' => $orderRef, 'order_status' => 'IN_TRANSIT']],
        'received_at' => now()->subDay(),
    ]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    expect($workflow->hasReturnSignal($order))->toBeTrue();

    $rowTestId = 'data-testid="omnichannel-returns-row-'.$order->id.'"';

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['status' => 'pending_verification', 'channel' => 'tiktok']))
        ->assertOk()
        ->assertSee($rowTestId, false)
        ->assertSee($orderRef, false);
});

it('invoice filter resolves return transaction via single lookup not order_ref alone', function () {
    $orderRef = '261202TJVBK6KY';
    $sellInvoice = 'SP-'.$orderRef;
    $returnInvoice = 'RT-'.$sellInvoice;

    Transaction::factory()->create([
        'type' => Transaction::TYPE_RETURN,
        'invoice' => $returnInvoice,
        'description' => $sellInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'expected_sell_invoice' => null,
        'posted_transaction_id' => 1,
        'posted_return_transaction_id' => 0,
        'last_event_at' => now()->subDays(60),
        'first_received_at' => now()->subDays(60),
        'marketplace_ordered_at' => now()->subDays(60),
    ]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    expect($workflow->listQuery(['channel' => 'all', 'invoice' => $returnInvoice])
        ->whereKey($order->id)->exists())->toBeTrue();
});

it('existing jubelio return guard regression still blocks duplicate native post', function () {
    config(['marketplace.post_return.require_physical_verify' => false]);

    $order = seedMarketplaceReturnVerifyFixture()['order'];

    Jubelioorder::create([
        'jubelio_order_id' => 'wf-pending',
        'source' => 2,
        'invoice' => 'SR-WF',
        'type' => 'RETURN',
        'source_sell_invoice' => 'SP-241128RET',
        'order_status' => 'RETURNED',
        'status' => 0,
    ]);

    $result = app(OmnichannelReturnOrderPoster::class)->postOrder($order, false);

    expect($result['skipped'])->toBeTrue()
        ->and(Transaction::where('invoice', 'RT-SP-241128RET')->count())->toBe(0);
});
