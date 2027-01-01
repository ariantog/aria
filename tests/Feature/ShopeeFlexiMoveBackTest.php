<?php

use App\Jobs\PersistShopeePushInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelBuyerCancelMarketplaceReconcile;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeeFlexiAwbStagingMoveCoordinator;
use App\Services\Marketplace\ShopeeFlexiStagingMoveBack;
use App\Services\Marketplace\TikTokListingStockWriter;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeListingStockWriter;
use Illuminate\Support\Facades\Http;

/*
 * FLEXI order cancelled / returned after Minta AWB moved its units to the FLEXI gudang (ari, 2026-12-31):
 * still in the warehouse → straight back to the original gudang; already shipped → only via Returns → Verify.
 */

const FLEXI_BACK_SHOP = 9999;
const FLEXI_BACK_DOMESTIC = 100;

beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.webhook.unified_storage' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.flexi.auto_staging_move' => true,
        'services.shopee_push.shadow_enabled' => true,
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'k',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => FLEXI_BACK_DOMESTIC,
    ]);
    $token = fn (int $shopId): array => [
        'shop_id' => $shopId, 'access_token' => 'a'.$shopId, 'refresh_token' => 'r', 'expires_at' => now()->addHours(3)->toIso8601String(),
    ];
    Setting::query()->updateOrCreate(['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG], [
        'group' => 'shopee_admin', 'name' => 'x',
        'value' => $token(FLEXI_BACK_DOMESTIC) + ['shops' => [(string) FLEXI_BACK_SHOP => $token(FLEXI_BACK_SHOP)]],
    ]);

    User::query()->whereKey(User::SUPERADMIN_ID)->first() ?? User::factory()->create(['id' => User::SUPERADMIN_ID]);
    ShopeeFlexiShop::query()->create(['shop_id' => FLEXI_BACK_SHOP, 'invoice_prefix' => 'SPMY', 'direct_order_ingest' => true]);

    $this->pickup = Addrbook::factory()->warehouse()->create(['name' => 'Gudang asal']);
    $this->flexi = Addrbook::factory()->warehouse()->create(['name' => 'Gudang FLEXI', 'arrangement_enabled' => true]);
    $customer = Addrbook::factory()->customer()->create();
    $this->item = Item::factory()->create(['code' => 'SKU-BACK-A', 'price' => 50000, 'shopee_item_id' => 1, 'shopee_model_id' => 2]);
    $this->itemB = Item::factory()->create(['code' => 'SKU-BACK-B', 'price' => 70000, 'shopee_item_id' => 3, 'shopee_model_id' => 4]);
    foreach ([$this->item, $this->itemB] as $item) {
        WarehouseItem::create(['warehouse_id' => $this->pickup->id, 'item_id' => $item->id, 'quantity' => 10, 'on_order' => 0]);
    }

    app(OmnichannelSettingStore::class)->set(OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID, (string) $this->flexi->id);
    Shopeesync::create([
        'warehouse_id' => $this->pickup->id, 'shop_id' => FLEXI_BACK_SHOP, 'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 1, 'shopee_warehouse_name' => 'W',
    ]);
    seedNativeShopCustomerMapping(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, (string) FLEXI_BACK_SHOP, (int) $this->pickup->id, (int) $customer->id);

    // order_sn => status Shopee reports on get_order_detail.
    $this->remote = [];
    $this->lines = [];
    Http::fake(function (Illuminate\Http\Client\Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $sn = $query['order_sn_list'] ?? '';

        return str_contains($request->url(), 'get_order_detail')
            ? Http::response(['error' => '', 'response' => ['order_list' => isset($this->remote[$sn]) ? [flexiBackRow($this, $sn)] : []]])
            : Http::response(['error' => 'x', 'message' => 'no'], 404);
    });
});

function flexiBackRow($test, string $sn): array
{
    return [
        'order_sn' => $sn,
        'order_status' => $test->remote[$sn],
        'currency' => 'MYR',
        'total_amount' => 45.80,
        'create_time' => now()->subDays(2)->timestamp,
        'update_time' => now()->timestamp,
        'item_list' => $test->lines[$sn] ?? [[
            'item_id' => 1, 'model_id' => 2, 'model_sku' => 'SKU-BACK-A', 'model_quantity_purchased' => 2,
            'model_discounted_price' => 22.90, 'product_location_id' => 'IDZ',
        ]],
        'package_list' => [['package_number' => 'P1', 'product_location_id' => 'IDZ', 'item_list' => []]],
    ];
}

function flexiBackPush($test, string $sn, string $status): MarketplaceChannelOrder
{
    static $tick = 0;
    $test->remote[$sn] = $status;
    PersistShopeePushInboxJob::dispatchSync([
        'code' => 3, 'shop_id' => FLEXI_BACK_SHOP, 'timestamp' => now()->timestamp + (++$tick),
        'data' => ['ordersn' => $sn, 'status' => $status, 'update_time' => now()->timestamp, 'item_list' => flexiBackRow($test, $sn)['item_list']],
    ]);

    return flexiBackOrder($sn);
}

function flexiBackOrder(string $sn): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', $sn)->firstOrFail();
}

function flexiBackMinta(string $sn): ?string
{
    return app(ShopeeFlexiAwbStagingMoveCoordinator::class)->afterAwbPrepareSucceeded(FLEXI_BACK_SHOP, $sn);
}

/** @return array{0: float, 1: float} [gudang asal, gudang FLEXI] */
function flexiBackQty($test, ?Item $item = null): array
{
    $qty = fn (Addrbook $warehouse): float => (float) WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', ($item ?? $test->item)->id)
        ->value('quantity');

    return [$qty($test->pickup), $qty($test->flexi)];
}

function flexiBackMoves(string $sn): int
{
    return Transaction::query()->where('type', Transaction::TYPE_MOVE)->where('invoice', 'FLEXI-BACK-'.$sn)->count();
}

function flexiBackVerify($test, string $sn): Illuminate\Testing\TestResponse
{
    return $test->actingAs(User::query()->find(User::SUPERADMIN_ID))
        ->from(route('omnichannel.returns.index'))
        ->post(route('omnichannel.returns.verify', flexiBackOrder($sn)));
}

it('gives the units back once when a flexi order is cancelled after Minta AWB', function () {
    $totalBefore = (float) $this->item->fresh()->qty;
    flexiBackPush($this, 'BACK1', 'READY_TO_SHIP');
    expect(flexiBackMinta('BACK1'))->toBeNull()
        ->and(flexiBackQty($this))->toBe([8.0, 2.0]);

    flexiBackPush($this, 'BACK1', 'IN_CANCEL');
    expect(flexiBackQty($this))->toBe([8.0, 2.0]);

    flexiBackPush($this, 'BACK1', 'CANCELLED');
    flexiBackPush($this, 'BACK1', 'CANCELLED');
    app(ShopeeFlexiStagingMoveBack::class)->afterCancel(flexiBackOrder('BACK1'));

    $back = Transaction::query()->where('invoice', 'FLEXI-BACK-BACK1')->sole();
    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and((int) $back->type)->toBe(Transaction::TYPE_MOVE)
        ->and((int) $back->sender_id)->toBe((int) $this->flexi->id)
        ->and((int) $back->receiver_id)->toBe((int) $this->pickup->id)
        ->and((float) WarehouseItem::query()->sum('on_order'))->toBe(0.0)
        ->and(MarketplaceOnOrderReservation::query()->count())->toBe(0)
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(0)
        ->and((float) $this->item->fresh()->qty)->toBe($totalBefore);

    // Minta again on the cancelled order must not take the units a second time.
    expect(flexiBackMinta('BACK1'))->toContain('sudah dibatalkan')
        ->and(flexiBackQty($this))->toBe([10.0, 0.0]);
    $this->artisan('omnichannel:on-order-qty-check')->assertSuccessful();
});

it('moves nothing when the order is cancelled before Minta AWB', function () {
    flexiBackPush($this, 'BACK2', 'READY_TO_SHIP');
    flexiBackPush($this, 'BACK2', 'CANCELLED');

    expect(flexiBackMinta('BACK2'))->toContain('sudah dibatalkan')
        ->and(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and(Transaction::query()->count())->toBe(0);
});

it('returns the units to the gudang the move took them from, whatever the order row says later', function () {
    flexiBackPush($this, 'BACK3', 'READY_TO_SHIP');
    flexiBackMinta('BACK3');
    $other = Addrbook::factory()->warehouse()->create(['name' => 'Gudang B']);
    MarketplaceChannelOrder::query()->where('order_ref', 'BACK3')->update([
        'aria_warehouse_id' => $other->id,
        'shop_ref' => (string) FLEXI_BACK_DOMESTIC,
    ]);

    $order = flexiBackOrder('BACK3');
    $order->order_status = 'CANCELLED';
    $order->save();

    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and((int) $order->fresh()->aria_warehouse_id)->toBe((int) $other->id);
});

it('still gives the units back when the cancel push lands while Minta AWB is running', function () {
    flexiBackPush($this, 'BACK4', 'READY_TO_SHIP');
    Transaction::created(function (Transaction $transaction): void {
        if ($transaction->invoice === 'FLEXI-STG-BACK4') {
            MarketplaceChannelOrder::query()->where('order_ref', 'BACK4')->update(['order_status' => 'CANCELLED']);
        }
    });

    expect(flexiBackMinta('BACK4'))->toContain('sudah dibatalkan')
        ->and(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and(flexiBackMoves('BACK4'))->toBe(1);
});

it('gives the units back when the cancel is found by the marketplace reconcile', function () {
    flexiBackPush($this, 'BACK5', 'READY_TO_SHIP');
    flexiBackMinta('BACK5');
    $order = flexiBackPush($this, 'BACK5', 'IN_CANCEL');

    $this->remote['BACK5'] = 'CANCELLED';
    app(OmnichannelBuyerCancelMarketplaceReconcile::class)->syncOrderFromMarketplace($order);

    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and(flexiBackMoves('BACK5'))->toBe(1);
});

it('holds the units until Returns Verify when the parcel already left', function (string $how) {
    flexiBackPush($this, 'LEFT1', 'READY_TO_SHIP');
    flexiBackMinta('LEFT1');
    if ($how === 'shipped') {
        flexiBackPush($this, 'LEFT1', 'SHIPPED');
    } else {
        $order = flexiBackOrder('LEFT1');
        $order->{$how} = now();
        $order->save();
    }
    flexiBackPush($this, 'LEFT1', 'CANCELLED');
    expect(flexiBackQty($this))->toBe([8.0, 2.0]);

    $order = flexiBackOrder('LEFT1');
    $this->actingAs(User::query()->find(User::SUPERADMIN_ID))
        ->get(route('omnichannel.returns.index', ['order_ref' => 'LEFT1']))
        ->assertOk()
        ->assertSee('omnichannel-returns-verify-'.$order->id, false)
        ->assertSee('omnichannel-returns-flexi-move-back-hint-'.$order->id, false);

    flexiBackVerify($this, 'LEFT1')->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'gudang asal'));
    $order->refresh();
    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and((int) $order->posted_return_transaction_id)
        ->toBe((int) Transaction::query()->where('invoice', 'FLEXI-BACK-LEFT1')->value('id'))
        ->and(Transaction::query()->whereIn('type', [Transaction::TYPE_SELL, Transaction::TYPE_RETURN])->count())->toBe(0);

    flexiBackVerify($this, 'LEFT1')->assertSessionHas('error');
    expect(flexiBackMoves('LEFT1'))->toBe(1);
    $this->get(route('omnichannel.returns.index', ['order_ref' => 'LEFT1']))
        ->assertOk()
        ->assertSee('MOVE balik FLEXI #'.$order->posted_return_transaction_id)
        ->assertDontSee('omnichannel-returns-verify-'.$order->id, false);
})->with(['shipped', 'awb_scanned_at', 'ready_to_ship_cleared_at']);

it('treats a shipped flexi order in TO_RETURN as a return without a sale', function () {
    flexiBackPush($this, 'RET1', 'READY_TO_SHIP');
    flexiBackMinta('RET1');
    flexiBackPush($this, 'RET1', 'SHIPPED');
    flexiBackPush($this, 'RET1', 'TO_RETURN');
    expect(flexiBackQty($this))->toBe([8.0, 2.0]);

    flexiBackVerify($this, 'RET1')->assertSessionHas('success');
    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and(Transaction::query()->whereIn('type', [Transaction::TYPE_SELL, Transaction::TYPE_RETURN])->count())->toBe(0);

    // Its units are gone from the FLEXI gudang: another order's units there must not be sold for it.
    flexiBackPush($this, 'RET2', 'READY_TO_SHIP');
    flexiBackMinta('RET2');
    $order = flexiBackPush($this, 'RET1', 'COMPLETED');
    $this->artisan('omnichannel:post-shipped-orders');
    expect(app(OmnichannelPostSellEligibility::class)->rejectReason($order))->toBe(OmnichannelPostSellEligibility::REJECT_FLEXI_MOVED_BACK)
        ->and(flexiBackQty($this))->toBe([8.0, 2.0])
        ->and(Transaction::query()->where('type', Transaction::TYPE_SELL)->count())->toBe(0);
});

it('leaves a partial return on the normal return route', function () {
    flexiBackPush($this, 'PART1', 'READY_TO_SHIP');
    flexiBackMinta('PART1');
    flexiBackPush($this, 'PART1', 'SHIPPED');
    $this->lines['PART1'] = [[
        'item_id' => 1, 'model_id' => 2, 'model_sku' => 'SKU-BACK-A', 'model_quantity_purchased' => 2,
        'returned_qty' => 1, 'model_discounted_price' => 22.90, 'product_location_id' => 'IDZ',
    ]];
    $order = flexiBackPush($this, 'PART1', 'TO_RETURN');

    expect(app(ShopeeFlexiStagingMoveBack::class)->canBringBackOnVerify($order))->toBeFalse()
        ->and(app(ShopeeFlexiStagingMoveBack::class)->onReturnVerified($order))->toBeNull()
        ->and(flexiBackQty($this))->toBe([8.0, 2.0]);
});

it('keeps lines that ops excluded on the returns page in the flexi gudang', function () {
    $line = fn (int $item, int $model, string $sku, int $qty): array => [
        'item_id' => $item, 'model_id' => $model, 'model_sku' => $sku, 'model_quantity_purchased' => $qty,
        'model_discounted_price' => 10, 'product_location_id' => 'IDZ',
    ];
    $this->lines['EXCL1'] = [$line(1, 2, 'SKU-BACK-A', 2), $line(3, 4, 'SKU-BACK-B', 1)];
    flexiBackPush($this, 'EXCL1', 'READY_TO_SHIP');
    flexiBackMinta('EXCL1');
    flexiBackPush($this, 'EXCL1', 'SHIPPED');
    $order = flexiBackPush($this, 'EXCL1', 'CANCELLED');
    expect(flexiBackQty($this, $this->itemB))->toBe([9.0, 1.0]);

    $order->forceFill(['return_excluded_line_keys' => ['shopee:3:4']])->save();
    flexiBackVerify($this, 'EXCL1')->assertSessionHas('success');

    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and(flexiBackQty($this, $this->itemB))->toBe([9.0, 1.0]);
});

it('syncs TikTok and Tokopedia with the new number and never Shopee', function (string $master, string $afterMove, array $expected) {
    foreach ([['shopee', '9999', ''], ['shopee', '100', ''], ['tiktok', 'tt', 'TIKTOK_SHOP'], ['tiktok', 'tp', 'TOKOPEDIA']] as $i => [$channel, $shop, $platform]) {
        MarketplaceWarehouseSync::query()->create([
            'warehouse_id' => $this->pickup->id, 'channel' => $channel, 'shop_ref' => $shop, 'shop_cipher' => 'c',
            'platform_location_id' => $channel === 'shopee' ? 'IDZ' : '', 'platform_warehouse_id' => 'w'.$i, 'commerce_platform' => $platform,
        ]);
    }
    $sent = [];
    $this->mock(TikTokListingStockWriter::class)->shouldReceive('pushSellable')
        ->andReturnUsing(function ($item, $shop, $cipher, $warehouse, $qty) use (&$sent): array {
            $sent[] = $shop.':'.$qty;

            return ['ok' => true, 'skipped' => false, 'http_status' => 200, 'snippet' => null, 'error' => null];
        });

    flexiBackPush($this, 'SYNC1', 'READY_TO_SHIP');
    flexiBackMinta('SYNC1');
    $settings = app(OmnichannelSettingStore::class);
    $settings->set(OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC, $master);
    $settings->set(OmnichannelSettingStore::KEY_FLEXI_STAGING_MOVE_SYNC_TIKTOK, $afterMove);
    $sent = [];
    $this->mock(ShopeeListingStockWriter::class)->shouldNotReceive('pushLocationStock');

    flexiBackPush($this, 'SYNC1', 'CANCELLED');

    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and($sent)->toBe($expected)
        ->and(MarketplaceListingStockPush::query()->where('trigger', 'flexi_staging_move_back')->count())->toBe(count($expected))
        ->and(MarketplaceListingStockPush::query()->where('channel', 'shopee')->count())->toBe(0);
})->with([
    'cross-channel sync on' => ['1', '0', ['tt:10', 'tp:10']],
    'TikTok after MOVE on' => ['0', '1', ['tt:10', 'tp:10']],
    'both on' => ['1', '1', ['tt:10', 'tp:10']],
    'both off' => ['0', '0', []],
]);

it('moves nothing when the flexi gudang no longer has the units, and says so on Verify', function () {
    flexiBackPush($this, 'SHORT1', 'READY_TO_SHIP');
    flexiBackMinta('SHORT1');
    WarehouseItem::query()->where('warehouse_id', $this->flexi->id)->update(['quantity' => 1]);

    flexiBackPush($this, 'SHORT1', 'CANCELLED');
    expect(flexiBackQty($this))->toBe([8.0, 1.0]);

    flexiBackVerify($this, 'SHORT1')->assertSessionHas('warning', fn (string $m): bool => str_contains($m, 'Stok gudang FLEXI tidak cukup') && str_contains($m, 'SKU-BACK-A'));
    expect(flexiBackQty($this))->toBe([8.0, 1.0])
        ->and((int) flexiBackOrder('SHORT1')->posted_return_transaction_id)->toBe(0);
});

it('does not move units back once the order has a sale', function () {
    flexiBackPush($this, 'SOLD1', 'READY_TO_SHIP');
    flexiBackMinta('SOLD1');
    Transaction::factory()->create(['type' => Transaction::TYPE_SELL, 'invoice' => 'SPMY-SOLD1', 'total' => -100000]);

    flexiBackPush($this, 'SOLD1', 'CANCELLED');

    expect(flexiBackMoves('SOLD1'))->toBe(0)
        ->and(app(ShopeeFlexiStagingMoveBack::class)->canBringBackOnVerify(flexiBackOrder('SOLD1')))->toBeFalse();
});

it('lists stuck orders first and only moves back the ones that never left', function () {
    foreach (['STUCK1', 'STUCK2', 'ACTIVE1'] as $sn) {
        flexiBackPush($this, $sn, 'READY_TO_SHIP');
        flexiBackMinta($sn);
    }
    // Orders cancelled before this fix existed: status changed, nothing moved back.
    MarketplaceChannelOrder::query()->where('order_ref', 'STUCK1')->update(['order_status' => 'CANCELLED']);
    MarketplaceChannelOrder::query()->where('order_ref', 'STUCK2')->update(['order_status' => 'CANCELLED', 'awb_scanned_at' => now()]);
    expect(flexiBackQty($this))->toBe([4.0, 6.0]);

    $this->artisan('omnichannel:flexi-move-back-cancelled')
        ->expectsOutputToContain('DRY RUN — akan dikembalikan: 1 · sudah keluar gudang: 1')
        ->assertSuccessful();
    expect(flexiBackQty($this))->toBe([4.0, 6.0]);

    $this->artisan('omnichannel:flexi-move-back-cancelled', ['--execute' => true])
        ->expectsOutputToContain('EXECUTE — dikembalikan: 1 · sudah keluar gudang: 1')
        ->assertSuccessful();
    expect(flexiBackQty($this))->toBe([6.0, 4.0])
        ->and(flexiBackMoves('STUCK1'))->toBe(1)
        ->and(flexiBackMoves('STUCK2') + flexiBackMoves('ACTIVE1'))->toBe(0);

    $this->artisan('omnichannel:flexi-move-back-cancelled', ['--execute' => true])
        ->expectsOutputToContain('EXECUTE — dikembalikan: 0 · sudah keluar gudang: 1')
        ->assertSuccessful();
    expect(flexiBackQty($this))->toBe([6.0, 4.0]);
});

/** A MOVE out of the FLEXI gudang typed in by staff, with the same FLEXI-STG number (production, 23 December 2026). */
function flexiBackByHand($test, string $sn, float $units, ?Addrbook $from = null, ?Addrbook $to = null): void
{
    $from ??= $test->flexi;
    $to ??= $test->pickup;
    $move = Transaction::factory()->create([
        'type' => Transaction::TYPE_MOVE, 'invoice' => 'FLEXI-STG-'.$sn, 'sender_id' => $from->id, 'receiver_id' => $to->id,
    ]);
    TransactionDetail::query()->create([
        'transaction_id' => $move->id, 'date' => $move->date, 'transaction_type' => Transaction::TYPE_MOVE,
        'sender_id' => $from->id, 'receiver_id' => $to->id, 'item_id' => $test->item->id,
        'quantity' => $units, 'price' => 50000, 'discount' => 0, 'total' => $units * 50000,
    ]);
    foreach ([[$from, -$units], [$to, $units]] as [$warehouse, $change]) {
        WarehouseItem::query()->where('warehouse_id', $warehouse->id)->where('item_id', $test->item->id)->increment('quantity', $change);
    }
}

it('leaves an order alone whose units staff already moved back by hand', function () {
    foreach (['HAND1', 'OTHER1'] as $sn) {
        flexiBackPush($this, $sn, 'READY_TO_SHIP');
        flexiBackMinta($sn);
    }
    MarketplaceChannelOrder::query()->where('order_ref', 'HAND1')->update(['order_status' => 'CANCELLED']);
    flexiBackByHand($this, 'HAND1', 2);
    expect(flexiBackQty($this))->toBe([8.0, 2.0]);

    // The 2 units left in the FLEXI gudang belong to OTHER1.
    $this->artisan('omnichannel:flexi-move-back-cancelled', ['--execute' => true])
        ->expectsOutputToContain('EXECUTE — dikembalikan: 0 · sudah keluar gudang: 0 · gagal / stok kurang: 0')
        ->assertSuccessful();
    flexiBackVerify($this, 'HAND1');

    expect(flexiBackQty($this))->toBe([8.0, 2.0])
        ->and(flexiBackMoves('HAND1'))->toBe(0)
        ->and(app(ShopeeFlexiStagingMoveBack::class)->canBringBackOnVerify(flexiBackOrder('HAND1')))->toBeFalse();
});

it('does not move units back again when the cancel push comes after a move back by hand', function () {
    foreach (['HAND2', 'OTHER2'] as $sn) {
        flexiBackPush($this, $sn, 'READY_TO_SHIP');
        flexiBackMinta($sn);
    }
    flexiBackByHand($this, 'HAND2', 2);

    flexiBackPush($this, 'HAND2', 'CANCELLED');

    expect(flexiBackQty($this))->toBe([8.0, 2.0])
        ->and(flexiBackMoves('HAND2'))->toBe(0);
});

it('moves back only the units that staff left in the flexi gudang', function () {
    flexiBackPush($this, 'HAND3', 'READY_TO_SHIP');
    flexiBackMinta('HAND3');
    flexiBackByHand($this, 'HAND3', 1);
    expect(flexiBackQty($this))->toBe([9.0, 1.0]);

    flexiBackPush($this, 'HAND3', 'CANCELLED');

    $back = Transaction::query()->where('invoice', 'FLEXI-BACK-HAND3')->sole();
    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and((float) TransactionDetail::query()->where('transaction_id', $back->id)->sole()->quantity)->toBe(1.0);
});

it('still moves units back when staff moved them out and in again by hand', function () {
    flexiBackPush($this, 'HAND4', 'READY_TO_SHIP');
    flexiBackMinta('HAND4');
    flexiBackByHand($this, 'HAND4', 2);
    flexiBackByHand($this, 'HAND4', 2, $this->pickup, $this->flexi);
    expect(flexiBackQty($this))->toBe([8.0, 2.0]);

    flexiBackPush($this, 'HAND4', 'CANCELLED');

    expect(flexiBackQty($this))->toBe([10.0, 0.0])
        ->and(flexiBackMoves('HAND4'))->toBe(1);
});
