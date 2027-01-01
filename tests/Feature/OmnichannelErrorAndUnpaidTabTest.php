<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\ShopeeFlexiShop;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderAwbDocumentState;
use App\Services\Marketplace\MarketplaceChannelOrderAwbErrorState;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;
use App\Services\Marketplace\MarketplaceOrderErrorSweep;
use App\Services\Marketplace\OmnichannelAwbScanService;
use App\Services\Marketplace\OmnichannelMarkOrderFinishedService;
use App\Services\Marketplace\OmnichannelReadyToShipClearService;
use App\Services\PermissionGenerator;

/**
 * ari, 2026-12-31: "Perlu dicek is basically error tab, just make sure it's working properly" and
 * "Belum dibayar tab is necessary".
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
    $this->user = User::factory()->create(['id' => User::SUPERADMIN_ID]);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create([
        'code' => 'TAB-SKU', 'price' => 50000, 'shopee_item_id' => 11, 'shopee_model_id' => 12,
        'tiktok_shop_product_id' => 'P-1', 'tiktok_shop_sku_id' => 'S-1',
    ]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->item->id, 'quantity' => 50, 'on_order' => 0]);
    foreach (['shopee', 'tiktok'] as $channel) {
        seedNativeShopCustomerMapping($channel, '100', (int) $this->warehouse->id, (int) $this->customer->id);
    }
});

function tabOrder(string $ref, string $status, array $overrides = []): MarketplaceChannelOrder
{
    MarketplaceOrderShadow::create([
        'channel' => $overrides['channel'] ?? 'shopee',
        'shop_id' => 100,
        'external_order_sn' => $ref,
        'channel_status' => $status,
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => ['lines' => [[
            'sku' => 'TAB-SKU', 'qty' => 1, 'amount' => 50000, 'shopee_item_id' => 11, 'shopee_model_id' => 12,
            'tiktok_shop_product_id' => 'P-1', 'tiktok_shop_sku_id' => 'S-1',
        ]]],
        'last_event_at' => now(),
    ]);

    return createMarketplaceChannelOrder(array_merge([
        'channel' => 'shopee',
        'shop_ref' => '100',
        'order_ref' => $ref,
        'order_status' => $status,
        'aria_warehouse_id' => test()->warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ], $overrides));
}

/** @return list<string> order refs listed under the pill, sorted */
function tabRefs(string $bucket, array $query = []): array
{
    $response = test()->actingAs(test()->user)
        ->get(route('omnichannel.orders.index', array_merge(['ops_bucket' => $bucket], $query)))
        ->assertOk();

    return collect($response->viewData('rows')->items())->pluck('order_ref')->sort()->values()->all();
}

/** Number on the Error pill, read from another tab, so it is the counted one and not the list total. */
function errorBadge(array $query = []): int
{
    cache()->flush();

    return test()->actingAs(test()->user)
        ->get(route('omnichannel.orders.index', array_merge(['ops_bucket' => 'completed'], $query)))
        ->viewData('workflowBadgeCounts')['error'];
}

it('lists shipped and completed orders without a sale, each with its reason, and counts them', function () {
    tabOrder('NOSCAN', 'SHIPPED');
    tabOrder('NOSCAN-TT', 'DELIVERED', ['channel' => 'tiktok']);
    tabOrder('DONE', 'COMPLETED', ['awb_printed_at' => now()]);
    tabOrder('RETURNING', 'TO_RETURN');
    tabOrder('NODOWNLOAD', 'SHIPPED', ['awb_scanned_at' => now()]);
    tabOrder('OLD', 'COMPLETED', ['marketplace_ordered_at' => now()->subDays(40)]);

    // Nothing wrong with these: not shipped yet, waiting for the cron, already sold, closed by hand.
    tabOrder('FRESH', 'PROCESSED');
    tabOrder('HANDED', 'SHIPPED', ['ready_to_ship_cleared_at' => now()]);
    $sold = tabOrder('SOLD', 'COMPLETED');
    Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => $sold->expected_sell_invoice]);
    tabOrder('CLOSED', 'COMPLETED', ['ops_manually_finished_at' => now()]);

    $expected = ['DONE', 'NODOWNLOAD', 'NOSCAN', 'NOSCAN-TT', 'OLD', 'RETURNING'];
    expect(tabRefs('error'))->toBe($expected)
        ->and(errorBadge())->toBe(count($expected))
        ->and(errorBadge(['ops_bucket' => 'all']))->toBe(count($expected))
        ->and(errorBadge(['channel' => 'tiktok']))->toBe(1)
        ->and(MarketplaceChannelOrder::query()->whereNotNull('error_status')->pluck('error_status', 'order_ref')->sortKeys()->all())->toBe([
            'DONE' => Status::ERROR_NOT_SCANNED,
            'NODOWNLOAD' => Status::ERROR_NOT_DOWNLOADED,
            'NOSCAN' => Status::ERROR_NOT_SCANNED,
            'NOSCAN-TT' => Status::ERROR_NOT_SCANNED,
            'OLD' => Status::ERROR_TOO_OLD,
            'RETURNING' => Status::ERROR_NOT_SCANNED,
        ]);

    $this->get(route('omnichannel.orders.index', ['ops_bucket' => 'error']))
        ->assertSee('AWB sudah di-scan tapi belum diunduh di Aria')
        ->assertSee('Order lebih dari 30 hari')
        ->assertSee('Belum scan');
});

it('takes an order out of the tab once its problem is solved', function () {
    tabOrder('SCAN', 'IN_TRANSIT', ['channel' => 'tiktok']);
    tabOrder('HANDOFF', 'COMPLETED');
    $typed = tabOrder('TYPED', 'COMPLETED');
    tabOrder('OLD', 'COMPLETED', ['marketplace_ordered_at' => now()->subDays(40)]);
    expect(tabRefs('error'))->toBe(['HANDOFF', 'OLD', 'SCAN', 'TYPED']);

    app(OmnichannelAwbScanService::class)->scanBarcodes($this->user, (int) $this->warehouse->id, ['SCAN']);
    expect(tabRefs('error'))->toBe(['HANDOFF', 'OLD', 'TYPED']);

    Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => $typed->expected_sell_invoice]);
    expect(tabRefs('error'))->toBe(['HANDOFF', 'OLD']);

    app(OmnichannelMarkOrderFinishedService::class)
        ->markFinished($this->user, MarketplaceChannelOrder::query()->where('order_ref', 'OLD')->sole());
    expect(tabRefs('error'))->toBe(['HANDOFF']);

    // Handed over: now it is the cron's turn, and after the cron it is sold.
    app(OmnichannelReadyToShipClearService::class)
        ->clear($this->user, MarketplaceChannelOrder::query()->where('order_ref', 'HANDOFF')->sole());
    expect(tabRefs('error'))->toBe([]);
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect((int) MarketplaceChannelOrder::query()->where('order_ref', 'HANDOFF')->value('posted_transaction_id'))->toBeGreaterThan(0)
        ->and(tabRefs('error'))->toBe([]);
});

it('catches orders that turn 30 days old and stock that arrives, without anybody saving the order', function () {
    $waiting = tabOrder('WAITING', 'SHIPPED', ['ready_to_ship_cleared_at' => now(), 'marketplace_ordered_at' => now()->subDays(29)]);
    $item = Item::factory()->create(['code' => 'SHORT-SKU']);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $item->id, 'quantity' => 1, 'on_order' => 0]);
    $short = tabOrder('SHORT', 'PROCESSED');
    MarketplaceOnOrderReservation::query()->create([
        'channel' => 'shopee', 'order_ref' => 'SHORT', 'warehouse_id' => $this->warehouse->id, 'item_id' => $item->id, 'qty' => 2,
    ]);
    expect($short->fresh()->error_status)->toBe(Status::ERROR_STOCK_SHORTAGE)
        ->and($waiting->error_status)->not->toBe(Status::ERROR_TOO_OLD);

    WarehouseItem::applyDelta($this->warehouse->id, $item->id, 5);
    $this->travel(5)->days();
    // One order per tick: every order gets its turn.
    foreach (range(1, 3) as $tick) {
        app(MarketplaceOrderErrorSweep::class)->tick(limit: 1);
    }

    expect($short->fresh()->error_status)->toBeNull()
        ->and($waiting->fresh()->error_status)->toBe(Status::ERROR_TOO_OLD);

    $this->artisan('omnichannel:refresh-order-errors')
        ->expectsOutputToContain('Isi tab Error sekarang: 1 order')
        ->assertSuccessful();
});

it('keeps a failed AWB in the tab until the AWB succeeds', function () {
    $order = tabOrder('AWBFAIL', 'PROCESSED');
    app(MarketplaceChannelOrderAwbErrorState::class)->persistFailure('shopee', 'AWBFAIL', 'logistics.package_can_not_print');
    expect($order->fresh()->error_status)->toBe(Status::ERROR_AWB_FAILED);

    // Another push for the same order, and the periodic check: the AWB still failed.
    $order->fresh()->forceFill(['last_event_at' => now()->addMinute()])->save();
    app(MarketplaceOrderErrorSweep::class)->tick();
    expect($order->fresh()->error_status)->toBe(Status::ERROR_AWB_FAILED)
        ->and($order->fresh()->error_message)->toContain('package_can_not_print');

    app(MarketplaceChannelOrderAwbDocumentState::class)->markDocumentReady('shopee', ['AWBFAIL']);
    expect($order->fresh()->error_status)->toBeNull();
});

it('does not list a FLEXI order that only waits for Shopee', function () {
    ShopeeFlexiShop::query()->create(['shop_id' => 9999, 'invoice_prefix' => 'SPMY', 'direct_order_ingest' => true]);
    tabOrder('FLEXI-SHIPPED', 'SHIPPED', ['shop_ref' => '9999']);
    tabOrder('FLEXI-OLD', 'SHIPPED', ['shop_ref' => '9999', 'marketplace_ordered_at' => now()->subDays(40)]);

    expect(tabRefs('error'))->toBe([]);
});

it('lists only unpaid orders under Belum Dibayar', function (string $channel, array $expected) {
    tabOrder('SP-UNPAID', 'UNPAID');
    tabOrder('SP-PAID', 'PROCESSED');
    tabOrder('SP-DONE', 'COMPLETED');
    tabOrder('TT-UNPAID', 'UNPAID', ['channel' => 'tiktok']);
    tabOrder('TT-PAID', 'AWAITING_SHIPMENT', ['channel' => 'tiktok']);
    tabOrder('TP-UNPAID', 'UNPAID', ['channel' => 'tiktok', 'commerce_platform' => 'TOKOPEDIA']);

    expect(tabRefs('unpaid', ['channel' => $channel]))->toBe($expected);
})->with([
    ['all', ['SP-UNPAID', 'TP-UNPAID', 'TT-UNPAID']],
    ['shopee', ['SP-UNPAID']],
    ['tiktok', ['TT-UNPAID']],
    ['tokopedia', ['TP-UNPAID']],
]);

/** Number on the Belum Dibayar pill, read from another tab, so it is the counted one and not the list total. */
function unpaidBadge(array $query = []): int
{
    cache()->flush();

    return test()->actingAs(test()->user)
        ->get(route('omnichannel.orders.index', array_merge(['ops_bucket' => 'completed'], $query)))
        ->viewData('workflowBadgeCounts')['unpaid'];
}

// ari, 2027-01-01: unpaid orders hold their stock, so "you need unpaid pills and filter".
it('counts the orders that wait for payment on the Belum Dibayar pill', function () {
    tabOrder('SP-UNPAID', 'UNPAID');
    tabOrder('SP-UNPAID-2', 'UNPAID');
    tabOrder('SP-PAID', 'PROCESSED');
    tabOrder('SP-EXPIRED', 'CANCELLED');
    tabOrder('TT-UNPAID', 'UNPAID', ['channel' => 'tiktok']);
    tabOrder('TT-HOLD', 'ON_HOLD', ['channel' => 'tiktok']);
    tabOrder('TP-UNPAID', 'UNPAID', ['channel' => 'tiktok', 'commerce_platform' => 'TOKOPEDIA']);

    expect(unpaidBadge())->toBe(4)
        ->and(tabRefs('unpaid'))->toHaveCount(4)
        ->and(unpaidBadge(['channel' => 'shopee']))->toBe(2)
        ->and(unpaidBadge(['channel' => 'tiktok']))->toBe(1)
        ->and(unpaidBadge(['channel' => 'tokopedia']))->toBe(1);

    cache()->flush();
    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'completed']))
        ->assertSee('data-testid="omnichannel-pill-count-unpaid">4<', false);
});

it('takes an order off the Belum Dibayar number when it is paid, expires or is closed by hand', function () {
    tabOrder('PAYS', 'UNPAID')->forceFill(['order_status' => 'READY_TO_SHIP'])->save();
    tabOrder('EXPIRES', 'UNPAID')->forceFill(['order_status' => 'CANCELLED'])->save();
    tabOrder('CLOSED', 'UNPAID')->forceFill(['ops_manually_finished_at' => now()])->save();
    tabOrder('WAITS', 'UNPAID');

    expect(unpaidBadge())->toBe(1)
        ->and(tabRefs('unpaid'))->toBe(['WAITS']);
});

it('shows the list total on the Belum Dibayar pill while that tab is open', function () {
    tabOrder('WAITS', 'UNPAID');
    expect(unpaidBadge())->toBe(1);

    // The counted number stays cached for a minute; the open tab must not show an older one.
    tabOrder('WAITS-2', 'UNPAID');

    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'unpaid']))
        ->assertSee('data-testid="omnichannel-pill-count-unpaid">2<', false);
});

it('gives an unpaid order its own label in every tab, and the filter lists it', function () {
    $unpaid = tabOrder('SP-UNPAID', 'UNPAID', ['marketplace_ordered_at' => now()]);
    $paid = tabOrder('SP-PAID', 'PROCESSED', ['marketplace_ordered_at' => now()]);

    $html = $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'all']))
        ->assertOk()
        ->getContent();

    expect($html)
        ->toMatch('/bg-fuchsia-100[^>]*data-testid="omnichannel-order-workflow-chip-'.$unpaid->id.'">Belum dibayar</')
        ->not->toMatch('/bg-fuchsia-100[^>]*data-testid="omnichannel-order-workflow-chip-'.$paid->id.'"/')
        ->toContain('data-testid="omnichannel-orders-list-status-unpaid"');

    $filtered = $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', ['status' => ['unpaid']]))
        ->assertOk();

    expect(collect($filtered->viewData('rows')->items())->pluck('order_ref')->all())->toBe(['SP-UNPAID']);
});

it('moves an unpaid order on when it is paid or expires', function () {
    $order = tabOrder('PAYS', 'UNPAID');
    $order->forceFill(['order_status' => 'READY_TO_SHIP'])->save();
    tabOrder('EXPIRES', 'UNPAID')->forceFill(['order_status' => 'CANCELLED'])->save();

    expect(tabRefs('unpaid'))->toBe([])
        ->and(tabRefs('unprocessed'))->toBe(['PAYS'])
        ->and(tabRefs('cancelled'))->toBe(['EXPIRES']);
});

it('lists nothing in a tab that a channel has no status for', function () {
    tabOrder('TT-PAID', 'AWAITING_SHIPMENT', ['channel' => 'tiktok']);

    expect(tabRefs('request_cancel', ['channel' => 'tiktok']))->toBe([]);
});
