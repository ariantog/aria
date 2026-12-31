<?php

use App\Jobs\PersistShopeePushInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceListingPushTargetResolver;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelChannelOrderManualSellPrefillService;
use App\Services\Marketplace\OmnichannelMarkOrderFinishedService;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\OmnichannelShippedOrderPoster;
use App\Services\Marketplace\ShopeeFlexiAwbStagingMoveCoordinator;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/*
 * ari, 2026-12-31: "only post the sell in rupiah, and only after you can get the escrow amount in rupiah,
 * usually you have to wait for the order to be completed". Plus: no push to the Indonesian Shopee shop for a
 * FLEXI mapping, and a warning that stays on the order when stock is short at Minta AWB.
 */

const RUPIAH_FLEXI_SHOP = 9999;
const RUPIAH_DOMESTIC_SHOP = 100;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.webhook.unified_storage' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.flexi.auto_staging_move' => true,
        'services.shopee_push.shadow_enabled' => true,
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'k',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => RUPIAH_DOMESTIC_SHOP,
    ]);
    $token = fn (int $shopId): array => [
        'shop_id' => $shopId, 'access_token' => 'a'.$shopId, 'refresh_token' => 'r', 'expires_at' => now()->addYear()->toIso8601String(),
    ];
    Setting::query()->updateOrCreate(['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG], [
        'group' => 'shopee_admin', 'name' => 'x',
        'value' => $token(RUPIAH_DOMESTIC_SHOP) + ['shops' => [(string) RUPIAH_FLEXI_SHOP => $token(RUPIAH_FLEXI_SHOP)]],
    ]);

    User::query()->whereKey(User::SUPERADMIN_ID)->first() ?? User::factory()->create(['id' => User::SUPERADMIN_ID]);
    ShopeeFlexiShop::query()->create(['shop_id' => RUPIAH_FLEXI_SHOP, 'invoice_prefix' => 'SPMY', 'direct_order_ingest' => true]);

    $this->pickup = Addrbook::factory()->warehouse()->create(['name' => 'Gudang asal']);
    $this->flexi = Addrbook::factory()->warehouse()->create(['name' => 'Gudang FLEXI', 'arrangement_enabled' => true]);
    $this->customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create(['code' => 'SKU-RUPIAH', 'price' => 90000, 'shopee_item_id' => 1, 'shopee_model_id' => 2]);
    WarehouseItem::create(['warehouse_id' => $this->pickup->id, 'item_id' => $this->item->id, 'quantity' => 10, 'on_order' => 0]);

    app(OmnichannelSettingStore::class)->set(OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID, (string) $this->flexi->id);
    Shopeesync::create([
        'warehouse_id' => $this->pickup->id, 'shop_id' => RUPIAH_FLEXI_SHOP, 'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1, 'shopee_warehouse_name' => 'W',
    ]);
    seedNativeShopCustomerMapping(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, (string) RUPIAH_FLEXI_SHOP, (int) $this->pickup->id, (int) $this->customer->id);

    $this->status = 'READY_TO_SHIP';
    $this->domesticStatus = null;
    $this->completedAt = now()->timestamp;
    // shop id => order_income Shopee returns there.
    $this->escrow = [];
    $this->escrowCalls = 0;
    $this->shopeeDown = false;
    Http::fake(function (Illuminate\Http\Client\Request $request) {
        if ($this->shopeeDown) {
            throw new ConnectionException('Shopee unreachable');
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $shopId = (int) ($query['shop_id'] ?? 0);

        if (str_contains($request->url(), 'get_order_detail')) {
            return Http::response(['error' => '', 'response' => ['order_list' => [
                rupiahOrderRow($this, (string) $query['order_sn_list'], $shopId === RUPIAH_DOMESTIC_SHOP ? ($this->domesticStatus ?? $this->status) : $this->status),
            ]]]);
        }
        if (str_contains($request->url(), 'get_escrow_detail')) {
            $this->escrowCalls++;

            return Http::response(['error' => '', 'response' => isset($this->escrow[$shopId]) ? ['order_income' => $this->escrow[$shopId]] : []]);
        }

        return Http::response(['error' => 'x', 'message' => 'no'], 404);
    });
});

function rupiahOrderRow($test, string $sn, string $status): array
{
    return [
        'order_sn' => $sn,
        'order_status' => $status,
        'currency' => 'MYR',
        'total_amount' => 45.80,
        'create_time' => $test->completedAt - 5 * 86400,
        'update_time' => $test->completedAt,
        'item_list' => [[
            'item_id' => 1, 'model_id' => 2, 'model_sku' => 'SKU-RUPIAH', 'model_quantity_purchased' => 2,
            'model_discounted_price' => 22.90, 'product_location_id' => 'IDZ',
        ]],
        'package_list' => [['package_number' => 'P1', 'product_location_id' => 'IDZ', 'item_list' => []]],
    ];
}

function rupiahPush($test, string $sn, string $status, int $shopId = RUPIAH_FLEXI_SHOP): MarketplaceChannelOrder
{
    static $tick = 0;
    $test->status = $status;
    PersistShopeePushInboxJob::dispatchSync([
        'code' => 3, 'shop_id' => $shopId, 'timestamp' => now()->timestamp + (++$tick),
        'data' => ['ordersn' => $sn, 'status' => $status, 'update_time' => now()->timestamp, 'item_list' => rupiahOrderRow($test, $sn, $status)['item_list']],
    ]);

    return rupiahOrder($sn);
}

function rupiahOrder(string $sn): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', $sn)->firstOrFail();
}

function rupiahMinta(string $sn): ?string
{
    MarketplaceChannelOrder::query()->where('order_ref', $sn)->update(['awb_document_requested_at' => now(), 'awb_document_ready_at' => now()]);

    return app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(RUPIAH_FLEXI_SHOP, $sn);
}

/** Order arrives, Minta AWB, COMPLETED push (Shopee has no escrow yet unless the test set it). */
function rupiahCompletedOrder($test, string $sn): MarketplaceChannelOrder
{
    rupiahPush($test, $sn, 'READY_TO_SHIP');
    expect(rupiahMinta($sn))->toBeNull();

    return rupiahPush($test, $sn, 'COMPLETED');
}

function rupiahSell(string $sn): ?Transaction
{
    return Transaction::query()->where('type', Transaction::TYPE_SELL)->where('invoice', 'like', '%'.$sn)->first();
}

function rupiahQty(Addrbook $warehouse, Item $item): float
{
    return (float) WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $item->id)->value('quantity');
}

function rupiahEscrow(): array
{
    return ['escrow_amount' => 38.10, 'escrow_amount_pri' => 141000, 'pri_currency' => 'IDR', 'aff_currency' => 'MYR', 'exchange_rate' => 0.00027];
}

it('posts no flexi sale from any route while shopee has no rupiah escrow, and shows it as waiting', function () {
    $order = rupiahCompletedOrder($this, 'RUP-WAIT');

    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    $this->artisan('omnichannel:post-shipped-orders', ['--order-ref' => 'RUP-WAIT'])
        ->expectsOutputToContain(OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW)->assertSuccessful();
    $this->artisan('shopee:flexi-post-escrow-sells')->assertSuccessful();
    $result = app(OmnichannelShippedOrderPoster::class)->postOrder($order->fresh(), false, true, true);
    $manual = app(OmnichannelChannelOrderManualSellPrefillService::class)->build($order->fresh());

    expect(rupiahSell('RUP-WAIT'))->toBeNull()
        ->and($result['posted'])->toBeFalse()
        ->and($result['skipped'])->toBeTrue()
        ->and($result['error'])->toBe(OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW)
        ->and($manual['success'])->toBeFalse()
        ->and(rupiahQty($this->flexi, $this->item))->toBe(2.0);

    $order = $order->fresh();
    expect($order->post_sell_block_reason)->toBe(OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW)
        ->and((bool) $order->post_sell_kpi_error)->toBeFalse()
        ->and((bool) $order->post_sell_kpi_eligible)->toBeFalse()
        ->and(app(OmnichannelMarkOrderFinishedService::class)->qualifiesForPostSellErrorFinish($order))->toBeFalse();

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');
    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => 'RUP-WAIT']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-sell-state-waiting-'.$order->id.'"', false)
        ->assertSee('menunggu nominal rupiah', false);
});

it('posts the sale with the rupiah escrow amount on the completed day once shopee gives it', function () {
    $completedDay = now()->toDateString();
    rupiahCompletedOrder($this, 'RUP-LATER');
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect(rupiahSell('RUP-LATER'))->toBeNull();
    $asked = $this->escrowCalls;

    // Not asked again within a few hours, also not when the amount is there.
    $this->escrow[RUPIAH_FLEXI_SHOP] = rupiahEscrow();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect($this->escrowCalls)->toBe($asked);

    // Escrow can take weeks: past the 30-day posting window the order is still checked.
    $this->travel(45)->days();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();

    $sell = rupiahSell('RUP-LATER');
    expect($sell)->not->toBeNull()
        ->and($sell->invoice)->toBe('SPMY-RUP-LATER')
        ->and(abs((float) $sell->total))->toBe(141000.0)
        ->and((float) $sell->details()->sum('total'))->toBe(141000.0)
        ->and($sell->date->toDateString())->toBe($completedDay)
        ->and((int) $sell->sender_id)->toBe($this->flexi->id)
        ->and((int) $sell->receiver_id)->toBe($this->customer->id)
        ->and((int) rupiahOrder('RUP-LATER')->posted_transaction_id)->toBe($sell->id)
        ->and(rupiahQty($this->flexi, $this->item))->toBe(0.0)
        ->and(rupiahQty($this->pickup, $this->item))->toBe(8.0)
        ->and((float) WarehouseItem::query()->where('item_id', $this->item->id)->sum('on_order'))->toBe(0.0);

    $this->travel(1)->days();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    rupiahPush($this, 'RUP-LATER', 'COMPLETED');
    expect(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(1);
});

it('posts at the completed push when the rupiah escrow is already there', function () {
    $this->escrow[RUPIAH_FLEXI_SHOP] = rupiahEscrow();
    rupiahCompletedOrder($this, 'RUP-PUSH');

    expect(abs((float) rupiahSell('RUP-PUSH')?->total))->toBe(141000.0);
});

it('waits until the indonesian side is completed too, then posts without another push', function () {
    $this->escrow[RUPIAH_FLEXI_SHOP] = rupiahEscrow();
    $this->domesticStatus = 'SHIPPED';
    rupiahCompletedOrder($this, 'RUP-EXPORT-FIRST');
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect(rupiahSell('RUP-EXPORT-FIRST'))->toBeNull();

    $this->domesticStatus = 'COMPLETED';
    $this->travel(4)->hours();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect(abs((float) rupiahSell('RUP-EXPORT-FIRST')?->total))->toBe(141000.0);
});

it('keeps going when shopee cannot be reached for one order', function () {
    rupiahCompletedOrder($this, 'RUP-DOWN');
    $this->shopeeDown = true;
    $this->artisan('omnichannel:post-shipped-orders')->expectsOutputToContain('RUP-DOWN')->assertSuccessful();
    expect(rupiahSell('RUP-DOWN'))->toBeNull();
});

it('only takes an amount that is certainly rupiah', function (array $escrow, ?float $posted) {
    $this->escrow = $escrow;
    rupiahCompletedOrder($this, 'RUP-CUR');

    $sell = rupiahSell('RUP-CUR');
    expect($sell === null ? null : abs((float) $sell->total))->toBe($posted);
})->with([
    'ringgit only' => [[RUPIAH_FLEXI_SHOP => ['escrow_amount' => 38.10]], null],
    'exchange rate only' => [[RUPIAH_FLEXI_SHOP => ['escrow_amount' => 38.10, 'exchange_rate' => 3700, 'aff_currency' => 'MYR', 'pri_currency' => 'IDR']], null],
    'indonesian shop, no currency stated' => [[RUPIAH_DOMESTIC_SHOP => ['escrow_amount' => 141000]], 141000.0],
    'indonesian shop answers in ringgit' => [[RUPIAH_DOMESTIC_SHOP => ['escrow_amount' => 38.10]], null],
    'rate only at the flexi shop, rupiah at the indonesian shop' => [[
        RUPIAH_FLEXI_SHOP => ['escrow_amount' => 38.10, 'exchange_rate' => 3700, 'aff_currency' => 'MYR'],
        RUPIAH_DOMESTIC_SHOP => ['escrow_amount' => 141000],
    ], 141000.0],
]);

it('never sells an old completed order whose units aria did not move', function () {
    $order = rupiahPush($this, 'RUP-OLD', 'COMPLETED');
    $asked = $this->escrowCalls;
    $this->escrow[RUPIAH_FLEXI_SHOP] = rupiahEscrow();
    WarehouseItem::create(['warehouse_id' => $this->flexi->id, 'item_id' => $this->item->id, 'quantity' => 5, 'on_order' => 0]);

    $this->travel(45)->days();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();

    expect(rupiahSell('RUP-OLD'))->toBeNull()
        ->and($this->escrowCalls)->toBe($asked)
        ->and((bool) $order->fresh()->post_sell_kpi_error)->toBeFalse()
        ->and($order->fresh()->post_sell_block_reason)->toBeNull();
});

it('keeps the rupiah rule when the indonesian shop took over the order row', function () {
    seedNativeShopCustomerMapping(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, (string) RUPIAH_DOMESTIC_SHOP, (int) $this->pickup->id, (int) $this->customer->id);
    $order = rupiahCompletedOrder($this, 'RUP-FLIP');
    $order->update(['shop_ref' => (string) RUPIAH_DOMESTIC_SHOP, 'awb_printed_at' => now(), 'awb_scanned_at' => now(), 'ready_to_ship_cleared_at' => now()]);
    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());
    // A row flagged under the old rules.
    MarketplaceChannelOrder::query()->whereKey($order->id)->update(['post_sell_shipped' => 1, 'post_sell_kpi_eligible' => 1, 'post_sell_kpi_error' => 0, 'post_sell_block_reason' => null]);

    expect(MarketplaceWebhookEvent::query()->where('order_ref', 'RUP-FLIP')->where('shop_ref', (string) RUPIAH_FLEXI_SHOP)->exists())->toBeTrue();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect(rupiahSell('RUP-FLIP'))->toBeNull()
        ->and((bool) $order->fresh()->post_sell_kpi_eligible)->toBeFalse();

    $this->escrow[RUPIAH_FLEXI_SHOP] = rupiahEscrow();
    $this->travel(4)->hours();
    $this->artisan('omnichannel:post-shipped-orders')->assertSuccessful();
    expect(abs((float) rupiahSell('RUP-FLIP')?->total))->toBe(141000.0)
        ->and(rupiahSell('RUP-FLIP')->invoice)->toBe('SPMY-RUP-FLIP');
});

it('keeps a short stock warning on the order until the units are moved', function () {
    WarehouseItem::query()->where('warehouse_id', $this->pickup->id)->update(['quantity' => 1]);
    rupiahPush($this, 'RUP-SHORT', 'READY_TO_SHIP');
    expect(rupiahMinta('RUP-SHORT'))->toContain('SKU-RUPIAH (ada 1, butuh 2)');

    $warning = 'Stok gudang asal kurang: SKU-RUPIAH (ada 1, butuh 2). Unit belum dipindah ke gudang FLEXI.';
    $order = rupiahOrder('RUP-SHORT');
    expect($order->post_sell_block_reason)->toStartWith($warning)
        ->and($order->error_status)->toBe(MarketplaceChannelOrderWorkflowStatus::ERROR_STOCK_SHORTAGE);

    // Still there after the next Shopee push.
    $order = rupiahPush($this, 'RUP-SHORT', 'SHIPPED');
    expect($order->post_sell_block_reason)->toStartWith($warning)
        ->and($order->error_status)->toBe(MarketplaceChannelOrderWorkflowStatus::ERROR_STOCK_SHORTAGE);

    WarehouseItem::query()->where('warehouse_id', $this->pickup->id)->update(['quantity' => 5]);
    expect(rupiahMinta('RUP-SHORT'))->toBeNull();
    $order = rupiahOrder('RUP-SHORT');
    expect($order->post_sell_block_reason)->toBe(OmnichannelPostSellEligibility::FLEXI_WAIT_COMPLETED)
        ->and($order->error_status)->toBeNull()
        ->and(rupiahQty($this->flexi, $this->item))->toBe(2.0);
});

it('shows the warning of every short order after one bulk click', function () {
    WarehouseItem::query()->where('warehouse_id', $this->pickup->id)->update(['quantity' => 1]);
    foreach (['RUP-BULK-A', 'RUP-BULK-B'] as $sn) {
        rupiahPush($this, $sn, 'SHIPPED');
    }
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $this->actingAs($user)->post(route('omnichannel.orders.bulk-clear-ready-to-ship'), ['rows' => [
        ['channel' => 'shopee', 'order_ref' => 'RUP-BULK-A'],
        ['channel' => 'shopee', 'order_ref' => 'RUP-BULK-B'],
    ]])->assertRedirect();

    expect(session('warning'))->toContain('FLEXI MOVE RUP-BULK-A: Stok')->toContain('FLEXI MOVE RUP-BULK-B: Stok');
});

it('never returns a flexi shop as a stock push target', function () {
    $map = fn (string $channel, string $shopRef) => MarketplaceWarehouseSync::query()->updateOrCreate(
        ['warehouse_id' => $this->pickup->id, 'channel' => $channel, 'shop_ref' => $shopRef],
        ['platform_warehouse_id' => '1', 'platform_location_id' => 'IDZ', 'shop_cipher' => ''],
    );
    $shops = fn (): array => array_column(app(MarketplaceListingPushTargetResolver::class)->targetsForWarehouse($this->pickup->id), 'shop_ref');

    // Only the FLEXI mapping: nothing, also not through the legacy shopee_syncs rows.
    $map('shopee', (string) RUPIAH_FLEXI_SHOP);
    expect($shops())->toBe([])
        ->and(app(MarketplaceListingPushTargetResolver::class)->shopeeTargetsForShop(RUPIAH_FLEXI_SHOP))->toBe([]);

    $map('shopee', (string) RUPIAH_DOMESTIC_SHOP);
    $map('tiktok', 'tt-1');
    expect($shops())->toBe([(string) RUPIAH_DOMESTIC_SHOP, 'tt-1']);

    MarketplaceWarehouseSync::query()->delete();
    expect($shops())->toBe([]);
});

it('lists flexi sales posted in ringgit and changes nothing', function () {
    $sell = function (string $invoice, float $total): void {
        $transaction = Transaction::factory()->create([
            'type' => Transaction::TYPE_SELL, 'invoice' => $invoice, 'date' => '2026-12-20', 'total' => -$total,
            'sender_id' => $this->flexi->id, 'receiver_id' => $this->customer->id,
        ]);
        TransactionDetail::create([
            'transaction_id' => $transaction->id, 'date' => '2026-12-20', 'transaction_type' => Transaction::TYPE_SELL,
            'sender_id' => $this->flexi->id, 'receiver_id' => $this->customer->id, 'item_id' => $this->item->id,
            'quantity' => 2, 'price' => $total / 2, 'discount' => 0, 'total' => $total,
        ]);
    };
    $sell('SPMY-RINGGIT', 45.80);
    $sell('SPMY-RUPIAH', 141000);
    $sell('SP-DOMESTIC', 45.80);
    $before = Transaction::query()->orderBy('id')->get()->toArray();

    $this->artisan('omnichannel:flexi-ringgit-sales')
        ->expectsOutputToContain('SPMY-RINGGIT')
        ->expectsOutputToContain('1 SELL terlihat memakai nominal ringgit')
        ->doesntExpectOutputToContain('SPMY-RUPIAH')
        ->doesntExpectOutputToContain('SP-DOMESTIC')
        ->assertSuccessful();
    expect(Transaction::query()->orderBy('id')->get()->toArray())->toBe($before);
});
