<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceMissedPushGap;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\ScheduledTask;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\TiktokShopSync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceMissedPushReconcileService;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use App\Services\TikTokShop\TikTokShopWebhookSignatureVerifier;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
 * The daily comparison of Aria's orders with the marketplace's own order list (ari, 2027-01-02: "build
 * the daily check for missed tiktok/tokopedia/shopee orders"). Shopee existed; TikTok Shop and Tokopedia
 * are new. A missing order must come in like a pushed one: reserve once, never for a finished order.
 */

/** TikTok's Get Order List and Get Order Detail, answered from the orders the test sets. */
class MissedOrderFakeTikTokApi extends TikTokShopOpenApiService
{
    /** @var array<string, array<string, mixed>> order id => order as TikTok returns it */
    public array $orders = [];

    /** @var list<array{shop_cipher: string, filters: array<string, mixed>, page_size: int, page_token: ?string}> */
    public array $searchCalls = [];

    public int $detailCalls = 0;

    public bool $searchFails = false;

    public function add(string $id, string $status, string $platform = 'TIKTOK_SHOP', ?int $createdAt = null): void
    {
        $lines = [];
        for ($i = 0; $i < 2; $i++) {
            $lines[] = ['id' => $id.'-'.$i, 'product_id' => 'P-A', 'sku_id' => 'S-A', 'seller_sku' => 'SKU-A', 'sale_price' => '50000'];
        }

        $this->orders[$id] = [
            'id' => $id,
            'status' => $status,
            'commerce_platform' => $platform,
            'shipping_provider' => 'J&T Express',
            'create_time' => $createdAt ?? now()->subHours(3)->timestamp,
            'update_time' => now()->subHours(2)->timestamp,
            'line_items' => $lines,
        ];
    }

    public function searchOrders(string $shopCipher, array $filters, int $pageSize = 50, ?string $pageToken = null): ?array
    {
        $this->searchCalls[] = ['shop_cipher' => $shopCipher, 'filters' => $filters, 'page_size' => $pageSize, 'page_token' => $pageToken];

        if ($this->searchFails) {
            return null;
        }

        $rows = array_values(array_filter(
            $this->orders,
            fn (array $order): bool => $order['create_time'] >= $filters['create_time_ge']
                && $order['create_time'] < $filters['create_time_lt'],
        ));
        $offset = (int) ($pageToken ?? 0);

        return ['code' => 0, 'data' => [
            'orders' => array_slice($rows, $offset, $pageSize),
            'next_page_token' => $offset + $pageSize < count($rows) ? (string) ($offset + $pageSize) : '',
            'total_count' => count($rows),
        ]];
    }

    public function getOrderDetail(
        string $orderId,
        ?string $shopCipher = null,
        ?string $shopRef = null,
        ?int $ariaWarehouseId = null,
    ): ?array {
        $this->detailCalls++;

        return ['code' => 0, 'data' => ['orders' => isset($this->orders[$orderId]) ? [$this->orders[$orderId]] : []]];
    }

    public function resolveShopCipherForOrderDetail(?string $shopCipher, ?string $shopRef, ?int $ariaWarehouseId = null): ?string
    {
        return 'CIPHER';
    }

    public function liveCredentialsReady(?string $shopCipher = null, ?string $shopRef = null): bool
    {
        return true;
    }

    public function isMock(): bool
    {
        return false;
    }
}

beforeEach(function () {
    config([
        'tiktok_shop.app_key' => 'abcdef',
        'tiktok_shop.app_secret' => '123',
        'tiktok_shop.access_token' => 'seller-token',
        'tiktok_shop.webhook.enabled' => true,
        'tiktok_shop.webhook.verify_signature' => true,
        'tiktok_shop.webhook.store_inbox' => true,
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.enrich_commerce_platform' => true,
        'marketplace.webhook.unified_storage' => true,
        'marketplace.on_order.enabled' => true,
        'services.shopee_push.shadow_enabled' => false,
        'services.shopee_push.precreate_jubelio_queue' => false,
    ]);

    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $this->customer = Addrbook::factory()->customer()->create();
    TiktokShopSync::create([
        'shop_ref' => '9001',
        'shop_cipher' => 'CIPHER',
        'shop_name' => 'Test',
        'warehouse_id' => $this->warehouse->id,
    ]);
    seedNativeShopCustomerMapping(MarketplaceWarehouseSync::CHANNEL_TIKTOK, '9001', (int) $this->warehouse->id, (int) $this->customer->id);

    $this->a = Item::factory()->create(['code' => 'SKU-A', 'tiktok_shop_product_id' => 'P-A', 'tiktok_shop_sku_id' => 'S-A']);
    WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $this->a->id, 'quantity' => 10, 'on_order' => 0]);

    $this->api = new MissedOrderFakeTikTokApi(app(TikTokShopOAuthService::class));
    app()->instance(TikTokShopOpenApiService::class, $this->api);
});

/** The real order-status webhook, for an order Aria did receive. */
function moTikTokPush(string $orderId, string $status): void
{
    $body = json_encode([
        'type' => 1,
        'tts_notification_id' => uniqid('n', true),
        'shop_id' => '9001',
        'timestamp' => now()->timestamp,
        'data' => ['order_id' => $orderId, 'order_status' => $status, 'update_time' => now()->timestamp],
    ], JSON_THROW_ON_ERROR);

    test()->call('POST', route('tiktok-shop.webhook'), [], [], [], [
        'HTTP_AUTHORIZATION' => app(TikTokShopWebhookSignatureVerifier::class)->sign($body),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertOk();
}

/** "quantity/on_order" of SKU-A in the shop's gudang. */
function moShelf(): string
{
    $row = WarehouseItem::query()
        ->where('warehouse_id', test()->warehouse->id)
        ->where('item_id', test()->a->id)
        ->firstOrFail();

    return sprintf('%s/%s', (float) $row->quantity + 0, (float) $row->on_order + 0);
}

function moOrder(string $orderRef): ?MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('channel', 'tiktok')->where('order_ref', $orderRef)->first();
}

it('brings in an order TikTok has and Aria never received, and reserves its stock once', function (string $platform) {
    $this->api->add('MO-'.$platform, 'AWAITING_SHIPMENT', $platform);

    $this->artisan('marketplace:reconcile-missed-orders')
        ->expectsOutputToContain('[tiktok] 1 shop, 1 order terlihat, 1 gap, 1 ingest, 0 lewati')
        ->expectsOutputToContain('MO-'.$platform.'  shop 9001  AWAITING_SHIPMENT  → diambil ke Aria')
        ->assertSuccessful();

    $order = moOrder('MO-'.$platform);
    expect($order)->not->toBeNull()
        ->and($order->order_status)->toBe('AWAITING_SHIPMENT')
        ->and($order->commerce_platform)->toBe($platform)
        ->and((int) $order->aria_warehouse_id)->toBe((int) $this->warehouse->id)
        ->and(moShelf())->toBe('8/2')
        ->and(MarketplaceMissedPushGap::query()->where('order_ref', $order->order_ref)->whereNotNull('ingested_at')->count())->toBe(1);

    // The next day's run sees the same order in TikTok's list again.
    $detailCalls = $this->api->detailCalls;
    $this->artisan('marketplace:reconcile-missed-orders')
        ->expectsOutputToContain('[tiktok] 1 shop, 1 order terlihat, 0 gap, 0 ingest, 1 lewati')
        ->assertSuccessful();

    expect($this->api->detailCalls)->toBe($detailCalls)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', $order->order_ref)->count())->toBe(1)
        ->and(moShelf())->toBe('8/2');
})->with(['TIKTOK_SHOP', 'TOKOPEDIA']);

it('leaves an order alone that Aria received by webhook', function () {
    $this->api->add('MO-KNOWN', 'AWAITING_SHIPMENT');
    moTikTokPush('MO-KNOWN', 'AWAITING_SHIPMENT');
    expect(moShelf())->toBe('8/2');
    $detailCalls = $this->api->detailCalls;
    $lastEventAt = moOrder('MO-KNOWN')->last_event_at;

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('1 order terlihat, 0 gap, 0 ingest, 1 lewati')
        ->assertSuccessful();

    expect($this->api->detailCalls)->toBe($detailCalls)
        ->and(moOrder('MO-KNOWN')->last_event_at->equalTo($lastEventAt))->toBeTrue()
        ->and(MarketplaceMissedPushGap::query()->count())->toBe(0)
        ->and(moShelf())->toBe('8/2');
});

it('reserves a missed order that has not left the warehouse yet', function (string $status) {
    $this->api->add('MO-OPEN', $status);

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')->assertSuccessful();

    expect(moOrder('MO-OPEN')?->order_status)->toBe($status)
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', 'MO-OPEN')->count())->toBe(1)
        ->and(moShelf())->toBe('8/2');
})->with(['UNPAID', 'ON_HOLD', 'AWAITING_COLLECTION']);

it('brings in a missed order that already left the warehouse without reserving for it', function (string $status) {
    $this->api->add('MO-GONE', $status);

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('1 gap, 1 ingest')
        ->assertSuccessful();

    // It left the warehouse, so its SELL is owed: no error, and the next cron run posts it (ari, 2027-01-02).
    expect(moOrder('MO-GONE')?->order_status)->toBe($status)
        ->and(moOrder('MO-GONE')->error_status)->toBeNull()
        ->and((bool) moOrder('MO-GONE')->post_sell_kpi_eligible)->toBeTrue()
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', 'MO-GONE')->count())->toBe(0)
        ->and(moShelf())->toBe('10/0')
        // Bringing it in asks TikTok three times (the order, its gudang, its lines), not once per save.
        ->and($this->api->detailCalls)->toBeLessThanOrEqual(3);
})->with(['PARTIALLY_SHIPPING', 'IN_TRANSIT', 'DELIVERED', 'COMPLETED']);

it('does not bring in an order that is already cancelled', function () {
    $this->api->add('MO-CANCELLED', 'CANCELLED');

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('1 order terlihat, 0 gap, 0 ingest, 0 lewati, 1 batal tidak diambil')
        ->assertSuccessful();

    expect(moOrder('MO-CANCELLED'))->toBeNull()
        ->and($this->api->detailCalls)->toBe(0)
        ->and(MarketplaceMissedPushGap::query()->count())->toBe(0)
        ->and(moShelf())->toBe('10/0');
});

it('waits for the webhook of an order placed a few minutes ago', function () {
    $this->api->add('MO-FRESH', 'AWAITING_SHIPMENT', 'TIKTOK_SHOP', now()->subMinutes(5)->timestamp);
    $this->api->add('MO-OLD', 'AWAITING_SHIPMENT', 'TIKTOK_SHOP', now()->subDays(20)->timestamp);

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('0 order terlihat')
        ->assertSuccessful();

    $filters = $this->api->searchCalls[0]['filters'];
    expect(moOrder('MO-FRESH'))->toBeNull()
        ->and(moOrder('MO-OLD'))->toBeNull()
        ->and($filters['create_time_lt'] - $filters['create_time_ge'])->toBe(14 * 86_400 - 30 * 60);

    // By hand the window can be widened, up to the configured maximum.
    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok --days=90')->assertSuccessful();
    expect(moOrder('MO-OLD'))->not->toBeNull()
        ->and($this->api->searchCalls[1]['filters']['create_time_lt'] - $this->api->searchCalls[1]['filters']['create_time_ge'])
        ->toBe(30 * 86_400 - 30 * 60);
});

it('reads every page of the order list', function () {
    config(['marketplace.missed_push_reconcile.tiktok.page_size' => 2]);
    foreach (range(1, 5) as $n) {
        $this->api->add('MO-PAGE-'.$n, 'IN_TRANSIT');
    }
    moTikTokPush('MO-PAGE-2', 'IN_TRANSIT');

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('5 order terlihat, 4 gap, 4 ingest, 1 lewati')
        ->assertSuccessful();

    expect(array_column($this->api->searchCalls, 'page_token'))->toBe([null, '2', '4'])
        ->and(MarketplaceChannelOrder::query()->where('channel', 'tiktok')->count())->toBe(5);
});

it('brings in a limited number of orders per run and leaves the rest for the next run', function () {
    config(['marketplace.missed_push_reconcile.max_ingest_per_run' => 2]);
    foreach (range(1, 5) as $i) {
        $this->api->add('MO-CAP-'.$i, 'DELIVERED');
    }

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('5 order terlihat, 5 gap, 2 ingest, 0 lewati, 3 ditunda ke pengecekan berikutnya')
        ->expectsOutputToContain('MO-CAP-3  shop 9001  DELIVERED  → ditunda (batas per pengecekan)')
        ->assertSuccessful();

    expect(MarketplaceChannelOrder::query()->where('channel', 'tiktok')->count())->toBe(2)
        // Three questions per order brought in (the order, its gudang, its lines), none for the three that wait.
        ->and($this->api->detailCalls)->toBeLessThanOrEqual(6)
        ->and(MarketplaceMissedPushGap::query()->whereNull('ingested_at')->count())->toBe(3)
        ->and(app(MarketplaceMissedPushReconcileService::class)->lastRun()['tiktok']['deferred'])->toBe(3);

    // The next run takes the next two; a run by hand can take more at once.
    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('5 order terlihat, 0 gap, 2 ingest, 2 lewati, 1 ditunda ke pengecekan berikutnya')
        ->assertSuccessful();
    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok --max-ingest=50')
        ->expectsOutputToContain('5 order terlihat, 0 gap, 1 ingest, 4 lewati (')
        ->assertSuccessful();

    expect(MarketplaceChannelOrder::query()->where('channel', 'tiktok')->count())->toBe(5)
        ->and(MarketplaceMissedPushGap::query()->whereNull('ingested_at')->count())->toBe(0);
});

it('only lists the missing orders with --detect-only, and the page can bring one in', function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $admin = User::factory()->create();
    $this->api->add('MO-LIST', 'AWAITING_SHIPMENT', 'TOKOPEDIA');

    $this->artisan('marketplace:reconcile-missed-orders --detect-only')
        ->expectsOutputToContain('MO-LIST  shop 9001  AWAITING_SHIPMENT  → belum ada di Aria')
        ->assertSuccessful();

    $gap = MarketplaceMissedPushGap::query()->where('channel', 'tiktok')->where('order_ref', 'MO-LIST')->firstOrFail();
    expect($gap->ingested_at)->toBeNull()
        ->and($gap->shop_ref)->toBe('9001')
        ->and(moOrder('MO-LIST'))->toBeNull()
        ->and(moShelf())->toBe('10/0');

    $this->actingAs($admin)
        ->get(route('omnichannel.missed-push.index'))
        ->assertOk()
        ->assertSee('MO-LIST', false)
        ->assertSee('data-testid="omnichannel-missed-push-ingest-'.$gap->id.'"', false)
        ->assertSee('data-testid="omnichannel-missed-push-last-run-tiktok"', false)
        ->assertSee('Shop yang dicek', false)
        ->assertSee('hanya daftar, tidak diambil', false);

    $this->actingAs($admin)
        ->post(route('omnichannel.orders.missed-push.ingest', ['gap' => $gap->id]))
        ->assertSessionHas('success');

    expect(moOrder('MO-LIST')?->commerce_platform)->toBe('TOKOPEDIA')
        ->and($gap->fresh()->ingested_at)->not->toBeNull()
        ->and(moShelf())->toBe('8/2');
});

it('reports a marketplace that does not answer, and Cron Manager does not start the daily task again', function () {
    // A daily task is due again once the day changes. Fix the clock at noon, so that the one-minute step
    // below cannot cross midnight (this test failed on a run that started at 23:59 WIB).
    $this->travelTo(now()->setTime(12, 0));

    $this->api->searchFails = true;

    // By hand the failure shows in the exit code.
    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('Shop 9001: Get Order List gagal')
        ->assertFailed();
    expect($this->api->searchCalls)->toHaveCount(1);

    // Cron Manager starts a daily task again every minute until it succeeds. The production task has
    // no options, so it covers Shopee and TikTok.
    $task = ScheduledTask::query()->updateOrCreate(
        ['command' => 'marketplace:reconcile-missed-orders'],
        ['name' => 'Marketplace reconcile missed push orders', 'frequency' => 'daily', 'active' => true, 'description' => 'test'],
    );

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();
    expect($task->fresh()->last_run_at)->not->toBeNull()
        ->and($this->api->searchCalls)->toHaveCount(2);

    $this->travel(1)->minutes();
    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();
    expect($this->api->searchCalls)->toHaveCount(2);

    $lastRun = app(MarketplaceMissedPushReconcileService::class)->lastRun();
    expect($lastRun['tiktok']['error_count'])->toBe(1)
        ->and($lastRun['tiktok']['scheduled'])->toBeTrue()
        ->and($lastRun['tiktok']['errors'][0])->toContain('Get Order List gagal');
});

it('does not run reconcile via dispatcher when Cron Manager task is inactive', function () {
    $this->api->add('MO-OFF', 'AWAITING_SHIPMENT');

    ScheduledTask::query()->updateOrCreate(
        ['command' => 'marketplace:reconcile-missed-orders'],
        [
            'name' => 'Marketplace reconcile missed push orders',
            'frequency' => 'daily',
            'active' => false,
            'description' => 'test',
        ],
    );

    $this->artisan('app:dispatch-scheduled-tasks')->assertSuccessful();

    expect($this->api->searchCalls)->toBe([])
        ->and(moOrder('MO-OFF'))->toBeNull();

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->assertSuccessful();

    expect($this->api->searchCalls)->not->toBeEmpty();
});

it('asks TikTok for the order list the way the Open API expects', function () {
    app()->forgetInstance(TikTokShopOpenApiService::class);

    Http::fake([
        'open-api.tiktokglobalshop.com/order/202309/orders/search*' => Http::response([
            'code' => 0,
            'data' => ['orders' => [['id' => '5801', 'status' => 'CANCELLED']], 'next_page_token' => '', 'total_count' => 1],
        ]),
    ]);

    $this->artisan('marketplace:reconcile-missed-orders --channel=tiktok')
        ->expectsOutputToContain('1 order terlihat')
        ->assertSuccessful();

    Http::assertSent(function (HttpRequest $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $body = json_decode($request->body(), true);

        return $request->method() === 'POST'
            && str_contains($request->url(), '/order/202309/orders/search')
            && $request->hasHeader('x-tts-access-token', 'seller-token')
            && ($query['shop_cipher'] ?? null) === 'cipher-9001'
            && ($query['page_size'] ?? null) === '50'
            && ($query['sort_field'] ?? null) === 'create_time'
            && ($query['sort_order'] ?? null) === 'ASC'
            && filled($query['sign'] ?? null)
            && ! array_key_exists('page_token', $query)
            && is_int($body['create_time_ge'] ?? null)
            && is_int($body['create_time_lt'] ?? null)
            && array_keys($body) === ['create_time_ge', 'create_time_lt'];
    });
});

/** Shopee Admin OAuth for the shops the Shopee half of the check asks. */
function moShopeeOAuth(array $shopIds): void
{
    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
        'marketplace.missed_push_reconcile.shopee.order_statuses' => ['PROCESSED'],
    ]);

    $shops = [];
    foreach ($shopIds as $shopId) {
        $shops[(string) $shopId] = [
            'shop_id' => $shopId,
            'access_token' => 'access-'.$shopId,
            'refresh_token' => 'refresh-'.$shopId,
            'expires_at' => now()->addHours(2)->toIso8601String(),
        ];
    }

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        ['group' => 'shopee_admin', 'name' => 'Shopee Admin OAuth', 'value' => [
            'shop_id' => 100,
            'access_token' => 'access-main',
            'refresh_token' => 'refresh-main',
            'expires_at' => now()->addHours(2)->toIso8601String(),
            'shops' => $shops,
        ]],
    );
}

it('asks each Shopee shop once, also when it is mapped to several gudang, and checks FLEXI shops', function () {
    moShopeeOAuth([5555, 7777]);
    Shopeesync::factory()->create(['shop_id' => 5555, 'warehouse_id' => 10]);
    Shopeesync::factory()->create(['shop_id' => 5555, 'warehouse_id' => 11]);
    ShopeeFlexiShop::query()->create(['shop_id' => 7777, 'invoice_prefix' => 'SPMY', 'direct_order_ingest' => false]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_list*' => Http::response([
            'error' => '',
            'response' => ['more' => false, 'order_list' => []],
        ]),
    ]);

    $this->artisan('marketplace:reconcile-missed-orders --channel=shopee')
        ->expectsOutputToContain('[shopee] 2 shop, 0 order terlihat')
        ->expectsOutputToContain('shop: 5555, 7777')
        ->assertSuccessful();

    $shopIds = collect(Http::recorded())
        ->map(function (array $pair): string {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return (string) ($query['shop_id'] ?? '');
        })
        ->sort()
        ->values()
        ->all();

    expect($shopIds)->toBe(['5555', '7777'])
        ->and(Shopeesync::query()->whereNotNull('last_order_poll_at')->count())->toBe(2);
});

it('asks Shopee in pieces of at most 15 days', function () {
    moShopeeOAuth([5555]);
    Shopeesync::factory()->create(['shop_id' => 5555, 'warehouse_id' => 10]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_list*' => Http::response([
            'error' => '',
            'response' => ['more' => false, 'order_list' => []],
        ]),
    ]);

    $this->artisan('marketplace:reconcile-missed-orders --channel=shopee --days=30')->assertSuccessful();

    $spans = collect(Http::recorded())
        ->map(function (array $pair): int {
            parse_str((string) parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return (int) $query['time_to'] - (int) $query['time_from'];
        })
        ->all();

    expect($spans)->toBe([15 * 86_400, 15 * 86_400]);
});

it('checks Shopee and TikTok in one run, and one failing marketplace does not stop the other', function () {
    moShopeeOAuth([5555]);
    Shopeesync::factory()->create(['shop_id' => 5555, 'warehouse_id' => 10]);
    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_list*' => fn () => throw new RuntimeException('Shopee tidak bisa dihubungi'),
    ]);
    $this->api->add('MO-BOTH', 'AWAITING_SHIPMENT');

    $this->artisan('marketplace:reconcile-missed-orders')
        ->expectsOutputToContain('[shopee] 1 shop, 0 order terlihat')
        ->expectsOutputToContain('Shop 5555: Shopee tidak bisa dihubungi')
        ->expectsOutputToContain('[tiktok] 1 shop, 1 order terlihat, 1 gap, 1 ingest')
        ->assertFailed();

    expect(moOrder('MO-BOTH'))->not->toBeNull()
        ->and(moShelf())->toBe('8/2');
});
