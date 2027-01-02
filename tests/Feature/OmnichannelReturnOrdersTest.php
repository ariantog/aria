<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWebhookEvent;
use App\Models\ShopeeFlexiShop;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelMarkOrderFinishedService;
use App\Services\PermissionGenerator;

/**
 * Two lists that showed orders nobody can act on:
 * - Siap Proses kept a Shopee return (TO_RETURN) whose SELL is posted, for good.
 * - Returns "Menunggu verifikasi" listed every cancelled order, also the ones that never left the gudang.
 */
beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create(['id' => User::SUPERADMIN_ID]);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
});

function returnOrdersOrder(string $channel, string $orderRef, string $status, array $extra = []): MarketplaceChannelOrder
{
    return createMarketplaceChannelOrder(array_merge([
        'channel' => $channel,
        'commerce_platform' => $channel === 'tiktok' ? 'TIKTOK_SHOP' : null,
        'order_ref' => $orderRef,
        'shop_ref' => '90001',
        'order_status' => $status,
        'aria_warehouse_id' => test()->warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ], $extra));
}

/** A SELL that really exists, linked to the order as the cron would. */
function returnOrdersPostedSell(string $channel, string $orderRef, string $status, array $extra = []): MarketplaceChannelOrder
{
    $invoice = ($channel === 'tiktok' ? 'TT-' : 'SP-').$orderRef;
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => test()->warehouse->id,
        'receiver_id' => test()->customer->id,
    ]);

    return returnOrdersOrder($channel, $orderRef, $status, array_merge([
        'expected_sell_invoice' => $invoice,
        'posted_transaction_id' => $sell->id,
    ], $extra));
}

function returnOrdersShippedPush(string $channel, string $orderRef, string $status): void
{
    MarketplaceWebhookEvent::query()->create([
        'channel' => $channel,
        'idempotency_key' => $channel.':'.$orderRef.':'.$status,
        'event_type' => '1',
        'shop_ref' => '90001',
        'order_ref' => $orderRef,
        'order_status' => $status,
        'signature_ok' => true,
        'payload' => ['data' => ['order_id' => $orderRef, 'order_status' => $status]],
        'received_at' => now()->subHours(3),
    ]);
}

/** @return list<string> order refs on Returns, tab "Menunggu verifikasi" */
function returnOrdersPendingRefs(): array
{
    return app(OmnichannelMarketplaceReturnWorkflow::class)->listQuery([
        'channel' => 'all',
        'invoice' => '',
        'status' => OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION,
        'workflow_status' => ['mode' => 'default', 'status' => 'pending_verification', 'tokens' => []],
    ])->pluck('order_ref')->sort()->values()->all();
}

function returnOrdersTab(string $bucket): \Illuminate\Testing\TestResponse
{
    $test = test();

    return $test->actingAs($test->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => $bucket]))
        ->assertOk();
}

it('lists a cancelled order on Returns only when there is something to bring back', function () {
    // Nothing to bring back: never paid, never left, and an open cancel request (that one is Request Batal).
    returnOrdersOrder('shopee', 'RET-NEVER-PAID', 'CANCELLED');
    returnOrdersOrder('tiktok', 'RETNEVERLEFT', 'CANCEL', ['awb_printed_at' => now(), 'awb_scanned_at' => now()]);
    returnOrdersOrder('shopee', 'RET-REQUEST', 'IN_CANCEL');

    // Something to bring back.
    returnOrdersOrder('shopee', 'RET-HANDED', 'CANCELLED', ['ready_to_ship_cleared_at' => now()->subDay()]);
    returnOrdersOrder('shopee', 'RET-SHIPPED', 'CANCELLED');
    returnOrdersShippedPush('shopee', 'RET-SHIPPED', 'SHIPPED');
    returnOrdersOrder('tiktok', 'RETINTRANSIT', 'CANCEL');
    returnOrdersShippedPush('tiktok', 'RETINTRANSIT', 'IN_TRANSIT');
    returnOrdersOrder('shopee', 'RET-RESERVED', 'CANCELLED');
    MarketplaceOnOrderReservation::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'RET-RESERVED',
        'warehouse_id' => $this->warehouse->id,
        'item_id' => \App\Models\Item::factory()->create()->id,
        'qty' => 1,
    ]);
    returnOrdersPostedSell('shopee', 'RET-SOLD', 'CANCELLED');
    returnOrdersOrder('shopee', 'RET-BUYER-RETURN', 'TO_RETURN');

    expect(returnOrdersPendingRefs())->toBe([
        'RET-BUYER-RETURN',
        'RET-HANDED',
        'RET-RESERVED',
        'RET-SHIPPED',
        'RET-SOLD',
        'RETINTRANSIT',
    ]);

    // The number on the tab is the number of rows in it.
    $counts = app(OmnichannelMarketplaceReturnWorkflow::class)->statsCounts(['channel' => 'all']);
    expect($counts[OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION])->toBe(6);

    // The page itself, and a search by order ref still finds an order that is not listed.
    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index', ['status' => 'pending_verification']))
        ->assertOk()
        ->assertSee('RET-HANDED', false)
        ->assertDontSee('RET-NEVER-PAID', false)
        ->assertDontSee('RETNEVERLEFT', false)
        ->assertDontSee('RET-REQUEST', false);
    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index', ['order_ref' => 'RET-NEVER-PAID']))
        ->assertOk()
        ->assertSee('RET-NEVER-PAID', false);
});

it('keeps verified, posted and dismissed returns in their own tabs', function () {
    returnOrdersOrder('shopee', 'RET-DISMISSED', 'CANCELLED', ['return_dismissed_at' => now()]);
    returnOrdersOrder('shopee', 'RET-VERIFIED', 'CANCELLED', ['return_verified_at' => now()]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    $counts = $workflow->statsCounts(['channel' => 'all']);
    $dismissedRefs = $workflow->listQuery([
        'channel' => 'all',
        'invoice' => '',
        'status' => OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED,
        'workflow_status' => ['mode' => 'legacy', 'status' => 'dismissed', 'tokens' => []],
    ])->pluck('order_ref')->all();

    // "Di-skip" has no number of its own any more (only the tabs that wait for someone are counted).
    expect(returnOrdersPendingRefs())->toBe([])
        ->and($dismissedRefs)->toBe(['RET-DISMISSED'])
        ->and($counts[OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED])->toBeNull()
        ->and($counts[OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION])->toBe(0)
        ->and($counts[OmnichannelMarketplaceReturnWorkflow::STATUS_VERIFIED])->toBe(1);
});

it('lists a cancelled FLEXI order on Returns once Minta AWB moved its units', function () {
    ShopeeFlexiShop::query()->create(['shop_id' => 9999, 'invoice_prefix' => 'SPMY', 'direct_order_ingest' => true]);

    returnOrdersOrder('shopee', 'RET-FLEXI-MINTA', 'CANCELLED', ['shop_ref' => '9999', 'awb_document_requested_at' => now()]);
    returnOrdersOrder('shopee', 'RET-FLEXI-NEW', 'CANCELLED', ['shop_ref' => '9999']);
    // An ordinary order with Minta AWB only never left, and its units were never moved.
    returnOrdersOrder('shopee', 'RET-PLAIN-MINTA', 'CANCELLED', ['awb_document_requested_at' => now()]);

    expect(returnOrdersPendingRefs())->toBe(['RET-FLEXI-MINTA']);
});

it('moves a Shopee return with a posted SELL from Siap Proses to Selesai', function () {
    $order = returnOrdersPostedSell('shopee', '261231RETURNSOLD', 'TO_RETURN', [
        'awb_printed_at' => now()->subDays(3),
        'awb_scanned_at' => now()->subDays(3),
    ]);

    expect($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED)
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::COMPLETED)
        ->and(app(OmnichannelMarkOrderFinishedService::class)->qualifiesForMarkFinished($order))->toBeFalse();

    $siapProses = returnOrdersTab('unprocessed')->assertDontSee('261231RETURNSOLD', false);
    expect($siapProses->viewData('workflowBadgeCounts')[MarketplaceChannelOrderWorkflowStatus::READY_TO_PROCESS])->toBe(0);

    returnOrdersTab('completed')
        ->assertSee('261231RETURNSOLD', false)
        ->assertSee('data-testid="omnichannel-order-return-chip-'.$order->id.'"', false);

    // The parcel is still handled on the Returns page.
    expect(returnOrdersPendingRefs())->toBe(['261231RETURNSOLD']);
});

it('keeps a Shopee return without a SELL in Siap Proses for "Tandai selesai"', function () {
    $order = returnOrdersOrder('shopee', '261231RETURNNOSELL', 'TO_RETURN');

    expect($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED)
        ->and(app(OmnichannelMarkOrderFinishedService::class)->qualifiesForMarkFinished($order))->toBeTrue();

    returnOrdersTab('unprocessed')
        ->assertSee('261231RETURNNOSELL', false)
        ->assertDontSee('data-testid="omnichannel-order-return-chip-'.$order->id.'"', false);
    returnOrdersTab('completed')->assertDontSee('261231RETURNNOSELL', false);
});

it('repairs returns that were stored in Siap Proses before, with the refresh command', function () {
    $order = returnOrdersPostedSell('shopee', '261231RETURNOLD', 'TO_RETURN');
    // As stored before this rule.
    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
        'workflow_status' => MarketplaceChannelOrderWorkflowStatus::IN_TRANSIT,
    ]);
    returnOrdersTab('unprocessed')->assertSee('261231RETURNOLD', false);

    $this->artisan('omnichannel:refresh-order-errors')->assertSuccessful();

    $order->refresh();
    expect($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED)
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::COMPLETED);
});
