<?php

use App\Jobs\EnrichMarketplaceChannelOrderJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\TiktokShopSync;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceUnpaidOrderRecheck;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderReservationBackfillService;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeePushWebhookOnOrderApplicator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeePushSignatureVerifier;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use App\Services\TikTokShop\TikTokShopWebhookSignatureVerifier;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;

/**
 * ari, 2027-01-01: "i think we need to reserve those unpaid orders". An order that waits for payment takes
 * its units out of quantity on arrival, like a paid one, and gives them back when the payment expires.
 */
const UNPAID_SHOP = 76610113;
const UNPAID_ITEM_ID = 66010001;
const UNPAID_MODEL_ID = 66010002;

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
            'shop_id' => UNPAID_SHOP,
            'access_token' => 'access-main',
            'refresh_token' => 'refresh-main',
            'expires_at' => now()->addHours(2)->toIso8601String(),
        ]],
    );

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::create([
        'warehouse_id' => $this->warehouse->id,
        'shop_id' => UNPAID_SHOP,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 0,
        'shopee_warehouse_name' => 'Pusat',
    ]);
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => (string) UNPAID_SHOP,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Pusat',
        'warehouse_id' => $this->warehouse->id,
    ]);
    $this->item = Item::factory()->create([
        'code' => 'UNPAID-SKU',
        'shopee_item_id' => UNPAID_ITEM_ID,
        'shopee_model_id' => UNPAID_MODEL_ID,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $this->warehouse->id,
        'item_id' => $this->item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);
});

/** @return list<array<string, mixed>> */
function unpaidItemList(int $qty = 1): array
{
    return [[
        'model_sku' => 'UNPAID-SKU',
        'item_id' => UNPAID_ITEM_ID,
        'model_id' => UNPAID_MODEL_ID,
        'model_quantity_purchased' => $qty,
        'product_location_id' => ['IDZ'],
    ]];
}

/** A Shopee order push. The real one carries no item list; pass $withItems false for that shape. */
function unpaidShopeePush(string $orderSn, string $status, bool $withItems = true, int $qty = 1): void
{
    static $tick = 1700000000;
    $tick++;

    $data = ['ordersn' => $orderSn, 'status' => $status, 'update_time' => $tick];
    if ($withItems) {
        $data['item_list'] = unpaidItemList($qty);
    }
    $body = json_encode([
        'data' => $data,
        'shop_id' => UNPAID_SHOP,
        'code' => 3,
        'timestamp' => $tick,
    ], JSON_THROW_ON_ERROR);

    test()->call('POST', route('shopee.push'), [], [], [], [
        'HTTP_AUTHORIZATION' => app(ShopeePushSignatureVerifier::class)->sign(url(route('shopee.push', [], false)), $body),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();
}

/** Shopee's get_order_detail answers with whatever status the test sets in $remoteStatus. */
function unpaidFakeShopeeDetail(string &$remoteStatus, string $orderSn): void
{
    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => function () use (&$remoteStatus, $orderSn) {
            return Http::response(['error' => '', 'message' => '', 'response' => ['order_list' => [[
                'order_sn' => $orderSn,
                'order_status' => $remoteStatus,
                'shipping_carrier' => 'Hemat Kargo',
                'item_list' => unpaidItemList(),
            ]]]]);
        },
    ]);
}

/** @return array{0: float, 1: float, 2: int} quantity, on_order, reservation rows */
function unpaidStock(): array
{
    $row = WarehouseItem::query()
        ->where('warehouse_id', test()->warehouse->id)
        ->where('item_id', test()->item->id)
        ->first();

    return [(float) $row->quantity, (float) $row->on_order, MarketplaceOnOrderReservation::count()];
}

function unpaidOrder(string $orderSn): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->firstOrFail();
}

it('reserves an unpaid shopee order on arrival and not a second time when it is paid', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    unpaidShopeePush('UNPAID-PAYS', 'UNPAID');

    expect(unpaidStock())->toBe([9.0, 1.0, 1])
        ->and(unpaidOrder('UNPAID-PAYS')->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::UNPAID);

    unpaidShopeePush('UNPAID-PAYS', 'READY_TO_SHIP');

    expect(unpaidStock())->toBe([9.0, 1.0, 1])
        ->and(unpaidOrder('UNPAID-PAYS')->order_status)->toBe('READY_TO_SHIP');
});

it('gives the units back when the payment expires', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);

    unpaidShopeePush('UNPAID-EXPIRES', 'UNPAID', qty: 2);
    expect(unpaidStock())->toBe([8.0, 2.0, 1]);

    unpaidShopeePush('UNPAID-EXPIRES', 'CANCELLED', qty: 2);

    expect(unpaidStock())->toBe([10.0, 0.0, 0])
        ->and(unpaidOrder('UNPAID-EXPIRES')->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED);
});

it('reserves from the order detail when the push has no item list, as Shopee sends it', function () {
    $remoteStatus = 'UNPAID';
    unpaidFakeShopeeDetail($remoteStatus, 'UNPAID-REAL');

    unpaidShopeePush('UNPAID-REAL', 'UNPAID', withItems: false);
    expect(unpaidStock())->toBe([9.0, 1.0, 1]);

    // Before this rule the order held nothing here: the paid push has no items and the detail is not read again.
    $remoteStatus = 'READY_TO_SHIP';
    unpaidShopeePush('UNPAID-REAL', 'READY_TO_SHIP', withItems: false);
    expect(unpaidStock())->toBe([9.0, 1.0, 1]);

    $remoteStatus = 'CANCELLED';
    unpaidShopeePush('UNPAID-REAL', 'CANCELLED', withItems: false);
    expect(unpaidStock())->toBe([10.0, 0.0, 0]);
});

it('lets the first buyer keep the last unit', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);
    WarehouseItem::query()->where('item_id', $this->item->id)->update(['quantity' => 1]);

    unpaidShopeePush('LAST-UNPAID', 'UNPAID');
    unpaidShopeePush('LAST-SECOND', 'READY_TO_SHIP');
    unpaidShopeePush('LAST-UNPAID', 'READY_TO_SHIP');

    $moved = MarketplaceOnOrderReservation::query()->pluck('qty_moved', 'order_ref')->map(fn ($v) => (float) $v)->all();

    expect($moved)->toBe(['LAST-UNPAID' => 1.0, 'LAST-SECOND' => 0.0])
        ->and(unpaidOrder('LAST-UNPAID')->fresh()->error_status)->toBeNull()
        ->and(unpaidOrder('LAST-SECOND')->fresh()->error_message)->toBe('Stok kurang: UNPAID-SKU (pesan 1, tersedia 0)');
});

it('still reserves nothing for an unpaid order of a FLEXI export shop', function () {
    Bus::fake([EnrichMarketplaceChannelOrderJob::class]);
    ShopeeFlexiShop::query()->create(['shop_id' => UNPAID_SHOP, 'invoice_prefix' => 'SPMY', 'direct_order_ingest' => true]);

    unpaidShopeePush('FLEXI-UNPAID', 'UNPAID');

    expect(unpaidStock())->toBe([10.0, 0.0, 0]);
});

it('sets the other shops to the new number when an unpaid order reserves, not the shop it came from', function () {
    app(OmnichannelSettingStore::class)->set(OmnichannelSettingStore::KEY_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC, '1');
    MarketplaceWarehouseSync::query()->create([
        'warehouse_id' => $this->warehouse->id,
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'peer-tiktok',
        'shop_cipher' => 'cipher',
        'platform_warehouse_id' => 'w1',
    ]);

    $pushedTo = [];
    $pusher = Mockery::mock(MarketplaceListingStockPusher::class);
    $pusher->shouldReceive('pushOnOrderCrossChannelTarget')
        ->andReturnUsing(function ($item, array $target) use (&$pushedTo) {
            $pushedTo[] = $target['channel'].':'.$target['shop_ref'];

            return ['pushed' => 1, 'skipped' => 0, 'errors' => []];
        });
    app()->instance(MarketplaceListingStockPusher::class, $pusher);

    app(ShopeePushWebhookOnOrderApplicator::class)->applyFromShopeeContext(
        UNPAID_SHOP,
        'UNPAID-SYNC',
        'UNPAID',
        ['item_list' => unpaidItemList()],
        null,
        $this->warehouse->id,
    );

    expect($pushedTo)->toBe(['tiktok:peer-tiktok'])
        ->and(unpaidStock())->toBe([9.0, 1.0, 1]);
});

it('reserves a tiktok order that waits for payment and frees it on cancel', function (string $waitingStatus) {
    config([
        'tiktok_shop.app_key' => 'abcdef',
        'tiktok_shop.app_secret' => '123',
        'tiktok_shop.webhook.enabled' => true,
        'tiktok_shop.webhook.verify_signature' => true,
        'tiktok_shop.webhook.store_inbox' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
        'marketplace.webhook.unified_storage' => false,
    ]);
    TiktokShopSync::create([
        'shop_ref' => '7495540735365777507',
        'shop_cipher' => '',
        'shop_name' => 'Test',
        'warehouse_id' => $this->warehouse->id,
    ]);
    $this->item->update(['tiktok_shop_product_id' => 'PROD-UNPAID', 'tiktok_shop_sku_id' => 'SKU-UNPAID']);
    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('getOrderDetail');
    });

    $send = function (string $status, string $notificationId): void {
        $body = json_encode([
            'type' => 1,
            'tts_notification_id' => $notificationId,
            'shop_id' => '7495540735365777507',
            'timestamp' => 1718305585,
            'data' => [
                'order_id' => 'TT-WAITS',
                'order_status' => $status,
                'update_time' => 1718305585,
                'line_items' => [['product_id' => 'PROD-UNPAID', 'sku_id' => 'SKU-UNPAID', 'quantity' => 2]],
            ],
        ], JSON_THROW_ON_ERROR);

        test()->call('POST', route('tiktok-shop.webhook'), [], [], [], [
            'HTTP_AUTHORIZATION' => app(TikTokShopWebhookSignatureVerifier::class)->sign($body),
            'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();
    };

    $send($waitingStatus, 'tt-waits-1');
    expect(unpaidStock())->toBe([8.0, 2.0, 1]);

    $send('CANCELLED', 'tt-waits-2');
    expect(unpaidStock())->toBe([10.0, 0.0, 0]);
})->with(['UNPAID', 'ON_HOLD']);

it('reserves an order that was already unpaid before this rule with the backfill', function () {
    MarketplaceOrderShadow::create([
        'channel' => 'shopee',
        'shop_id' => UNPAID_SHOP,
        'external_order_sn' => 'OLD-UNPAID',
        'channel_status' => 'UNPAID',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => ['lines' => [[
            'sku' => 'UNPAID-SKU', 'qty' => 1, 'amount' => 50000,
            'shopee_item_id' => UNPAID_ITEM_ID, 'shopee_model_id' => UNPAID_MODEL_ID,
        ]]],
        'last_event_at' => now(),
    ]);
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'shop_ref' => (string) UNPAID_SHOP,
        'order_ref' => 'OLD-UNPAID',
        'order_status' => 'UNPAID',
        'aria_warehouse_id' => $this->warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);
    expect(unpaidStock())->toBe([10.0, 0.0, 0]);

    $stats = app(OmnichannelOnOrderReservationBackfillService::class)->backfill(execute: true);

    expect($stats['orders_with_lines'])->toBe(1)
        ->and(unpaidStock())->toBe([9.0, 1.0, 1]);
});

describe('unpaid order that went quiet (missed push)', function () {
    beforeEach(function () {
        Bus::fake([EnrichMarketplaceChannelOrderJob::class]);
        unpaidShopeePush('QUIET', 'UNPAID');
        unpaidOrder('QUIET')->forceFill([
            'last_event_at' => now()->subHours(25),
            'aria_warehouse_id' => $this->warehouse->id,
        ])->saveQuietly();
        expect(unpaidStock())->toBe([9.0, 1.0, 1]);
    });

    it('gives the units back when the marketplace cancelled it', function () {
        $remoteStatus = 'CANCELLED';
        unpaidFakeShopeeDetail($remoteStatus, 'QUIET');

        $this->artisan('app:reconcile-omnichannel-buyer-cancel')
            ->expectsOutputToContain('Belum dibayar shopee / QUIET: batal di marketplace, stok dikembalikan')
            ->assertSuccessful();

        expect(unpaidStock())->toBe([10.0, 0.0, 0])
            ->and(unpaidOrder('QUIET')->order_status)->toBe('CANCELLED')
            ->and(unpaidOrder('QUIET')->workflow_status)->toBe(MarketplaceChannelOrderWorkflowStatus::CANCELLED);
    });

    it('moves the order on and keeps its units when it was paid', function () {
        $remoteStatus = 'READY_TO_SHIP';
        unpaidFakeShopeeDetail($remoteStatus, 'QUIET');

        $stats = app(MarketplaceUnpaidOrderRecheck::class)->recheck(40);

        expect($stats['paid'])->toBe(1)
            ->and(unpaidOrder('QUIET')->order_status)->toBe('READY_TO_SHIP')
            ->and(unpaidStock())->toBe([9.0, 1.0, 1]);
    });

    it('reserves a paid order that held nothing yet', function () {
        MarketplaceOnOrderReservation::query()->get()->each->delete();
        expect(MarketplaceOnOrderReservation::count())->toBe(0);
        $remoteStatus = 'READY_TO_SHIP';
        unpaidFakeShopeeDetail($remoteStatus, 'QUIET');

        app(MarketplaceUnpaidOrderRecheck::class)->recheck(40);

        expect(unpaidStock())->toBe([9.0, 1.0, 1]);
    });

    it('leaves an order that is still unpaid and does not ask again right away', function () {
        $remoteStatus = 'UNPAID';
        unpaidFakeShopeeDetail($remoteStatus, 'QUIET');
        $recheck = app(MarketplaceUnpaidOrderRecheck::class);

        expect($recheck->recheck(40)['still_unpaid'])->toBe(1)
            ->and($recheck->recheck(40)['checked'])->toBe(0)
            ->and(unpaidStock())->toBe([9.0, 1.0, 1]);
        Http::assertSentCount(1);

        Cache::flush();
        expect($recheck->recheck(40)['checked'])->toBe(1);
    });

    it('also asks about an order that has been quiet for more than 30 days, after the recent ones and once a day', function () {
        $order = unpaidOrder('QUIET');
        $order->forceFill(['last_event_at' => now()->subDays(37)])->saveQuietly();
        $recent = $order->replicate()->fill(['order_ref' => 'RECENT', 'last_event_at' => now()->subHours(30)]);
        $recent->saveQuietly();
        $remoteStatus = 'UNPAID';
        unpaidFakeShopeeDetail($remoteStatus, 'QUIET');
        $recheck = app(MarketplaceUnpaidOrderRecheck::class);

        expect($recheck->recheck(1)['lines'][0])->toContain('RECENT')
            ->and($recheck->recheck(1)['lines'][0])->toContain('QUIET');

        $recent->delete();
        $this->travel(3)->hours();
        expect($recheck->recheck(40)['checked'])->toBe(0);

        $this->travelBack();
        Cache::flush();
        $remoteStatus = 'CANCELLED';
        expect($recheck->recheck(40)['cancelled'])->toBe(1)
            ->and(unpaidStock())->toBe([10.0, 0.0, 0])
            ->and(unpaidOrder('QUIET')->order_status)->toBe('CANCELLED');
    });

    it('does not ask about an order that is still inside its payment time, or with --skip-unpaid', function () {
        Http::fake();
        unpaidOrder('QUIET')->forceFill(['last_event_at' => now()->subHours(3)])->saveQuietly();

        expect(app(MarketplaceUnpaidOrderRecheck::class)->recheck(40)['checked'])->toBe(0);

        unpaidOrder('QUIET')->forceFill(['last_event_at' => now()->subHours(25)])->saveQuietly();
        $this->artisan('app:reconcile-omnichannel-buyer-cancel --skip-unpaid')->assertSuccessful();

        Http::assertNothingSent();
        expect(unpaidStock())->toBe([9.0, 1.0, 1]);
    });
});
