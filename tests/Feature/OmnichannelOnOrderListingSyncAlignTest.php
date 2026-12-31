<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceListingSellableCalculator;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderCrossChannelListingSync;
use App\Services\Marketplace\OmnichannelOnOrderListingPushRetry;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use App\Services\Marketplace\TikTokListingStockWriter;
use App\Services\Marketplace\TikTokShopWebhookOnOrderApplicator;

/*
 * Listing sync after an order: the other shops are SET to Aria's number for the order's own gudang
 * (quantity − low-stock buffer), never "minus the order qty", and only shops mapped to that gudang.
 */

beforeEach(function () {
    config(['marketplace.on_order.enabled' => true]);
});

function syncAlignSwitch(bool $on): void
{
    app(OmnichannelSettingStore::class)->set(OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC, $on ? '1' : '0');
}

function syncAlignStock(Addrbook $warehouse, Item $item, float $quantity): void
{
    WarehouseItem::create(['warehouse_id' => $warehouse->id, 'item_id' => $item->id, 'quantity' => $quantity, 'on_order' => 0]);
}

function syncAlignTikTokPeer(Addrbook $warehouse, string $shopRef, string $platformWarehouseId = 'w1'): void
{
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => $shopRef,
        'shop_cipher' => 'cipher-'.$shopRef,
        'platform_warehouse_id' => $platformWarehouseId,
    ]);
}

/** @return array<int, array<string, mixed>> targets the mocked pusher was called with */
function syncAlignCapturePushes(): ArrayObject
{
    $seen = new ArrayObject;
    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')
        ->andReturnUsing(function (Item $item, array $target) use ($seen): array {
            $seen->append($target + ['item_id' => (int) $item->id]);

            return ['pushed' => 1, 'skipped' => 0, 'errors' => []];
        });
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    return $seen;
}

it('sends Aria quantity minus the low-stock buffer, not the shop number minus the order', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'ALIGN-NUM', 'qty' => 10]);
    syncAlignStock($warehouse, $item, 10);
    $calculator = app(MarketplaceListingSellableCalculator::class);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ALIGNNUMONE',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);
    app(App\Services\Marketplace\MarketplaceOnOrderLedgerSync::class)->syncPair($warehouse->id, $item->id);

    // qty 10, order of 1 → Aria 9 / on_order 1 → shops are set to 9.
    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('quantity'))->toBe(9.0)
        ->and($calculator->listingQtyForWarehouseItem($item->id, $warehouse->id))->toBe(9);

    // With "Threshold X" = 2 the shops are set to 7.
    app(OmnichannelSettingStore::class)->set(OmnichannelSettingStore::KEY_SHOPEE_LOW_STOCK_THRESHOLD, '2');
    expect($calculator->listingQtyForWarehouseItem($item->id, $warehouse->id))->toBe(7);
});

it('syncs the order locked gudang, not the gudang named in the webhook', function () {
    syncAlignSwitch(true);
    $a = Addrbook::factory()->warehouse()->create();
    $b = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'ALIGN-LOCK', 'shopee_item_id' => 771001, 'shopee_model_id' => 771002]);
    syncAlignStock($a, $item, 10);
    syncAlignStock($b, $item, 10);
    syncAlignTikTokPeer($a, 'peer-a', 'wa');
    syncAlignTikTokPeer($b, 'peer-b', 'wb');
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => '261231ALIGNLOCK',
        'shop_ref' => '66',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $a->id,
        'fulfilment_warehouse_frozen_at' => now()->subHour(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    $seen = syncAlignCapturePushes();

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(66, '261231ALIGNLOCK', 'PROCESSED', ['item_list' => [[
        'model_sku' => 'ALIGN-LOCK',
        'item_id' => 771001,
        'model_id' => 771002,
        'model_quantity_purchased' => 1,
    ]]], null, $b->id);

    $stock = fn (Addrbook $w) => WarehouseItem::query()->where('warehouse_id', $w->id)->where('item_id', $item->id)->first();
    expect(collect($seen)->pluck('warehouse_id')->unique()->values()->all())->toBe([(int) $a->id])
        ->and(collect($seen)->pluck('shop_ref')->all())->toBe(['peer-a'])
        ->and((float) $stock($a)->quantity)->toBe(9.0)
        ->and((float) $stock($a)->on_order)->toBe(1.0)
        // The other gudang: qty, on_order and listing are untouched.
        ->and((float) $stock($b)->quantity)->toBe(10.0)
        ->and((float) $stock($b)->on_order)->toBe(0.0);
});

it('never touches another gudang of the same Shopee shop', function () {
    syncAlignSwitch(true);
    $a = Addrbook::factory()->warehouse()->create();
    $b = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'ALIGN-SAMESHOP']);
    syncAlignStock($a, $item, 10);
    syncAlignStock($b, $item, 10);
    // One Shopee shop (66) with two mapped gudang, plus a TikTok shop on each.
    foreach ([[$a, 'LOC-A'], [$b, 'LOC-B']] as [$wh, $loc]) {
        MarketplaceWarehouseSync::query()->create([
            'warehouse_id' => $wh->id,
            'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
            'shop_ref' => '66',
            'platform_warehouse_id' => '0',
            'platform_location_id' => $loc,
        ]);
    }
    syncAlignTikTokPeer($a, 'peer-a', 'wa');
    syncAlignTikTokPeer($b, 'peer-b', 'wb');
    $seen = syncAlignCapturePushes();

    app(OmnichannelOnOrderCrossChannelListingSync::class)->pushAfterReserve(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        '66',
        $a->id,
        [(int) $item->id],
        '261231ALIGNSAME',
    );

    // Only the TikTok shop on gudang A. Nothing for gudang B, and nothing for Shopee shop 66 itself.
    expect(collect($seen)->map(fn ($t) => $t['channel'].':'.$t['shop_ref'].':'.$t['warehouse_id'])->all())
        ->toBe(['tiktok:peer-a:'.$a->id]);
});

it('pushes the new number to the other shops after a partial cancel', function () {
    syncAlignSwitch(true);
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => 'ALIGN-PARTIAL',
        'tiktok_shop_product_id' => 'PROD-ALIGN-PARTIAL',
        'tiktok_shop_sku_id' => 'SKU-ALIGN-PARTIAL',
    ]);
    syncAlignStock($warehouse, $item, 10);
    syncAlignTikTokPeer($warehouse, 'peer-tts');
    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'ALIGNPARTIAL',
        'shop_ref' => '9001',
        'order_status' => 'AWAITING_SHIPMENT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    $applicator = app(TikTokShopWebhookOnOrderApplicator::class);
    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'ALIGNPARTIAL', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 2],
    ]);
    $seen = syncAlignCapturePushes();

    $applicator->applyLines(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, 'ALIGNPARTIAL', $warehouse->id, [
        ['item_id' => $item->id, 'sku' => $item->code, 'qty' => 1],
    ]);

    expect((float) WarehouseItem::query()->where('item_id', $item->id)->value('quantity'))->toBe(9.0)
        ->and(collect($seen)->pluck('shop_ref')->all())->toBe(['peer-tts']);
});

function syncAlignFailedPush(Item $item, string $shopRef, int $minutesAgo, string $trigger = MarketplaceListingStockPusher::TRIGGER_ON_ORDER_CROSS_CHANNEL_RESERVE, string $outcome = 'failed', int $qty = 9): MarketplaceListingStockPush
{
    $row = MarketplaceListingStockPush::query()->create([
        'item_id' => $item->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => $shopRef,
        'platform_location_id' => '',
        'trigger' => $trigger,
        'idempotency_key' => 'test-'.uniqid('', true),
        'order_ref' => 'ALIGNRETRY',
        'requested_qty' => $qty,
        'outcome' => $outcome,
        'pushed_at' => $outcome === 'success' ? now()->subMinutes($minutesAgo) : null,
    ]);
    $row->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

    return $row;
}

/** @return array{item: Item, warehouse: Addrbook} */
function syncAlignRetryFixture(string $code): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create([
        'code' => $code,
        'tiktok_shop_product_id' => 'PROD-'.$code,
        'tiktok_shop_sku_id' => 'SKU-'.$code,
    ]);
    syncAlignStock($warehouse, $item, 7);
    syncAlignTikTokPeer($warehouse, 'peer-retry');

    return compact('item', 'warehouse');
}

it('retries a failed push with the number Aria has now, not the old one', function () {
    syncAlignSwitch(true);
    ['item' => $item] = syncAlignRetryFixture('ALIGN-RETRY');
    // The failed push wanted 9; Aria has 7 by now.
    syncAlignFailedPush($item, 'peer-retry', 10, qty: 9);

    $writer = Mockery::mock(TikTokListingStockWriter::class);
    $writer->shouldReceive('pushSellable')
        ->once()
        ->withArgs(fn ($i, $shopRef, $cipher, $platformWarehouse, $qty) => $shopRef === 'peer-retry' && $qty === 7)
        ->andReturn(['ok' => true, 'http_status' => 200, 'snippet' => null, 'error' => null]);
    app()->instance(TikTokListingStockWriter::class, $writer);

    $stats = app(OmnichannelOnOrderListingPushRetry::class)->run();

    $retryRow = MarketplaceListingStockPush::query()
        ->where('trigger', MarketplaceListingStockPusher::TRIGGER_ON_ORDER_CROSS_CHANNEL_RETRY)
        ->first();
    expect($stats['retried'])->toBe(1)
        ->and($stats['succeeded'])->toBe(1)
        ->and($retryRow)->not->toBeNull()
        ->and($retryRow->outcome)->toBe('success')
        ->and((int) $retryRow->requested_qty)->toBe(7);

    // Latest push is a success now: nothing more to retry.
    expect(app(OmnichannelOnOrderListingPushRetry::class)->run()['candidates'])->toBe(0);
});

it('does not retry when a later push succeeded, when it is too soon, or when the sync switch is off', function () {
    ['item' => $itemDone] = syncAlignRetryFixture('ALIGN-RETRY-DONE');
    syncAlignFailedPush($itemDone, 'peer-retry', 30);
    syncAlignFailedPush($itemDone, 'peer-retry', 20, outcome: 'success');

    $warehouse = Addrbook::factory()->warehouse()->create();
    $itemSoon = Item::factory()->create(['code' => 'ALIGN-RETRY-SOON']);
    syncAlignStock($warehouse, $itemSoon, 7);
    syncAlignTikTokPeer($warehouse, 'peer-soon');
    syncAlignFailedPush($itemSoon, 'peer-soon', 1);

    $writer = Mockery::mock(TikTokListingStockWriter::class);
    $writer->shouldNotReceive('pushSellable');
    app()->instance(TikTokListingStockWriter::class, $writer);

    syncAlignSwitch(false);
    expect(app(OmnichannelOnOrderListingPushRetry::class)->run()['candidates'])->toBe(0);

    syncAlignSwitch(true);
    $stats = app(OmnichannelOnOrderListingPushRetry::class)->run();
    expect($stats['retried'])->toBe(0)
        ->and($stats['waiting'])->toBe(1)
        ->and($stats['candidates'])->toBe(1);
});

it('gives up after three retries', function () {
    syncAlignSwitch(true);
    ['item' => $item] = syncAlignRetryFixture('ALIGN-RETRY-MAX');
    syncAlignFailedPush($item, 'peer-retry', 600);
    foreach ([500, 400, 300] as $minutesAgo) {
        syncAlignFailedPush($item, 'peer-retry', $minutesAgo, MarketplaceListingStockPusher::TRIGGER_ON_ORDER_CROSS_CHANNEL_RETRY);
    }

    $writer = Mockery::mock(TikTokListingStockWriter::class);
    $writer->shouldNotReceive('pushSellable');
    app()->instance(TikTokListingStockWriter::class, $writer);

    $stats = app(OmnichannelOnOrderListingPushRetry::class)->run();
    expect($stats['gave_up'])->toBe(1)->and($stats['retried'])->toBe(0);

    $this->artisan('omnichannel:retry-listing-pushes', ['--dry-run' => true])
        ->expectsOutputToContain('DRY RUN')
        ->assertSuccessful();
});
