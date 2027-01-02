<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderReturn;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelReturnQueueStatus;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** Counts the order detail calls, so a test can prove the list page makes none. */
class ReturnQueueCountingTikTokApi extends TikTokShopOpenApiService
{
    public int $orderDetailCalls = 0;

    public function getOrderDetail(
        string $orderId,
        ?string $shopCipher = null,
        ?string $shopRef = null,
        ?int $ariaWarehouseId = null,
    ): ?array {
        $this->orderDetailCalls++;

        return ['code' => 0, 'data' => ['orders' => [[
            'id' => $orderId,
            'status' => 'CANCELLED',
            'line_items' => [[
                'seller_sku' => 'QUEUE-SKU-1',
                'product_id' => 'QUEUE-PROD',
                'sku_id' => 'QUEUE-SKU',
                'sale_price' => '50000',
            ]],
        ]]]];
    }
}

/**
 * Omnichannel → Returns reads a stored tab per order (`marketplace_channel_orders.return_queue_status`)
 * instead of working the tab out for every order on each page load. The stored value must follow the order
 * and every row the definition looks at; the page must open with two counts, no request after it loads and
 * no call to a marketplace.
 */
beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create(['id' => User::SUPERADMIN_ID]);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
});

function returnQueueOrder(string $channel, string $orderRef, string $status, array $extra = []): MarketplaceChannelOrder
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

/** The tab as it is stored in the database now. */
function returnQueueStored(string $orderRef): ?string
{
    return MarketplaceChannelOrder::query()->toBase()
        ->where('order_ref', $orderRef)
        ->value(OmnichannelReturnQueueStatus::COLUMN);
}

/** Order refs in "Menunggu verifikasi" by the slow definition, without the stored column. */
function returnQueueSlowPendingRefs(): array
{
    return app(OmnichannelMarketplaceReturnWorkflow::class)->pendingVerificationSignalQuery()
        ->pluck('order_ref')->sort()->values()->all();
}

/** Order refs in "Menunggu verifikasi" as the page lists them. */
function returnQueueListedPendingRefs(): array
{
    return app(OmnichannelMarketplaceReturnWorkflow::class)->listQuery([
        'channel' => 'all',
        'invoice' => '',
        'status' => OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION,
        'workflow_status' => ['mode' => 'default', 'status' => 'pending_verification', 'tokens' => []],
    ])->pluck('order_ref')->sort()->values()->all();
}

it('stores the tab when an order is saved, and moves it as the return is handled', function () {
    returnQueueOrder('shopee', 'QUEUE-PLAIN', 'COMPLETED');
    $order = returnQueueOrder('shopee', 'QUEUE-RETURN', 'READY_TO_SHIP');

    expect(returnQueueStored('QUEUE-PLAIN'))->toBeNull()
        ->and(returnQueueStored('QUEUE-RETURN'))->toBeNull();

    $order->update(['order_status' => 'TO_RETURN']);
    expect(returnQueueStored('QUEUE-RETURN'))->toBe('pending_verification');

    $order->update(['return_verified_at' => now(), 'return_verified_by' => $this->admin->id]);
    expect(returnQueueStored('QUEUE-RETURN'))->toBe('verified');

    // Skipped wins over verified, posted wins over both: the same order the page shows them in.
    $order->update(['return_dismissed_at' => now(), 'return_dismissed_by' => $this->admin->id]);
    expect(returnQueueStored('QUEUE-RETURN'))->toBe('dismissed');

    $order->update(['posted_return_transaction_id' => 777]);
    expect(returnQueueStored('QUEUE-RETURN'))->toBe('posted');

    // Back off the page when nothing says "return" any more.
    $order->update([
        'posted_return_transaction_id' => 0,
        'return_dismissed_at' => null,
        'return_dismissed_by' => 0,
        'return_verified_at' => null,
        'order_status' => 'COMPLETED',
    ]);
    expect(returnQueueStored('QUEUE-RETURN'))->toBeNull();
});

it('lists a cancelled order while it holds a reservation, and drops it when the units are released', function () {
    returnQueueOrder('shopee', 'QUEUE-RESERVED', 'CANCELLED');
    expect(returnQueueStored('QUEUE-RESERVED'))->toBeNull();

    $reservation = MarketplaceOnOrderReservation::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'QUEUE-RESERVED',
        'warehouse_id' => $this->warehouse->id,
        'item_id' => Item::factory()->create()->id,
        'qty' => 1,
    ]);
    expect(returnQueueStored('QUEUE-RESERVED'))->toBe('pending_verification');

    $reservation->delete();
    expect(returnQueueStored('QUEUE-RESERVED'))->toBeNull();
});

it('lists a cancelled order once the marketplace reported it shipped', function () {
    returnQueueOrder('tiktok', 'QUEUESHIPPED', 'CANCEL');
    expect(returnQueueStored('QUEUESHIPPED'))->toBeNull();

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'queue-shipped',
        'event_type' => '1',
        'shop_ref' => '90001',
        'order_ref' => 'QUEUESHIPPED',
        'order_status' => 'IN_TRANSIT',
        'signature_ok' => true,
        'payload' => ['data' => ['order_id' => 'QUEUESHIPPED', 'order_status' => 'IN_TRANSIT']],
        'received_at' => now()->subHours(3),
    ]);

    expect(returnQueueStored('QUEUESHIPPED'))->toBe('pending_verification');
});

it('follows a return TikTok reported: listed while it runs, off the list when it is cancelled', function () {
    returnQueueOrder('tiktok', 'QUEUEBUYERRETURN', 'COMPLETED');
    expect(returnQueueStored('QUEUEBUYERRETURN'))->toBeNull();

    // The webhook path saves the order first and the return row after it: the row must refresh the order.
    $return = MarketplaceOrderReturn::query()->create([
        'channel' => 'tiktok',
        'order_ref' => 'QUEUEBUYERRETURN',
        'return_ref' => 'RET-1',
        'return_type' => 'RETURN_AND_REFUND',
        'return_status' => 'BUYER_SHIPPED_ITEM',
        'return_role' => 'BUYER',
        'marketplace_updated_at' => now(),
    ]);
    expect(returnQueueStored('QUEUEBUYERRETURN'))->toBe('pending_verification');

    // Only the return row changes when TikTok cancels the return; the order stays COMPLETED.
    $return->update(['return_status' => 'RETURN_OR_REFUND_REQUEST_CANCEL']);
    expect(returnQueueStored('QUEUEBUYERRETURN'))->toBeNull();
});

it('lists a completed Shopee order when its stored order detail carries a return', function () {
    returnQueueOrder('shopee', 'QUEUE-SHADOW', 'COMPLETED');

    $shadow = MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'QUEUE-SHADOW',
        'shop_id' => 90001,
        'channel_status' => 'COMPLETED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => ['response' => ['order_list' => [[
            'order_sn' => 'QUEUE-SHADOW',
            'order_status' => 'COMPLETED',
            'item_list' => [['model_sku' => 'X', 'model_quantity_purchased' => 1]],
        ]]]],
        'last_event_at' => now(),
    ]);
    expect(returnQueueStored('QUEUE-SHADOW'))->toBeNull();

    $shadow->update(['channel_payload' => ['response' => ['order_list' => [[
        'order_sn' => 'QUEUE-SHADOW',
        'order_status' => 'COMPLETED',
        'item_list' => [['model_sku' => 'X', 'return_requested_qty' => 1]],
    ]]]]]);
    expect(returnQueueStored('QUEUE-SHADOW'))->toBe('pending_verification');
});

it('lists a cancelled order when its SELL is typed in by hand, and drops it when that SELL is deleted', function () {
    $customer = Addrbook::factory()->customer()->create();
    returnQueueOrder('shopee', 'QUEUE-HAND-SELL', 'CANCELLED', ['expected_sell_invoice' => 'SP-QUEUE-HAND-SELL']);
    expect(returnQueueStored('QUEUE-HAND-SELL'))->toBeNull();

    // The SELL sets has_sell_invoice on the order with a plain update: no order is saved.
    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SP-QUEUE-HAND-SELL',
        'sender_id' => $this->warehouse->id,
        'receiver_id' => $customer->id,
    ]);
    expect(returnQueueStored('QUEUE-HAND-SELL'))->toBe('pending_verification');

    $sell->delete();
    expect(returnQueueStored('QUEUE-HAND-SELL'))->toBeNull();
});

it('repairs a change that did not pass through the model with the cron sweep', function () {
    returnQueueOrder('shopee', 'QUEUE-BULK-IN', 'COMPLETED');
    returnQueueOrder('shopee', 'QUEUE-BULK-OUT', 'TO_RETURN');

    // Bulk updates skip the model events, so the stored tab is stale after them.
    DB::table('marketplace_channel_orders')->where('order_ref', 'QUEUE-BULK-IN')->update(['order_status' => 'TO_RETURN']);
    DB::table('marketplace_channel_orders')->where('order_ref', 'QUEUE-BULK-OUT')->update(['order_status' => 'COMPLETED']);
    expect(returnQueueStored('QUEUE-BULK-IN'))->toBeNull()
        ->and(returnQueueStored('QUEUE-BULK-OUT'))->toBe('pending_verification');

    $result = app(OmnichannelReturnQueueStatus::class)->sweepRecent();

    expect($result['changed'])->toBe(2)
        ->and(returnQueueStored('QUEUE-BULK-IN'))->toBe('pending_verification')
        ->and(returnQueueStored('QUEUE-BULK-OUT'))->toBeNull();
});

it('rebuilds every order with omnichannel:refresh-return-queue', function () {
    returnQueueOrder('shopee', 'QUEUE-A', 'TO_RETURN');
    returnQueueOrder('shopee', 'QUEUE-B', 'CANCELLED', ['return_verified_at' => now()]);
    returnQueueOrder('shopee', 'QUEUE-C', 'CANCELLED', ['return_dismissed_at' => now()]);
    returnQueueOrder('shopee', 'QUEUE-D', 'COMPLETED', ['last_event_at' => now()->subDays(40)]);

    DB::table('marketplace_channel_orders')->update([OmnichannelReturnQueueStatus::COLUMN => 'posted']);

    $this->artisan('omnichannel:refresh-return-queue')->assertSuccessful();

    expect(returnQueueStored('QUEUE-A'))->toBe('pending_verification')
        ->and(returnQueueStored('QUEUE-B'))->toBe('verified')
        ->and(returnQueueStored('QUEUE-C'))->toBe('dismissed')
        ->and(returnQueueStored('QUEUE-D'))->toBeNull();
});

it('stores the same orders as the slow definition finds', function () {
    returnQueueOrder('shopee', 'PAR-NEVER-PAID', 'CANCELLED');
    returnQueueOrder('shopee', 'PAR-REQUEST', 'IN_CANCEL');
    returnQueueOrder('shopee', 'PAR-HANDED', 'CANCELLED', ['ready_to_ship_cleared_at' => now()->subDay()]);
    returnQueueOrder('shopee', 'PAR-BUYER-RETURN', 'TO_RETURN');
    returnQueueOrder('shopee', 'PAR-VERIFIED', 'TO_RETURN', ['return_verified_at' => now()]);
    returnQueueOrder('tiktok', 'PARCOMPLETED', 'COMPLETED');
    returnQueueOrder('tiktok', 'PARSHIPPED', 'CANCEL');
    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'par-shipped',
        'event_type' => '1',
        'shop_ref' => '90001',
        'order_ref' => 'PARSHIPPED',
        'order_status' => 'IN_TRANSIT',
        'signature_ok' => true,
        'payload' => ['data' => ['order_id' => 'PARSHIPPED', 'order_status' => 'IN_TRANSIT']],
        'received_at' => now()->subHours(3),
    ]);

    $expected = ['PAR-BUYER-RETURN', 'PAR-HANDED', 'PARSHIPPED'];

    expect(returnQueueSlowPendingRefs())->toBe($expected)
        ->and(returnQueueListedPendingRefs())->toBe($expected);

    // A rebuild finds nothing to correct: the hooks already stored every answer.
    expect(app(OmnichannelReturnQueueStatus::class)->rebuildAll())->toBe(['checked' => 7, 'changed' => 0]);
});

it('keeps working before the migration is run, and the migration fills the column', function () {
    $migration = require database_path('migrations/2027_01_02_110000_add_return_queue_status_to_marketplace_channel_orders.php');
    returnQueueOrder('shopee', 'MIG-BEFORE', 'TO_RETURN');
    returnQueueOrder('shopee', 'MIG-VERIFIED', 'TO_RETURN', ['return_verified_at' => now()]);

    // New code, old table: the hours between the deploy and the migrate command.
    $migration->down();
    expect(Schema::hasColumn('marketplace_channel_orders', OmnichannelReturnQueueStatus::COLUMN))->toBeFalse();

    returnQueueOrder('shopee', 'MIG-DURING', 'TO_RETURN');
    expect(returnQueueListedPendingRefs())->toBe(['MIG-BEFORE', 'MIG-DURING']);
    expect(app(OmnichannelMarketplaceReturnWorkflow::class)->statsCounts(['channel' => 'all']))->toBe([
        'pending_verification' => 2,
        'verified' => 1,
        'posted' => null,
        'dismissed' => null,
        'all' => null,
    ]);
    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('MIG-DURING', false)
        ->assertSee('data-testid="omnichannel-returns-tab-count-pending_verification">2<', false);

    $migration->up();

    expect(returnQueueStored('MIG-BEFORE'))->toBe('pending_verification')
        ->and(returnQueueStored('MIG-DURING'))->toBe('pending_verification')
        ->and(returnQueueStored('MIG-VERIFIED'))->toBe('verified')
        ->and(returnQueueListedPendingRefs())->toBe(['MIG-BEFORE', 'MIG-DURING']);
});

it('shows a number on the two tabs that wait for someone, and on the open tab only', function () {
    returnQueueOrder('shopee', 'CARD-PENDING-1', 'TO_RETURN');
    returnQueueOrder('shopee', 'CARD-PENDING-2', 'TO_RETURN');
    returnQueueOrder('shopee', 'CARD-VERIFIED', 'TO_RETURN', ['return_verified_at' => now()]);
    returnQueueOrder('shopee', 'CARD-DISMISSED', 'TO_RETURN', ['return_dismissed_at' => now()]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('CARD-PENDING-1', false)
        ->assertDontSee('CARD-VERIFIED', false)
        ->assertSee('data-testid="omnichannel-returns-tab-count-pending_verification">2<', false)
        ->assertSee('data-testid="omnichannel-returns-tab-count-verified">1<', false)
        ->assertSee('data-testid="omnichannel-returns-tab-open-hint-posted"', false)
        ->assertSee('data-testid="omnichannel-returns-tab-open-hint-dismissed"', false)
        ->assertSee('data-testid="omnichannel-returns-tab-open-hint-all"', false);

    // An uncounted tab shows its own total while it is open.
    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index', ['status' => 'dismissed']))
        ->assertOk()
        ->assertSee('CARD-DISMISSED', false)
        ->assertSee('data-testid="omnichannel-returns-tab-count-dismissed">1<', false)
        ->assertSee('data-testid="omnichannel-returns-tab-count-pending_verification">2<', false)
        ->assertSee('data-testid="omnichannel-returns-tab-open-hint-all"', false);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index', ['status' => 'all']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-tab-count-all">4<', false);

    // No second request for the numbers.
    expect(Route::has('omnichannel.returns.stats'))->toBeFalse();
});

it('opens without calling the marketplace, and still offers the manual sale when lines are not stored', function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.channels' => ['tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => true,
        'tiktok_shop.driver' => 'mock',
    ]);
    Http::preventStrayRequests();
    $api = new ReturnQueueCountingTikTokApi(app(TikTokShopOAuthService::class));
    app()->instance(TikTokShopOpenApiService::class, $api);

    $customer = Addrbook::factory()->customer()->create();
    Jubeliosync::create([
        'warehouse_id' => $this->warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 32327,
        'jubelio_store_name' => 'TikTok Online',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);
    seedNativeShopCustomerMapping(MarketplaceWarehouseSync::CHANNEL_TIKTOK, '90001', (int) $this->warehouse->id, (int) $customer->id);

    // Cancelled after "Sudah diserahkan kurir", no SELL yet, and no lines stored for it anywhere.
    $order = returnQueueOrder('tiktok', '5870000000000001', 'CANCEL', ['ready_to_ship_cleared_at' => now()->subDay()]);
    expect(returnQueueStored('5870000000000001'))->toBe('pending_verification');

    $this->actingAs($this->admin)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('5870000000000001', false)
        // The list cannot know the lines without asking TikTok, so it offers the button; the click asks.
        ->assertSee('data-testid="omnichannel-returns-manual-sell-'.$order->id.'"', false);

    expect($api->orderDetailCalls)->toBe(0);
    Http::assertNothingSent();
});

it('does not repeat its lookups for every row', function () {
    $countQueries = function (): int {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $this->actingAs($this->admin)->get(route('omnichannel.returns.index'))->assertOk();
        DB::getEventDispatcher()->forget(\Illuminate\Database\Events\QueryExecuted::class);

        return $count;
    };

    foreach (range(1, 4) as $n) {
        returnQueueOrder('shopee', 'ROWS-'.$n, 'TO_RETURN');
    }
    $withFour = $countQueries();

    foreach (range(5, 16) as $n) {
        returnQueueOrder('shopee', 'ROWS-'.$n, 'TO_RETURN');
    }
    $withSixteen = $countQueries();

    // Twelve more rows. Before the stored tab each row cost some 280 queries; the ceiling leaves room for
    // the few lookups that are really per order (its shadow, its listing push state).
    expect(($withSixteen - $withFour) / 12)->toBeLessThan(12);
});
