<?php

use App\Jobs\PersistTikTokShopWebhookInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceCancelBeforePickup;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\OmnichannelAwbScanService;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\PermissionGenerator;

/**
 * AWB printed and scanned, then the marketplace cancels before the courier comes: the unit goes back by
 * itself. Shelf starts at 10, the order is for 1. Pushes run through the real webhook job.
 */
beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_return.enabled' => false,
        'marketplace.webhook.unified_storage' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    User::factory()->create();
    $this->user = User::factory()->create();
    $this->user->givePermissionTo('omnichannel-orders');

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'PICKUP-SKU',
        'price' => 50000,
        'qty' => 10,
        'tiktok_shop_product_id' => 'PROD-1',
        'tiktok_shop_sku_id' => 'SKU-1',
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 10, 'on_order' => 0]);
    seedNativeShopCustomerMapping(MarketplaceWarehouseSync::CHANNEL_TIKTOK, '9001', (int) $this->warehouse->id, (int) $this->customer->id);
});

function pickupPush(string $status): void
{
    test()->travel(1)->minutes();
    app()->call([new PersistTikTokShopWebhookInboxJob([
        'type' => 1,
        'tts_notification_id' => uniqid('n', true),
        'shop_id' => '9001',
        'timestamp' => now()->timestamp,
        'data' => ['order_id' => 'PICKUPREF', 'order_status' => $status, 'update_time' => now()->timestamp],
    ]), 'handle']);
}

function pickupOrder(): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', 'PICKUPREF')->firstOrFail();
}

/** Order arrived, its unit reserved, AWB printed. */
function pickupPrintedOrder(): void
{
    $test = test();
    pickupPush('AWAITING_SHIPMENT');
    MarketplaceOrderShadow::query()->updateOrCreate(
        ['channel' => 'tiktok', 'external_order_sn' => 'PICKUPREF'],
        [
            'shop_id' => 9001,
            'channel_status' => 'AWAITING_SHIPMENT',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_summary' => ['lines' => [[
                'sku' => 'PICKUP-SKU',
                'qty' => 1,
                'amount' => 50000,
                'tiktok_shop_product_id' => 'PROD-1',
                'tiktok_shop_sku_id' => 'SKU-1',
            ]]],
            'last_event_at' => now(),
        ],
    );
    pickupOrder()->forceFill(['aria_warehouse_id' => $test->warehouse->id, 'marketplace_ordered_at' => now()->subHour()])->save();
    MarketplaceOnOrderReservation::query()->create([
        'channel' => 'tiktok',
        'order_ref' => 'PICKUPREF',
        'warehouse_id' => $test->warehouse->id,
        'item_id' => $test->item->id,
        'qty' => 1,
    ]);
    app(MarketplaceOnOrderLedgerSync::class)->syncPair((int) $test->warehouse->id, (int) $test->item->id);
    pickupPush('AWAITING_COLLECTION');
    pickupOrder()->forceFill(['awb_document_ready_at' => now(), 'awb_printed_at' => now()])->save();
}

function pickupScan(): \Illuminate\Testing\TestResponse
{
    $test = test();

    return $test->actingAs($test->user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $test->warehouse->id,
        'barcodes' => ['PICKUPREF'],
    ]);
}

/** @return array{0: float, 1: float, 2: int, 3: int} quantity, on_order, number of SELL, number of RETURN */
function pickupStock(): array
{
    $row = WarehouseItem::query()->where('item_id', test()->item->id)->firstOrFail();

    return [
        (float) $row->quantity,
        (float) $row->on_order,
        Transaction::query()->where('type', Transaction::TYPE_SELL)->count(),
        Transaction::query()->where('type', Transaction::TYPE_RETURN)->count(),
    ];
}

function pickupCron(): void
{
    test()->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
}

it('undoes the posted SELL with a RETURN when the cancel comes before the courier', function () {
    pickupPrintedOrder();
    pickupScan()->assertJsonCount(1, 'created');
    pickupCron();
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);

    pickupPush('CANCEL');
    expect(pickupStock())->toBe([10.0, 0.0, 1, 1]);

    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->firstOrFail();
    $return = Transaction::query()->where('type', Transaction::TYPE_RETURN)->firstOrFail();
    expect(abs((float) $return->total))->toBe(abs((float) $sell->total))
        ->and($return->description)->toBe($sell->invoice)
        ->and((int) $return->receiver_id)->toBe((int) $this->warehouse->id)
        ->and((int) pickupOrder()->posted_return_transaction_id)->toBe((int) $return->id)
        ->and(pickupOrder()->return_verify_note)->toBe(MarketplaceCancelBeforePickup::NOTE);

    // The same push again, the cron and the command add nothing.
    pickupPush('CANCEL');
    pickupCron();
    $this->artisan('omnichannel:return-cancelled-before-pickup', ['--execute' => true])->assertSuccessful();
    expect(pickupStock())->toBe([10.0, 0.0, 1, 1]);
});

it('gives the RETURN exactly the total of the SELL', function (array $header, float $total, array $line) {
    pickupPrintedOrder();
    pickupScan();
    pickupCron();
    // The SELL as it is after vouchers (adjustment), or typed in by hand with a discount and PPN.
    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->firstOrFail();
    $sell->forceFill($header + ['total' => Transaction::signedAmount(Transaction::TYPE_SELL, $total)])->save();
    $sell->details()->firstOrFail()->forceFill($line)->save();
    $this->item->update(['price' => 99000]);

    pickupPush('CANCEL');

    $sell->refresh();
    $return = Transaction::query()->where('type', Transaction::TYPE_RETURN)->firstOrFail();
    expect((float) $return->total)->toBe($total)
        ->and((float) $return->adjustment)->toBe((float) $sell->adjustment)
        ->and((float) $return->discount)->toBe((float) $sell->discount)
        ->and((float) $return->ppn)->toBe((float) $sell->ppn)
        ->and($return->details()->get(['item_id', 'quantity', 'price', 'discount', 'total'])->toArray())
        ->toBe($sell->details()->get(['item_id', 'quantity', 'price', 'discount', 'total'])->toArray())
        ->and(pickupStock())->toBe([10.0, 0.0, 1, 1]);
})->with([
    'voucher in the adjustment' => [['adjustment' => -7500], 42500.0, []],
    'percentage discount and PPN' => [['discount' => 10, 'ppn' => 4950], 49950.0, []],
    'discount on the line' => [[], 40000.0, ['discount' => 20, 'total' => 40000]],
]);

it('works without stored item lines, because it reads the SELL', function () {
    pickupPrintedOrder();
    pickupScan();
    pickupCron();
    MarketplaceOrderShadow::query()->delete();

    pickupPush('CANCEL');
    expect(pickupStock())->toBe([10.0, 0.0, 1, 1]);
});

it('frees the reservation when no SELL was posted yet, and the cron posts none afterwards', function () {
    pickupPrintedOrder();
    pickupScan();
    pickupPush('CANCEL');
    pickupCron();

    expect(pickupStock())->toBe([10.0, 0.0, 0, 0])
        ->and(pickupOrder()->error_status)->toBeNull();
});

it('keeps the unit out of stock when the marketplace had reported the parcel shipped', function () {
    pickupPrintedOrder();
    pickupScan();
    pickupCron();
    pickupPush('IN_TRANSIT');
    pickupPush('CANCEL');
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);

    $this->artisan('omnichannel:return-cancelled-before-pickup', ['--execute' => true])->assertSuccessful();
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);
});

it('keeps the unit out of stock after "Sudah diserahkan kurir"', function () {
    pickupPrintedOrder();
    app(OmnichannelReadyToShipClearService::class)->clear($this->user, pickupOrder());
    pickupCron();
    pickupPush('CANCEL');

    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);
});

it('does not add a second RETURN when one was typed in by hand', function () {
    pickupPrintedOrder();
    pickupScan();
    pickupCron();
    $sell = Transaction::query()->where('type', Transaction::TYPE_SELL)->firstOrFail();
    $sell->replicate()->fill(['type' => Transaction::TYPE_RETURN, 'submit_type' => Transaction::SUBMIT_TYPE_MANUAL])->save();

    pickupPush('CANCEL');
    expect(pickupStock())->toBe([9.0, 0.0, 1, 1]);
});

it('refuses to scan a cancelled order and tells the packer why', function () {
    pickupPrintedOrder();
    pickupPush('CANCEL');

    pickupScan()
        ->assertJsonCount(0, 'created')
        ->assertJsonPath('skipped.0.reason', OmnichannelAwbScanService::REASON_CANCELLED);
    expect(pickupOrder()->awb_scanned_at)->toBeNull()
        ->and(pickupStock())->toBe([10.0, 0.0, 0, 0]);
});

it('lists earlier orders and gives their unit back only with --execute', function () {
    pickupPrintedOrder();
    pickupScan();
    pickupCron();
    pickupPush('AWAITING_COLLECTION');
    // Cancelled before this rule existed: nothing reacted to the status change.
    pickupOrder()->forceFill(['order_status' => 'CANCEL'])->saveQuietly();

    $this->artisan('omnichannel:return-cancelled-before-pickup')
        ->expectsOutputToContain('PICKUP-SKU x1')
        ->assertSuccessful();
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);

    $this->artisan('omnichannel:return-cancelled-before-pickup', ['--order' => ['OTHER'], '--execute' => true])->assertSuccessful();
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);

    $this->artisan('omnichannel:return-cancelled-before-pickup', ['--order' => ['PICKUPREF'], '--execute' => true])->assertSuccessful();
    expect(pickupStock())->toBe([10.0, 0.0, 1, 1]);
});
