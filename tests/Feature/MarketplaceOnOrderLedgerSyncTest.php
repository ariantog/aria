<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceOnOrderCancelRelease;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\MarketplaceOnOrderReserveEligibility;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderReconcileService;
use App\Services\Marketplace\OmnichannelOnOrderStaleReservationRelease;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    if (! Schema::hasColumn('warehouse_item', 'on_order')) {
        $this->markTestSkipped('warehouse_item.on_order column required');
    }
});

it('syncs on_order from ledger when Shopee applicator creates a reservation', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'LEDGER-SKU-1']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 50,
        'on_order' => 99,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'LEDGER-ORD-1',
        'shop_ref' => '1',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $applicator = app(ShopeePushWebhookOnOrderApplicator::class);
    $applicator->applyLines(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'LEDGER-ORD-1',
        $warehouse->id,
        [['item_id' => $item->id, 'qty' => 3]],
    );

    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();

    expect((float) $row->quantity)->toBe(47.0)
        ->and((float) $row->on_order)->toBe(3.0);

    expect(app(OmnichannelOnOrderReconcileService::class)->buildDriftRows($warehouse->id, $item->id)->isEmpty())->toBeTrue();
});

it('stale reservation release syncs column after native post', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create();
    $orderRef = 'STALE-SYNC-1';
    $invoice = 'SP-'.$orderRef;

    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'invoice' => $invoice,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '1',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $txn->id,
        'posted_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 2,
    ]);

    app(OmnichannelOnOrderStaleReservationRelease::class)->releaseForPostedOrder($order);

    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();

    expect((float) $row->on_order)->toBe(0.0)
        ->and(MarketplaceOnOrderReservation::query()->count())->toBe(0);
});

it('does not re-reserve after posted transaction deleted when posted_at remains', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create();
    $orderRef = 'DEL-TXN-NO-REZ';

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 20,
        'on_order' => 0,
    ]);

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '1',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_at' => now()->subMinutes(5),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $transaction = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'invoice' => 'SP-'.$orderRef,
        'sender_id' => $warehouse->id,
        'sender_type' => $warehouse->type,
        'receiver_id' => $customer->id,
        'receiver_type' => $customer->type,
        'status' => Transaction::STATUS_COMPLETED,
    ]);

    TransactionDetail::factory()->create([
        'transaction_id' => $transaction->id,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'item_id' => $item->id,
        'quantity' => 4,
        'transaction_type' => Transaction::TYPE_SELL,
    ]);

    app(TransactionService::class)->handleTransaction($transaction->fresh('details'));

    $order->forceFill(['posted_transaction_id' => $transaction->id])->saveQuietly();

    app(TransactionService::class)->revertTransaction($transaction->fresh('details'));
    $transaction->details()->delete();
    $transaction->delete();

    app(\App\Services\Marketplace\MarketplaceSellPostGuard::class)->clearStalePostedTransactionId($order->fresh());
    $order->refresh();

    expect(app(MarketplaceOnOrderReserveEligibility::class)->shouldReserve($order, null))->toBeFalse();

    $manual = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
        'invoice' => 'MAN-'.$orderRef,
        'sender_id' => $warehouse->id,
        'sender_type' => $warehouse->type,
        'receiver_id' => $customer->id,
        'receiver_type' => $customer->type,
        'status' => Transaction::STATUS_COMPLETED,
    ]);

    TransactionDetail::factory()->create([
        'transaction_id' => $manual->id,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
        'item_id' => $item->id,
        'quantity' => 4,
        'transaction_type' => Transaction::TYPE_SELL,
    ]);

    app(TransactionService::class)->handleTransaction($manual->fresh('details'));

    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();

    expect((float) $row->quantity)->toBe(16.0)
        ->and((float) $row->on_order)->toBe(0.0)
        ->and(app(OmnichannelOnOrderReconcileService::class)->buildDriftRows($warehouse->id, $item->id)->isEmpty())->toBeTrue();
});

it('cancel release syncs on_order to zero', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();
    $orderRef = 'CANCEL-SYNC-1';

    MarketplaceOnOrderReservation::create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 5,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 5,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '1',
        'order_status' => 'CANCELLED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    app(MarketplaceOnOrderCancelRelease::class)->releaseForOrder(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        $orderRef,
    );

    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();

    expect((float) $row->on_order)->toBe(0.0);
});

it('sync-on-order-from-ledger artisan clears drift', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create();

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 144,
    ]);

    $this->artisan('omnichannel:sync-on-order-from-ledger', [
        '--warehouse-id' => $warehouse->id,
        '--item-id' => $item->id,
        '--execute' => true,
    ])->assertSuccessful();

    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();

    expect((float) $row->on_order)->toBe(0.0)
        ->and(app(MarketplaceOnOrderLedgerSync::class)->activeQty($warehouse->id, $item->id))->toBe(0.0);
});
