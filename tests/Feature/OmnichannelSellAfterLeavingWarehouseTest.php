<?php

use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderAwbDocumentState;
use App\Services\Marketplace\MarketplaceChannelOrderAwbErrorState;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;
use App\Services\Marketplace\MarketplaceOnOrderLedgerSync;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Bus;

/**
 * ari, 2027-01-02: "sell should not be blocked, unless if it's cancelled before leaving the warehouse".
 *
 * An order left the warehouse when its AWB was scanned, when somebody clicked "Sudah diserahkan kurir", or
 * when the marketplace reports it as shipped or later. The cron then posts its SELL, once. Before this rule
 * the cron waited for a scan (on Shopee also for Unduh AWB in Aria): on 2027-01-02 production had 160 scanned
 * Shopee orders and 113 shipped, unscanned orders without a SELL.
 *
 * Every step goes through what production uses: the webhook recorder, the Aria Mobile scan endpoint and
 * the `omnichannel:post-shipped-orders` command.
 */
beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
    ]);
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);
    $this->user = User::factory()->create(['id' => User::SUPERADMIN_ID]);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'LEFT-SKU', 'price' => 50000, 'shopee_item_id' => 11, 'shopee_model_id' => 12,
        'tiktok_shop_product_id' => 'P-1', 'tiktok_shop_sku_id' => 'S-1',
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 50, 'on_order' => 0]);
    foreach (['shopee', 'tiktok'] as $channel) {
        seedNativeShopCustomerMapping($channel, '100', (int) $this->warehouse->id, (int) $this->customer->id);
    }
});

function leftChannel(string $platform): string
{
    return $platform === 'shopee' ? 'shopee' : 'tiktok';
}

/** A paid order for 1 unit, as it is stored after its first push and detail read. */
function leftArrive(string $platform, string $ref, array $overrides = []): MarketplaceChannelOrder
{
    $status = $platform === 'shopee' ? 'READY_TO_SHIP' : 'AWAITING_SHIPMENT';
    MarketplaceOrderShadow::create([
        'channel' => leftChannel($platform),
        'shop_id' => 100,
        'external_order_sn' => $ref,
        'channel_status' => $status,
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => ['lines' => [[
            'sku' => 'LEFT-SKU', 'qty' => 1, 'amount' => 50000, 'shopee_item_id' => 11, 'shopee_model_id' => 12,
            'tiktok_shop_product_id' => 'P-1', 'tiktok_shop_sku_id' => 'S-1',
        ]]],
        'last_event_at' => now(),
    ]);

    return createMarketplaceChannelOrder(array_merge([
        'channel' => leftChannel($platform),
        'commerce_platform' => match ($platform) {
            'tokopedia' => 'TOKOPEDIA', 'tiktok' => 'TIKTOK_SHOP', default => null,
        },
        'shop_ref' => '100',
        'order_ref' => $ref,
        'order_status' => $status,
        'aria_warehouse_id' => test()->warehouse->id,
        'shipping_agent' => 'JNE',
        'detail_enriched_at' => now(),
        'tracking_number' => 'TRK'.$ref,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ], $overrides));
}

/** A marketplace status push, through the recorder the webhook route uses. */
function leftPush(string $platform, string $ref, string $status): void
{
    static $n = 0;
    $n++;
    $recorder = app(MarketplaceWebhookRecorder::class);
    if ($platform === 'shopee') {
        $recorder->recordShopee(
            ['code' => 3, 'data' => ['ordersn' => $ref, 'status' => $status], 'timestamp' => time() + $n],
            true, 100, 3, $ref, $status,
        );

        return;
    }
    $recorder->recordTikTok([
        'type' => 1, 'tts_notification_id' => 'left-'.$n.'-'.$ref, 'shop_id' => '100',
        'data' => ['order_id' => $ref, 'order_status' => $status],
    ], true);
}

/** Minta AWB succeeded. No Unduh AWB in Aria follows: the label is printed outside Aria. */
function leftMinta(string $platform, string $ref): void
{
    app(MarketplaceChannelOrderAwbDocumentState::class)->markDocumentReady(leftChannel($platform), [$ref]);
    app(MarketplaceChannelOrderAwbErrorState::class)->clearForSuccessfulAwb(leftChannel($platform), [$ref]);
    leftPush($platform, $ref, $platform === 'shopee' ? 'PROCESSED' : 'AWAITING_COLLECTION');
}

function leftReserve(string $platform, string $ref): void
{
    MarketplaceOnOrderReservation::query()->create([
        'channel' => leftChannel($platform), 'order_ref' => $ref, 'warehouse_id' => test()->warehouse->id,
        'item_id' => test()->item->id, 'qty' => 1,
    ]);
    app(MarketplaceOnOrderLedgerSync::class)->syncPair((int) test()->warehouse->id, (int) test()->item->id);
}

function leftCron(int $times = 1): void
{
    for ($i = 0; $i < $times; $i++) {
        test()->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    }
}

/** The Aria Mobile scan endpoint. */
function leftScan(string $barcode): \Illuminate\Testing\TestResponse
{
    return test()->actingAs(test()->user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => test()->warehouse->id,
        'barcodes' => [$barcode],
    ]);
}

function leftOrder(string $ref): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', $ref)->sole();
}

/** @return list<string> the pills of Current orders that list the order */
function leftTabs(string $ref): array
{
    $tabs = [];
    foreach (['error', 'unprocessed', 'ready_to_ship', 'in_transit', 'completed', 'cancelled'] as $bucket) {
        $rows = test()->actingAs(test()->user)
            ->get(route('omnichannel.orders.index', ['ops_bucket' => $bucket]))
            ->assertOk()
            ->viewData('rows')->items();
        if (collect($rows)->pluck('order_ref')->contains($ref)) {
            $tabs[] = $bucket;
        }
    }

    return $tabs;
}

function leftSellCount(): int
{
    return Transaction::query()->where('type', Transaction::TYPE_SELL)->count();
}

/** The cron picks the order at its next run. */
function leftIsCronCandidate(string $ref): bool
{
    $order = leftOrder($ref);

    return (bool) $order->post_sell_shipped && (bool) $order->post_sell_kpi_eligible
        && ! (bool) $order->post_sell_kpi_error && blank($order->post_sell_block_reason);
}

dataset('left platforms', ['shopee', 'tiktok', 'tokopedia']);

// The six steps ari was worried about: processed, AWB fine, not scanned, cron runs, scan, Siap Kirim.
it('moves a late-scanned order to Siap Kirim at once and posts its sale at the next cron run', function (string $platform) {
    $ref = 'SIX-'.$platform;
    leftArrive($platform, $ref);
    leftMinta($platform, $ref);

    leftCron(2);
    expect(leftSellCount())->toBe(0)
        ->and(leftOrder($ref)->error_status)->toBeNull()
        ->and(leftTabs($ref))->toBe(['unprocessed']);

    leftScan($ref)->assertCreated();
    $order = leftOrder($ref);
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($order->awb_printed_at)->toBeNull()
        ->and($order->workflow_status)->toBe(Status::READY_TO_SHIP)
        ->and($order->error_status)->toBeNull()
        ->and(leftTabs($ref))->toBe(['ready_to_ship'])
        ->and(leftIsCronCandidate($ref))->toBeTrue();

    leftCron();
    expect((int) leftOrder($ref)->posted_transaction_id)->toBeGreaterThan(0)
        ->and(leftSellCount())->toBe(1)
        ->and(leftOrder($ref)->error_status)->toBeNull();

    leftCron();
    expect(leftSellCount())->toBe(1);
})->with('left platforms');

it('posts the sale of a scanned order when the pickup and the completion arrive before the cron', function (string $platform) {
    $ref = 'FAST-'.$platform;
    leftArrive($platform, $ref);
    leftMinta($platform, $ref);
    leftScan($ref)->assertCreated();
    leftPush($platform, $ref, $platform === 'shopee' ? 'SHIPPED' : 'IN_TRANSIT');
    leftPush($platform, $ref, 'COMPLETED');

    expect(leftOrder($ref)->error_status)->toBeNull()
        ->and(leftIsCronCandidate($ref))->toBeTrue();

    leftCron(2);
    expect((int) leftOrder($ref)->posted_transaction_id)->toBeGreaterThan(0)
        ->and(leftSellCount())->toBe(1)
        ->and(leftOrder($ref)->workflow_status)->toBe(Status::COMPLETED);
})->with('left platforms');

it('posts the sale of an order nobody scanned once the marketplace says it is shipped', function (string $platform) {
    $ref = 'NOSCAN-'.$platform;
    leftArrive($platform, $ref);
    leftMinta($platform, $ref);
    leftCron();
    expect(leftSellCount())->toBe(0);

    leftPush($platform, $ref, $platform === 'shopee' ? 'SHIPPED' : 'IN_TRANSIT');
    $order = leftOrder($ref);
    expect($order->awb_scanned_at)->toBeNull()
        ->and($order->ready_to_ship_cleared_at)->toBeNull()
        ->and($order->workflow_status)->toBe(Status::IN_TRANSIT)
        ->and($order->error_status)->toBeNull()
        ->and(leftTabs($ref))->not->toContain('error')
        ->and(leftIsCronCandidate($ref))->toBeTrue();

    leftCron();
    expect((int) leftOrder($ref)->posted_transaction_id)->toBeGreaterThan(0)
        ->and(leftSellCount())->toBe(1)
        ->and(leftTabs($ref))->toBe(['in_transit']);

    // A scan that comes after the sale changes nothing.
    leftScan($ref);
    leftPush($platform, $ref, 'COMPLETED');
    leftCron(2);
    expect(leftSellCount())->toBe(1)
        ->and(leftOrder($ref)->error_status)->toBeNull()
        ->and(leftTabs($ref))->toBe(['completed']);
})->with('left platforms');

it('shows the real reason and posts nothing while stock is short, then posts once the stock is there', function () {
    WarehouseItem::query()->where('item_id', $this->item->id)->update(['quantity' => 0]);
    leftArrive('shopee', 'SHORT');
    leftMinta('shopee', 'SHORT');
    leftPush('shopee', 'SHORT', 'SHIPPED');

    leftCron(2);
    expect(leftSellCount())->toBe(0)
        ->and(leftOrder('SHORT')->error_status)->toBe(Status::ERROR_STOCK_SHORTAGE)
        ->and(leftTabs('SHORT'))->toContain('error');

    WarehouseItem::applyDelta($this->warehouse->id, $this->item->id, 5);
    // The first run looks at the stored error again, the second posts.
    leftCron(2);
    expect((int) leftOrder('SHORT')->posted_transaction_id)->toBeGreaterThan(0)
        ->and(leftSellCount())->toBe(1)
        ->and(leftOrder('SHORT')->error_status)->toBeNull();
});

it('posts nothing for an order cancelled before it left, and the sale of one cancelled after it left', function (string $platform) {
    $shipped = $platform === 'shopee' ? 'SHIPPED' : 'IN_TRANSIT';
    foreach (['NEVER-LEFT', 'SCANNED-ONLY', 'LEFT-FIRST'] as $ref) {
        leftArrive($platform, $ref);
        leftReserve($platform, $ref);
        leftMinta($platform, $ref);
    }
    // Scanned while packing, cancelled before the courier came: the scan alone is not "left" on a cancel.
    MarketplaceChannelOrder::withoutEvents(fn () => leftOrder('SCANNED-ONLY')->forceFill(['awb_scanned_at' => now()])->save());
    leftPush($platform, 'LEFT-FIRST', $shipped);
    foreach (['NEVER-LEFT', 'SCANNED-ONLY', 'LEFT-FIRST'] as $ref) {
        leftPush($platform, $ref, 'CANCELLED');
    }

    expect(leftIsCronCandidate('NEVER-LEFT'))->toBeFalse()
        ->and(leftIsCronCandidate('SCANNED-ONLY'))->toBeFalse()
        ->and(leftIsCronCandidate('LEFT-FIRST'))->toBeTrue()
        ->and(MarketplaceOnOrderReservation::query()->pluck('order_ref')->all())->toBe(['LEFT-FIRST']);

    leftCron(2);
    expect((int) leftOrder('NEVER-LEFT')->posted_transaction_id)->toBe(0)
        ->and((int) leftOrder('SCANNED-ONLY')->posted_transaction_id)->toBe(0)
        ->and((int) leftOrder('LEFT-FIRST')->posted_transaction_id)->toBeGreaterThan(0)
        ->and(leftSellCount())->toBe(1)
        ->and(MarketplaceChannelOrder::query()->whereNotNull('error_status')->count())->toBe(0)
        // The two that never left have their unit back; the sold one comes back through Returns → Verify.
        ->and((float) WarehouseItem::query()->where('item_id', $this->item->id)->value('quantity'))->toBe(49.0)
        ->and((float) WarehouseItem::query()->where('item_id', $this->item->id)->value('on_order'))->toBe(0.0);
})->with('left platforms');

it('never posts a second sale for an order that is sold already, and none for one closed by hand', function () {
    // Sold before the rule changed, each in a way the stored flags do not know about.
    $typed = leftArrive('shopee', 'TYPED');
    leftArrive('tiktok', 'JUBELIO-TT');
    leftArrive('tokopedia', 'JUBELIO-TP');
    // Closed with "Tandai selesai" (Tutup tanpa SELL) while it was still listed in the Error tab.
    leftArrive('shopee', 'CLOSED', ['ops_manually_finished_at' => now(), 'ops_manually_finished_by' => $this->user->id]);
    leftArrive('shopee', 'OWED');
    foreach (['TYPED' => 'shopee', 'JUBELIO-TT' => 'tiktok', 'JUBELIO-TP' => 'tokopedia', 'CLOSED' => 'shopee', 'OWED' => 'shopee'] as $ref => $platform) {
        leftPush($platform, $ref, 'COMPLETED');
    }
    expect(leftIsCronCandidate('TYPED'))->toBeTrue()
        ->and(leftIsCronCandidate('JUBELIO-TT'))->toBeTrue();

    // Mass inserts and a stored flag that nobody refreshed: the cron itself has to notice the sale.
    $sell = fn (string $invoice): array => Transaction::factory()->make(['type' => Transaction::TYPE_SELL, 'invoice' => $invoice])->getAttributes();
    Transaction::query()->insert([
        $sell($typed->expected_sell_invoice),
        $sell('TT-JUBELIO-TT-18695'),
        $sell('TP-JUBELIO-TP'),
    ]);
    expect(leftSellCount())->toBe(3)
        ->and(leftIsCronCandidate('CLOSED'))->toBeFalse();

    leftCron(3);

    expect(leftSellCount())->toBe(4)
        ->and((int) leftOrder('OWED')->posted_transaction_id)->toBeGreaterThan(0)
        ->and((int) leftOrder('CLOSED')->posted_transaction_id)->toBe(0)
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', $typed->expected_sell_invoice)->count())->toBe(1)
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', 'like', '%JUBELIO-TT%')->count())->toBe(1)
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', 'like', '%JUBELIO-TP%')->count())->toBe(1)
        ->and(MarketplaceChannelOrder::query()->whereNotNull('error_status')->count())->toBe(0);
});
