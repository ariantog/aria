<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderQtyConversionService;
use App\Services\Marketplace\OmnichannelSettingStore;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
    Storage::fake('local');
});

function convSwitch(bool $on): void
{
    app(OmnichannelSettingStore::class)->set(OmnichannelSettingStore::KEY_ON_ORDER_MOVES_QTY, $on ? '1' : '0');
}

/**
 * Old-rule state: quantity untouched, on_order = ledger, qty_moved 0.
 *
 * @param  array<string, float>  $ordersQty  order_ref => reserved qty
 * @return array{warehouse: Addrbook, item: Item}
 */
function convOldRuleStock(float $quantity, array $ordersQty, string $code = 'CONV-SKU-1', string $status = 'AWAITING_SHIPMENT'): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => $code, 'qty' => $quantity]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => $quantity,
        'on_order' => 0,
    ]);

    foreach ($ordersQty as $orderRef => $qty) {
        createMarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'order_ref' => $orderRef,
            'shop_ref' => '9001',
            'order_status' => $status,
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => now(),
            'first_received_at' => now(),
        ]);
        MarketplaceOnOrderReservation::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'order_ref' => $orderRef,
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'qty' => $qty,
        ]);
    }
    app(MarketplaceOnOrderLedgerSync::class)->syncPair($warehouse->id, $item->id);

    return compact('warehouse', 'item');
}

function convStock(Addrbook $warehouse, Item $item): array
{
    $row = WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->first();

    return [(float) $row->quantity, (float) $row->on_order];
}

it('dry run changes nothing and reports what it would take', function () {
    ['warehouse' => $warehouse, 'item' => $item] = convOldRuleStock(10, ['CONVA' => 2, 'CONVB' => 3]);

    $this->artisan('omnichannel:on-order-qty-convert')
        ->expectsOutputToContain('DRY RUN')
        ->assertSuccessful();

    expect(convStock($warehouse, $item))->toBe([10.0, 5.0])
        ->and((float) MarketplaceOnOrderReservation::query()->sum('qty_moved'))->toBe(0.0);
});

it('refuses to execute while the switch is off', function () {
    ['warehouse' => $warehouse, 'item' => $item] = convOldRuleStock(10, ['CONVOFF' => 2]);

    $this->artisan('omnichannel:on-order-qty-convert', ['--execute' => true])->assertFailed();

    expect(convStock($warehouse, $item))->toBe([10.0, 2.0]);
});

it('converts open reservations once and is safe to run twice', function () {
    ['warehouse' => $warehouse, 'item' => $item] = convOldRuleStock(10, ['CONVA' => 2, 'CONVB' => 3]);
    convSwitch(true);

    $this->artisan('omnichannel:on-order-qty-convert', ['--execute' => true])->assertSuccessful();

    expect(convStock($warehouse, $item))->toBe([5.0, 5.0])
        ->and((float) MarketplaceOnOrderReservation::query()->sum('qty_moved'))->toBe(5.0)
        ->and((float) $item->fresh()->qty)->toBe(5.0)
        ->and(Storage::disk('local')->allFiles(OmnichannelOnOrderQtyConversionService::LOG_DIR))->toHaveCount(1);

    $this->artisan('omnichannel:on-order-qty-convert', ['--execute' => true])->assertSuccessful();

    expect(convStock($warehouse, $item))->toBe([5.0, 5.0])
        ->and((float) MarketplaceOnOrderReservation::query()->sum('qty_moved'))->toBe(5.0);

    $this->artisan('omnichannel:on-order-qty-check')->expectsOutputToContain('OK')->assertSuccessful();
});

it('never takes quantity below zero and reports the shortfall', function () {
    ['warehouse' => $warehouse, 'item' => $item] = convOldRuleStock(3, ['CONVS1' => 2, 'CONVS2' => 2]);
    convSwitch(true);

    $stats = app(OmnichannelOnOrderQtyConversionService::class)->convert();

    expect(convStock($warehouse, $item))->toBe([0.0, 4.0])
        ->and($stats['units_taken'])->toBe(3.0)
        ->and($stats['short_rows'])->toBe(1)
        ->and($stats['units_short'])->toBe(1.0);

    // A real shortage is a note, not a conversion problem.
    $check = app(OmnichannelOnOrderQtyConversionService::class)->check();
    expect($check['ok'])->toBeTrue()
        ->and(collect($check['notes'])->pluck('type')->all())->toBe(['short_stock']);
});

it('does not convert leftovers of posted or cancelled orders and cleans them on request', function () {
    ['warehouse' => $warehouse, 'item' => $item] = convOldRuleStock(10, ['CONVLIVE' => 2]);
    $customer = Addrbook::factory()->customer()->create();

    // Leftover 1: order already has its SELL.
    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'invoice' => 'TT-CONVPOSTED',
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'CONVPOSTED',
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $txn->id,
        'posted_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'CONVPOSTED',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 4,
    ]);
    convSwitch(true);

    $service = app(OmnichannelOnOrderQtyConversionService::class);
    $plan = $service->plan()->keyBy('order_ref');
    expect($plan['CONVPOSTED']['action'])->toBe(OmnichannelOnOrderQtyConversionService::ACTION_STALE_POSTED)
        ->and($plan['CONVLIVE']['action'])->toBe(OmnichannelOnOrderQtyConversionService::ACTION_CONVERT);

    $stats = $service->convert(cleanStale: true);

    expect($stats['converted'])->toBe(1)
        ->and($stats['stale_cleaned'])->toBe(1)
        ->and(convStock($warehouse, $item))->toBe([8.0, 2.0])
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', 'CONVPOSTED')->exists())->toBeFalse()
        ->and($service->check()['ok'])->toBeTrue();
});

it('check flags unconverted rows while the switch is on, and on_order drift', function () {
    ['warehouse' => $warehouse, 'item' => $item] = convOldRuleStock(10, ['CONVCHK' => 2]);
    $service = app(OmnichannelOnOrderQtyConversionService::class);

    // Switch off: old-rule rows are only a note.
    expect($service->check()['ok'])->toBeTrue();

    convSwitch(true);
    expect(collect($service->check()['problems'])->pluck('type')->all())->toBe(['not_converted']);

    $service->convert();
    expect($service->check()['ok'])->toBeTrue();

    WarehouseItem::applyOnOrderDelta($warehouse->id, $item->id, 3);
    expect(collect($service->check()['problems'])->pluck('type')->all())->toContain('on_order_differs_from_ledger');
    $this->artisan('omnichannel:on-order-qty-check')->assertFailed();
});

it('reverts exactly what was moved, only with the switch off', function () {
    ['warehouse' => $warehouse, 'item' => $item] = convOldRuleStock(10, ['CONVR1' => 2, 'CONVR2' => 3]);
    convSwitch(true);
    app(OmnichannelOnOrderQtyConversionService::class)->convert();
    expect(convStock($warehouse, $item))->toBe([5.0, 5.0]);

    // Staff sold 1 unit in between: revert must not depend on totals.
    WarehouseItem::applyDelta($warehouse->id, $item->id, -1);

    $this->artisan('omnichannel:on-order-qty-revert', ['--execute' => true])->assertFailed();
    expect(convStock($warehouse, $item))->toBe([4.0, 5.0]);

    convSwitch(false);
    $this->artisan('omnichannel:on-order-qty-revert')->expectsOutputToContain('DRY RUN')->assertSuccessful();
    expect(convStock($warehouse, $item))->toBe([4.0, 5.0]);

    $this->artisan('omnichannel:on-order-qty-revert', ['--execute' => true])->assertSuccessful();

    expect(convStock($warehouse, $item))->toBe([9.0, 5.0])
        ->and((float) MarketplaceOnOrderReservation::query()->sum('qty_moved'))->toBe(0.0)
        ->and((float) $item->fresh()->qty)->toBe(10.0);
});
