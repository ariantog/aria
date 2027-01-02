<?php

use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\Shopeesync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplacePaidOrderRecheck;
use App\Services\Marketplace\OmnichannelOnOrderMissingReservationRepair;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeItemLinkApplier;
use App\Services\Shopee\ShopeePushSignatureVerifier;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/*
 * A push is handled once. These tests cover what repairs an order afterwards (ari, 2027-01-01, fixes 1, 2
 * and 5 of "Cancelled orders and unsaved orders"):
 *   - a paid order that went quiet is read again, so a lost cancel push cannot keep its units reserved;
 *   - an open order that holds no stock is reserved by the 5-minute job;
 *   - an order without a gudang, and an unlinked listing without variants, show in the Error tab on arrival;
 *   - a cancel closes the "SKU belum link" record of an order where nothing was linked.
 */

const LP_SHOP = 76610113;

beforeEach(function () {
    config([
        'marketplace.webhook.unified_storage' => true,
        'marketplace.on_order.enabled' => true,
        'services.shopee_push.partner_key' => 'test-partner-key',
        'services.shopee_push.verify_signature' => true,
        'services.shopee_push.shadow_enabled' => false,
        'services.shopee_push.store_inbox' => false,
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        ['group' => 'shopee_admin', 'name' => 'Shopee Admin OAuth', 'value' => [
            'shop_id' => LP_SHOP,
            'access_token' => 'access-main',
            'refresh_token' => 'refresh-main',
            'expires_at' => now()->addDays(40)->toIso8601String(),
        ]],
    );

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    lpMapLocation('IDZ', (int) $this->warehouse->id);

    // A is linked (with a variant). N is a listing without variants and is NOT linked yet.
    $this->a = Item::factory()->create(['code' => 'SKU-A', 'shopee_item_id' => 5001, 'shopee_model_id' => 6001]);
    $this->n = Item::factory()->create(['code' => 'SKU-N', 'shopee_item_id' => 0, 'shopee_model_id' => 0]);
    foreach ([$this->a, $this->n] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $this->warehouse->id,
            'item_id' => $item->id,
            'quantity' => 10,
            'on_order' => 0,
        ]);
    }

    $this->remoteStatus = 'READY_TO_SHIP';
    $this->remoteItems = ['A' => 2];
    $this->remoteLocation = 'IDZ';
    $this->detailCalls = 0;
    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => function ($request) {
            $this->detailCalls++;
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $orderSn = (string) ($query['order_sn_list'] ?? 'UNKNOWN');

            return Http::response(['error' => '', 'message' => '', 'response' => ['order_list' => [[
                'order_sn' => $orderSn,
                'order_status' => $this->remoteStatus,
                'shipping_carrier' => 'Hemat Kargo',
                'item_list' => lpItems($this->remoteItems, $this->remoteLocation),
            ]]]]);
        },
    ]);
});

function lpMapLocation(string $location, int $warehouseId): void
{
    Shopeesync::create([
        'warehouse_id' => $warehouseId,
        'shop_id' => LP_SHOP,
        'shopee_location_id' => $location,
        'shopee_warehouse_id' => 0,
        'shopee_warehouse_name' => 'Gudang '.$location,
    ]);
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => (string) LP_SHOP,
        'platform_warehouse_id' => '0',
        'platform_location_id' => $location,
        'platform_warehouse_name' => 'Gudang '.$location,
        'warehouse_id' => $warehouseId,
    ]);
}

/** @return list<array<string, mixed>> */
function lpItems(array $spec, string $location = 'IDZ'): array
{
    $map = [
        'A' => ['model_sku' => 'SKU-A', 'item_id' => 5001, 'model_id' => 6001],
        'C' => ['model_sku' => 'SKU-C', 'item_id' => 5003, 'model_id' => 6003],
        // Listing without variants: Shopee sends model_id 0.
        'N' => ['model_sku' => '', 'item_sku' => 'SKU-N', 'item_id' => 5004, 'model_id' => 0],
    ];
    $rows = [];
    foreach ($spec as $key => $qty) {
        $rows[] = $map[$key] + ['model_quantity_purchased' => $qty, 'product_location_id' => [$location]];
    }

    return $rows;
}

/** A Shopee order-status push. Real pushes carry no item list: pass $spec only to skip the detail read. */
function lpPush(string $orderSn, string $status, ?array $spec = null): void
{
    static $tick = 1700000000;
    $tick++;

    $data = ['ordersn' => $orderSn, 'status' => $status, 'update_time' => $tick];
    if ($spec !== null) {
        $data['item_list'] = lpItems($spec);
    }
    $body = json_encode(['data' => $data, 'shop_id' => LP_SHOP, 'code' => 3, 'timestamp' => $tick], JSON_THROW_ON_ERROR);

    test()->call('POST', route('shopee.push'), [], [], [], [
        'HTTP_AUTHORIZATION' => app(ShopeePushSignatureVerifier::class)->sign(url(route('shopee.push', [], false)), $body),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();
}

function lpOrder(string $orderSn): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->firstOrFail();
}

/** "quantity/on_order" of an item on the test gudang. */
function lpShelf(Item $item): string
{
    $row = WarehouseItem::query()
        ->where('warehouse_id', test()->warehouse->id)
        ->where('item_id', $item->id)
        ->firstOrFail();

    return sprintf('%s/%s', (float) $row->quantity + 0, (float) $row->on_order + 0);
}

function lpReservations(string $orderSn): int
{
    return MarketplaceOnOrderReservation::query()->where('order_ref', $orderSn)->count();
}

function lpOpenPending(string $orderSn): int
{
    return MarketplaceOnOrderPendingLine::query()->where('order_ref', $orderSn)->whereNull('resolved_at')->count();
}

// --- Fix 1: a paid order that went quiet is read again ------------------------------------------------

it('gives the units back when a paid order was cancelled and the push never arrived', function () {
    lpPush('LPMISSCANCEL', 'READY_TO_SHIP');
    expect(lpShelf($this->a))->toBe('8/2');

    // Shopee cancels; Aria never hears about it.
    $this->remoteStatus = 'CANCELLED';
    $this->travel(25)->hours();

    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')
        ->expectsOutputToContain('Menunggu kirim shopee / LPMISSCANCEL: batal di marketplace, stok dikembalikan')
        ->assertSuccessful();

    $order = lpOrder('LPMISSCANCEL');
    expect($order->order_status)->toBe('CANCELLED')
        ->and($order->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED)
        ->and(lpReservations('LPMISSCANCEL'))->toBe(0)
        ->and(lpShelf($this->a))->toBe('10/0');
});

it('leaves a paid order alone while its last push is younger than the recheck window', function () {
    lpPush('LPYOUNG', 'READY_TO_SHIP');
    $callsAfterArrival = $this->detailCalls;

    $this->remoteStatus = 'CANCELLED';
    $this->travel(23)->hours();
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')->assertSuccessful();

    expect($this->detailCalls)->toBe($callsAfterArrival)
        ->and(lpOrder('LPYOUNG')->order_status)->toBe('READY_TO_SHIP')
        ->and(lpShelf($this->a))->toBe('8/2');
});

it('keeps the reservation of an order the marketplace still shows as waiting, and does not ask again at once', function () {
    lpPush('LPSTILLWAITING', 'READY_TO_SHIP');
    $this->travel(25)->hours();

    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')->assertSuccessful();
    $callsAfterFirstRun = $this->detailCalls;

    expect(lpOrder('LPSTILLWAITING')->order_status)->toBe('READY_TO_SHIP')
        ->and(lpShelf($this->a))->toBe('8/2');

    // The next runs inside the pause do not call Shopee for this order again.
    $this->travel(30)->minutes();
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')->assertSuccessful();
    expect($this->detailCalls)->toBe($callsAfterFirstRun);

    // After the pause it is asked again, and a cancel that happened meanwhile is applied.
    $this->remoteStatus = 'CANCELLED';
    $this->travel(MarketplacePaidOrderRecheck::ASK_AGAIN_AFTER_HOURS)->hours();
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')->assertSuccessful();

    expect(lpOrder('LPSTILLWAITING')->order_status)->toBe('CANCELLED')
        ->and(lpShelf($this->a))->toBe('10/0');
});

it('goes on asking about a paid order that went quiet long ago, once a day and after the recent ones', function () {
    lpPush('LPOLD', 'READY_TO_SHIP');
    $this->travel(35)->days();
    lpPush('LPRECENT', 'READY_TO_SHIP');
    $this->travel(25)->hours();

    $this->remoteStatus = 'CANCELLED';
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=1')->assertSuccessful();
    expect(lpOrder('LPRECENT')->order_status)->toBe('CANCELLED')
        ->and(lpOrder('LPOLD')->order_status)->toBe('READY_TO_SHIP');

    $this->remoteStatus = 'READY_TO_SHIP';
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=1')->assertSuccessful();
    $this->remoteStatus = 'CANCELLED';
    $this->travel(MarketplacePaidOrderRecheck::ASK_AGAIN_AFTER_HOURS + 1)->hours();
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=1')->assertSuccessful();
    expect(lpOrder('LPOLD')->order_status)->toBe('READY_TO_SHIP');

    $this->travel(MarketplacePaidOrderRecheck::ASK_AGAIN_AFTER_HOURS_WHEN_OLD)->hours();
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=1')->assertSuccessful();
    expect(lpOrder('LPOLD')->order_status)->toBe('CANCELLED')
        ->and(lpShelf($this->a))->toBe('10/0');
});

it('reads a Shopee order again whose stored status belongs to no tab', function () {
    lpPush('LPINVALID', 'READY_TO_SHIP');
    lpOrder('LPINVALID')->forceFill(['order_status' => 'FULFILLMENT:LOGISTICS_INVALID', 'ops_bucket_code' => null])->saveQuietly();
    $this->remoteStatus = 'CANCELLED';

    $this->artisan('omnichannel:refresh-open-orders --execute --channel=shopee')
        ->expectsOutputToContain('FULFILLMENT:LOGISTICS_INVALID')
        ->assertSuccessful();

    expect(lpOrder('LPINVALID')->only(['order_status', 'ops_bucket_code']))->toBe(['order_status' => 'CANCELLED', 'ops_bucket_code' => 'cancelled'])
        ->and(lpShelf($this->a))->toBe('10/0');
});

it('moves a paid order on when the shipped push was lost, and keeps its units reserved', function () {
    lpPush('LPMISSSHIPPED', 'READY_TO_SHIP');

    $this->remoteStatus = 'SHIPPED';
    $this->travel(25)->hours();

    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')
        ->expectsOutputToContain('Menunggu kirim shopee / LPMISSSHIPPED: status disamakan (READY_TO_SHIP → SHIPPED)')
        ->assertSuccessful();

    // The parcel left: the reservation stays until the sale posts.
    expect(lpOrder('LPMISSSHIPPED')->order_status)->toBe('SHIPPED')
        ->and(lpReservations('LPMISSSHIPPED'))->toBe(1)
        ->and(lpShelf($this->a))->toBe('8/2');
});

it('keeps the status Aria set after an AWB when Shopee still shows an earlier waiting status', function () {
    lpPush('LPPROMOTED', 'READY_TO_SHIP');

    // After Minta AWB Shopee says PROCESSED; Aria keeps showing READY_TO_SHIP.
    $this->remoteStatus = 'PROCESSED';
    $this->travel(25)->hours();
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')->assertSuccessful();
    $callsAfterFirstRun = $this->detailCalls;

    expect(lpOrder('LPPROMOTED')->order_status)->toBe('READY_TO_SHIP')
        ->and(lpShelf($this->a))->toBe('8/2');

    // It counts as "still waiting": not asked again on the next run.
    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40')->assertSuccessful();
    expect($this->detailCalls)->toBe($callsAfterFirstRun);
});

it('skips the paid order recheck with --skip-paid', function () {
    lpPush('LPSKIP', 'READY_TO_SHIP');
    $this->remoteStatus = 'CANCELLED';
    $this->travel(25)->hours();

    $this->artisan('app:reconcile-omnichannel-buyer-cancel --limit=40 --skip-paid')->assertSuccessful();

    expect(lpOrder('LPSKIP')->order_status)->toBe('READY_TO_SHIP')
        ->and(lpShelf($this->a))->toBe('8/2');
});

// --- Fix 2: an open order that holds no stock repairs itself ------------------------------------------

it('reserves an order whose reserve step failed after the detail was read', function () {
    // The detail read succeeds, the reserve step throws once (for example a database deadlock).
    $mock = Mockery::mock(app(ShopeePushWebhookOnOrderApplicator::class))->makePartial();
    $mock->shouldReceive('applyFromEnrichedChannelOrder')->andThrow(new RuntimeException('Deadlock found'));
    $mock->shouldReceive('applyFromPush')->andReturnNull();
    app()->instance(ShopeePushWebhookOnOrderApplicator::class, $mock);

    lpPush('LPRESFAIL', 'READY_TO_SHIP');

    $order = lpOrder('LPRESFAIL');
    expect($order->detail_enriched_at)->not->toBeNull()
        ->and(lpReservations('LPRESFAIL'))->toBe(0)
        ->and(lpShelf($this->a))->toBe('10/0');

    app()->forgetInstance(ShopeePushWebhookOnOrderApplicator::class);
    foreach ([
        \App\Services\Marketplace\MarketplaceChannelOrderDetailEnricher::class,
        \App\Services\Marketplace\OmnichannelOnOrderReservationBackfillService::class,
        OmnichannelOnOrderMissingReservationRepair::class,
    ] as $built) {
        app()->forgetInstance($built);
    }

    // Too young: the arrival's own reserve step may still be running.
    $this->artisan('omnichannel:enrich-channel-orders --limit=60')->assertSuccessful();
    expect(lpReservations('LPRESFAIL'))->toBe(0);

    $this->travel(OmnichannelOnOrderMissingReservationRepair::MIN_AGE_MINUTES + 1)->minutes();
    $this->artisan('omnichannel:enrich-channel-orders --limit=60')
        ->expectsOutputToContain('Held no stock: shopee / LPRESFAIL: reserved')
        ->assertSuccessful();

    expect(lpReservations('LPRESFAIL'))->toBe(1)
        ->and(lpShelf($this->a))->toBe('8/2');

    // A second run finds nothing to do and reserves nothing twice.
    $this->artisan('omnichannel:enrich-channel-orders --limit=60')->assertSuccessful();
    expect(lpReservations('LPRESFAIL'))->toBe(1)
        ->and(lpShelf($this->a))->toBe('8/2');
});

it('does not repair an order that is printed, posted, cancelled or already flagged SKU belum link', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    lpPush('LPPRINTED', 'READY_TO_SHIP', ['A' => 1]);
    lpPush('LPCANCELLED', 'READY_TO_SHIP', ['A' => 1]);
    lpPush('LPUNLINKED', 'READY_TO_SHIP', ['C' => 1]);
    lpPush('LPHOLDS', 'READY_TO_SHIP', ['A' => 1]);

    // Drop the reservations of the first two, as if their reserve step had been lost.
    foreach (['LPPRINTED', 'LPCANCELLED'] as $orderSn) {
        MarketplaceOnOrderReservation::query()->where('order_ref', $orderSn)->get()->each->delete();
    }
    lpOrder('LPPRINTED')->forceFill(['awb_printed_at' => now()])->saveQuietly();
    lpOrder('LPCANCELLED')->forceFill(['order_status' => 'CANCELLED'])->saveQuietly();

    $this->travel(OmnichannelOnOrderMissingReservationRepair::MIN_AGE_MINUTES + 1)->minutes();

    $candidates = app(OmnichannelOnOrderMissingReservationRepair::class)->candidateOrdersQuery()->pluck('order_ref')->all();
    expect($candidates)->toBe([]);

    $stats = app(OmnichannelOnOrderMissingReservationRepair::class)->repair(20);
    expect($stats['checked'])->toBe(0)
        ->and(lpReservations('LPPRINTED'))->toBe(0)
        ->and(lpReservations('LPCANCELLED'))->toBe(0)
        ->and(lpReservations('LPHOLDS'))->toBe(1)
        ->and(lpOpenPending('LPUNLINKED'))->toBe(1);
});

it('reads an order without a stored item list again and reserves it', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    // Saved as complete, but the item list was never stored and nothing was reserved.
    lpPush('LPNOLINES', 'READY_TO_SHIP');
    lpOrder('LPNOLINES')->forceFill([
        'aria_warehouse_id' => $this->warehouse->id,
        'shipping_agent' => 'Hemat Kargo',
        'detail_enriched_at' => now(),
    ])->saveQuietly();
    expect(lpReservations('LPNOLINES'))->toBe(0);

    $this->travel(OmnichannelOnOrderMissingReservationRepair::MIN_AGE_MINUTES + 1)->minutes();
    $stats = app(OmnichannelOnOrderMissingReservationRepair::class)->repair(20);

    expect($stats['reserved'])->toBe(1)
        ->and(lpReservations('LPNOLINES'))->toBe(1)
        ->and(lpShelf($this->a))->toBe('8/2');
});

// --- Fix 2: the Error tab says why an order holds nothing ----------------------------------------------

it('flags an order whose Shopee location has no Aria gudang, and clears the flag once it is mapped', function () {
    $this->remoteLocation = 'IDX-UNMAPPED';
    lpPush('LPNOMAP', 'READY_TO_SHIP');

    $order = lpOrder('LPNOMAP');
    expect((int) $order->aria_warehouse_id)->toBe(0)
        ->and($order->error_status)->toBe(MarketplaceChannelOrderWorkflowStatus::ERROR_NO_WAREHOUSE)
        ->and($order->error_message)->toContain('Gudang belum dipetakan')
        ->and(MarketplaceChannelOrderWorkflowStatus::errorLabel($order->error_status))->toBe('Gudang belum dipetakan')
        ->and(lpReservations('LPNOMAP'))->toBe(0);

    // Somebody maps the location: the 5-minute job gives the order its gudang and reserves.
    lpMapLocation('IDX-UNMAPPED', (int) $this->warehouse->id);
    $this->artisan('omnichannel:enrich-channel-orders --limit=60')->assertSuccessful();

    $order = lpOrder('LPNOMAP');
    expect((int) $order->aria_warehouse_id)->toBe((int) $this->warehouse->id)
        ->and($order->error_status)->toBeNull()
        ->and(lpReservations('LPNOMAP'))->toBe(1)
        ->and(lpShelf($this->a))->toBe('8/2');
});

it('does not flag a brand-new order whose detail has not been read yet', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);
    lpPush('LPJUSTIN', 'READY_TO_SHIP');

    $order = lpOrder('LPJUSTIN');
    expect($order->detail_enriched_at)->toBeNull()
        ->and($order->error_status)->not->toBe(MarketplaceChannelOrderWorkflowStatus::ERROR_NO_WAREHOUSE);
});

it('flags an unlinked Shopee listing without variants on arrival and reserves it once linked', function () {
    $this->remoteItems = ['A' => 2, 'N' => 1];
    lpPush('LPNOVARIANT', 'READY_TO_SHIP');

    $order = lpOrder('LPNOVARIANT');
    $pending = MarketplaceOnOrderPendingLine::query()->where('order_ref', 'LPNOVARIANT')->whereNull('resolved_at')->get();

    expect(lpShelf($this->a))->toBe('8/2')
        ->and(lpShelf($this->n))->toBe('10/0')
        ->and($pending)->toHaveCount(1)
        ->and((int) $pending[0]->shopee_item_id)->toBe(5004)
        ->and((int) $pending[0]->shopee_model_id)->toBe(0)
        ->and($order->error_status)->toBe(MarketplaceChannelOrderWorkflowStatus::ERROR_UNLINKED_ITEM)
        ->and($order->error_message)->toContain('SKU belum terhubung');

    // Linked by product id only (the listing has no variants).
    $result = app(ShopeeItemLinkApplier::class)->apply($this->n, 5004, null, prefetchedModels: []);
    expect($result['ok'])->toBeTrue();

    expect(lpOpenPending('LPNOVARIANT'))->toBe(0)
        ->and(lpReservations('LPNOVARIANT'))->toBe(2)
        ->and(lpShelf($this->n))->toBe('9/1')
        ->and(lpOrder('LPNOVARIANT')->error_status)->toBeNull();
});

it('reserves the waiting order as well when the listing is linked with a model id the order line did not carry', function () {
    $this->remoteItems = ['N' => 1];
    lpPush('LPNOMODELONLINE', 'READY_TO_SHIP');
    expect(lpOpenPending('LPNOMODELONLINE'))->toBe(1)
        ->and(lpReservations('LPNOMODELONLINE'))->toBe(0);

    // Shopee's catalog has a model id for the listing; the order line said 0.
    $result = app(ShopeeItemLinkApplier::class)->apply(
        $this->n,
        5004,
        7004,
        prefetchedModels: [['model_id' => 7004, 'model_sku' => 'SKU-N']],
    );
    expect($result['ok'])->toBeTrue()
        ->and(lpOpenPending('LPNOMODELONLINE'))->toBe(0)
        ->and(lpReservations('LPNOMODELONLINE'))->toBe(1)
        ->and(lpShelf($this->n))->toBe('9/1');
});

// --- Fix 5: a cancel closes the "SKU belum link" record when nothing was linked ------------------------

it('closes the SKU belum link record when an order with no linked SKU is cancelled', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    lpPush('LPONLYUNLINKED', 'READY_TO_SHIP', ['C' => 3]);
    expect(lpOpenPending('LPONLYUNLINKED'))->toBe(1)
        ->and(lpReservations('LPONLYUNLINKED'))->toBe(0);

    lpPush('LPONLYUNLINKED', 'CANCELLED', ['C' => 3]);

    expect(lpOpenPending('LPONLYUNLINKED'))->toBe(0)
        ->and(lpOrder('LPONLYUNLINKED')->error_status)->toBeNull();

    // Linking the SKU afterwards reserves nothing for the cancelled order.
    $c = Item::factory()->create(['code' => 'SKU-C', 'shopee_item_id' => 0, 'shopee_model_id' => 0]);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $c->id, 'quantity' => 10, 'on_order' => 0]);
    app(ShopeeItemLinkApplier::class)->apply($c, 5003, 6003, prefetchedModels: [['model_id' => 6003, 'model_sku' => 'SKU-C']]);

    expect(lpReservations('LPONLYUNLINKED'))->toBe(0)
        ->and(lpShelf($c))->toBe('10/0');
});
