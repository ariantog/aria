<?php

use App\Jobs\PersistTikTokShopWebhookInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceCancelBeforePickup;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\MarketplaceOrderRefPullService;
use App\Services\Marketplace\MarketplaceOrderStatusCheck;
use App\Services\Marketplace\MarketplaceRemoteOrderReader;
use App\Services\Marketplace\OmnichannelAwbScanService;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;

/** TikTok's Get Order Detail for the order. null: TikTok does not answer. */
class PickupFakeTikTokApi extends TikTokShopOpenApiService
{
    /** @var array<string, mixed>|null */
    public ?array $detail = ['status' => 'CANCELLED'];

    public function getOrderDetail(string $orderId, ?string $shopCipher = null, ?string $shopRef = null, ?int $ariaWarehouseId = null): ?array
    {
        return $this->detail === null ? null : ['code' => 0, 'data' => ['orders' => [$this->detail + ['id' => $orderId, 'line_items' => []]]]];
    }
}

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

/** Scanned and sold, no push for three days; then Aria hears of the cancel in one of four ways. */
function pickupCancelledLater(string $how, ?array $detail = ['status' => 'CANCELLED']): void
{
    $api = new PickupFakeTikTokApi(app(TikTokShopOAuthService::class));
    $api->detail = $detail;
    app()->instance(TikTokShopOpenApiService::class, $api);
    test()->travel(3)->days();

    match ($how) {
        'push' => pickupPush('CANCEL'),
        'cron' => test()->artisan('app:reconcile-omnichannel-buyer-cancel')->assertSuccessful(),
        'Ambil status terbaru' => app(MarketplaceOrderStatusCheck::class)->check(pickupOrder()),
        'Ambil data terbaru' => app(MarketplaceOrderRefPullService::class)->pull('tiktok', 'PICKUPREF', '9001'),
    };
    expect(pickupOrder()->order_status)->toStartWith('CANCEL');
}

function pickupSold(): void
{
    pickupPrintedOrder();
    pickupScan();
    pickupCron();
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);
}

/** The order waits on the Returns page for a person. */
function pickupWaitsOnReturnsPage(): void
{
    expect(app(MarketplaceOrderStatusCheck::class)->whereItIs(pickupOrder()))->toContain('Menunggu di halaman Retur.');
    test()->actingAs(test()->user)->get(route('omnichannel.returns.index', ['tab' => 'pending']))->assertOk()->assertSee('PICKUPREF');
}

it('leaves the RETURN to a person when Aria never knew the status of the order', function (string $how) {
    pickupSold();
    // As the orders from before the omnichannel: a SELL, an empty status, and only notices without a status.
    pickupOrder()->forceFill(['order_status' => null])->saveQuietly();
    MarketplaceWebhookEvent::query()->update(['order_status' => null]);

    pickupCancelledLater($how);
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);
    pickupWaitsOnReturnsPage();

    $this->artisan('omnichannel:return-cancelled-before-pickup', ['--execute' => true])->assertSuccessful();
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);
})->with(['push', 'Ambil status terbaru', 'Ambil data terbaru']);

it('leaves the RETURN to a person when the courier took the parcel and the shipped push got lost', function (string $how) {
    pickupSold();
    $pickedUp = now()->addDay()->startOfMinute();

    pickupCancelledLater($how, ['status' => 'CANCELLED', 'collection_time' => $pickedUp->timestamp]);
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0])
        ->and(MarketplaceWebhookEvent::query()->where('event_type', 'courier_pickup_time')->sole()->only(['order_status', 'received_at']))
        ->toEqual(['order_status' => 'IN_TRANSIT', 'received_at' => $pickedUp]);
    pickupWaitsOnReturnsPage();

    $this->artisan('omnichannel:return-cancelled-before-pickup', ['--execute' => true])->assertSuccessful();
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);
})->with(['push', 'cron', 'Ambil status terbaru', 'Ambil data terbaru']);

it('still gives the unit back by itself when the marketplace has no pickup time', function (string $how) {
    pickupSold();
    pickupCancelledLater($how, ['status' => 'CANCELLED', 'collection_time' => 0]);

    expect(pickupStock())->toBe([10.0, 0.0, 1, 1]);
})->with(['push', 'cron', 'Ambil status terbaru', 'Ambil data terbaru']);

it('waits when the marketplace does not answer, and the command gives the unit back later', function () {
    pickupSold();
    pickupCancelledLater('push', null);
    expect(pickupStock())->toBe([9.0, 0.0, 1, 0]);
    pickupWaitsOnReturnsPage();

    app(TikTokShopOpenApiService::class)->detail = ['status' => 'CANCELLED'];
    $this->artisan('omnichannel:return-cancelled-before-pickup', ['--execute' => true])->assertSuccessful();
    expect(pickupStock())->toBe([10.0, 0.0, 1, 1]);
});

it('keeps the units of an unsold order reserved when a re-read shows that the courier took it', function () {
    pickupPrintedOrder();
    expect(pickupStock())->toBe([9.0, 1.0, 0, 0]);

    pickupCancelledLater('cron', ['status' => 'CANCELLED', 'collection_time' => now()->timestamp]);
    expect(pickupStock())->toBe([9.0, 1.0, 0, 0]);
});

it('asks Shopee for its pickup time', function (int $time, bool $pickedUp) {
    $this->mock(ShopeeAdminOpenApiService::class, function ($api) use ($time): void {
        $api->shouldReceive('isConfigured')->andReturnTrue();
        $api->shouldReceive('getOrderDetail')->once()->with('SHP1', 100, 'order_status,pickup_done_time')->andReturn([
            'response' => ['order_list' => [['order_sn' => 'SHP1', 'order_status' => 'CANCELLED', 'pickup_done_time' => $time]]],
        ]);
    });
    $order = (new MarketplaceChannelOrder)->forceFill(['channel' => 'shopee', 'order_ref' => 'SHP1', 'shop_ref' => '100']);

    $answer = app(MarketplaceRemoteOrderReader::class)->read($order);
    expect($answer['status'])->toBe('CANCELLED')->and($answer['picked_up_at']?->timestamp)->toBe($pickedUp ? $time : null);
})->with([[1767000000, true], [0, false]]);
