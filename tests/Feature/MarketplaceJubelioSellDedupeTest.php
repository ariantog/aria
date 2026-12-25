<?php

use App\Actions\Jubelio\ProcessJubelioOrder;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubelioorder;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);
});

function seedOmnichannelPostRow(string $orderRef = 'DEDUPE-001'): MarketplaceChannelOrder
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'DEDUPE-SKU',
        'price' => 25000,
        'shopee_item_id' => 77001,
        'shopee_model_id' => 77002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Dedupe',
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

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]));

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'DEDUPE-SKU',
                    'qty' => 1,
                    'amount' => 25000,
                    'shopee_item_id' => 77001,
                    'shopee_model_id' => 77002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    return $order;
}

it('native poster posts when jubelio sell queue is pending for native invoice after cutover', function () {
    $order = seedOmnichannelPostRow('PENDING-JUB');

    Jubelioorder::create([
        'jubelio_order_id' => 'pending-jub',
        'source' => 2,
        'invoice' => 'SP-PENDING-JUB',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order, false);

    expect($result['posted'])->toBeTrue()
        ->and(Transaction::where('invoice', 'SP-PENDING-JUB')->count())->toBe(1);
});

it('jubelio process marks duplicate when native already posted marketplace channel order', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-NATIVE-LOCK',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'NATIVE-LOCK',
        'shop_ref' => '1',
        'posted_transaction_id' => $txn->id,
        'posted_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'native-lock',
        'source' => 2,
        'invoice' => 'SP-NATIVE-LOCK',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $result = app(ProcessJubelioOrder::class)->execute($order);

    expect($result['success'])->toBeTrue()
        ->and($result['message'])->toContain('Transaksi sudah ada')
        ->and(Transaction::where('invoice', 'SP-NATIVE-LOCK')->count())->toBe(1)
        ->and($order->fresh()->error_type)->toBe(JubelioOrderSyncStatus::SUCCESS)
        ->and($order->fresh()->status)->toBe(2);
});

it('jubelio process finishes success when manual sell transaction already exists', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-MANUAL-LOCK',
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'manual-lock',
        'source' => 2,
        'invoice' => 'SP-MANUAL-LOCK',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $result = app(ProcessJubelioOrder::class)->execute($order);

    expect($result['success'])->toBeTrue()
        ->and($result['transaction_id'])->toBe($txn->id)
        ->and($order->fresh()->error_type)->toBe(JubelioOrderSyncStatus::SUCCESS)
        ->and($order->fresh()->status)->toBe(2);
});

it('jubelio process finishes success when native posted bare tiktok invoice without store suffix', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $bareInvoice = 'TT-587480464896329306';
    $queueInvoice = 'TT-587480464896329306-32327';

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $bareInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'tt-bare-dedupe',
        'source' => 2,
        'invoice' => $queueInvoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $result = app(ProcessJubelioOrder::class)->execute($order);

    expect($result['success'])->toBeTrue()
        ->and($result['transaction_id'])->toBe($txn->id)
        ->and($result['message'])->toContain((string) $txn->id)
        ->and(Transaction::where('type', Transaction::TYPE_SELL)->where('invoice', $queueInvoice)->count())->toBe(0)
        ->and(Transaction::where('type', Transaction::TYPE_SELL)->where('invoice', $bareInvoice)->count())->toBe(1)
        ->and($order->fresh()->error_type)->toBe(JubelioOrderSyncStatus::SUCCESS)
        ->and($order->fresh()->status)->toBe(2);
});

it('jubelio process finishes success when jubelio cron sell already exists', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-JUB-LOCK',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'jub-lock',
        'source' => 2,
        'invoice' => 'SP-JUB-LOCK',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $result = app(ProcessJubelioOrder::class)->execute($order);

    expect($result['success'])->toBeTrue()
        ->and($order->fresh()->error_type)->toBe(JubelioOrderSyncStatus::SUCCESS);
});

it('cron reconcile finishes pending jubelio sell without jubelio api', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-CRON-RECON',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'cron-recon',
        'source' => 2,
        'invoice' => 'SP-CRON-RECON',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
        'run_count' => 0,
    ]);

    $this->artisan('jubelio:order-jubelio-to-aria')->assertSuccessful();

    $order->refresh();
    expect($order->status)->toBe(2)
        ->and($order->error_type)->toBe(JubelioOrderSyncStatus::SUCCESS);
});

it('cron reconcile upgrades error duplicate when transaction exists', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-DUP-UPGRADE',
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'dup-upgrade',
        'source' => 2,
        'invoice' => 'SP-DUP-UPGRADE',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 2,
        'error_type' => JubelioOrderSyncStatus::ERROR_DUPLICATE,
        'error' => 'Transaction sudah ada',
        'run_count' => 1,
    ]);

    $updated = app(\App\Services\Marketplace\MarketplaceSellPostGuard::class)
        ->reconcileJubelioQueueSellsWithExistingTransactions(500);

    expect($updated)->toBe(1)
        ->and($order->fresh()->error_type)->toBe(JubelioOrderSyncStatus::SUCCESS);
});

it('serial race second native post skips after transaction already exists', function () {
    $order = seedOmnichannelPostRow('RACE-002');
    $warehouse = Addrbook::findOrFail($order->aria_warehouse_id);
    $customerId = (int) Jubeliosync::query()->where('warehouse_id', $warehouse->id)->value('customer_id');

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-RACE-002',
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customerId,
    ]);

    $second = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false);

    expect($second['skipped'])->toBeTrue()
        ->and(Transaction::where('invoice', 'SP-RACE-002')->count())->toBe(1);
});
