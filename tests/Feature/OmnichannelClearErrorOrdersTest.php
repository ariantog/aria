<?php

use App\Jobs\PersistTikTokShopWebhookInboxJob;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceWarehouseSync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderWorkflowStatus as Status;
use App\Services\Marketplace\OmnichannelMarkOrderFinishedService;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopOpenApiService;

/** TikTok with one status per order; an order without one is an order TikTok gives no answer about. */
class ClearErrorFakeTikTokApi extends TikTokShopOpenApiService
{
    /** @var array<string, string> */
    public array $statuses = [];

    public int $calls = 0;

    public function getOrderDetail(
        string $orderId,
        ?string $shopCipher = null,
        ?string $shopRef = null,
        ?int $ariaWarehouseId = null,
    ): ?array {
        $this->calls++;
        if (! isset($this->statuses[$orderId])) {
            throw new RuntimeException('TikTok API: order not found');
        }

        $line = fn (int $n): array => [
            'seller_sku' => 'CLEAR-SKU-'.$n, 'product_id' => 'PROD-'.$n, 'sku_id' => 'SKU-'.$n,
            'display_status' => $this->statuses[$orderId], 'sale_price' => '50000',
        ];

        return ['code' => 0, 'data' => ['orders' => [[
            'id' => $orderId,
            'status' => $this->statuses[$orderId],
            'commerce_platform' => 'TOKOPEDIA',
            'line_items' => [$line(1), $line(2)],
        ]]]];
    }

    public function resolveShopCipherForOrderDetail(?string $shopCipher, ?string $shopRef, ?int $ariaWarehouseId = null): ?string
    {
        return 'CIPHER';
    }
}

/**
 * ari, 2027-01-02: "i think user will need a button to clear the old error, either individually or group".
 * Case: Tokopedia orders of November, UNPAID with "Stok kurang" in Aria, cancelled at TikTok without a push.
 * Every order here has two lines: SKU 1 is in stock and reserved, SKU 2 is short, which is the error.
 */
beforeEach(function () {
    config([
        'marketplace.on_order.enabled' => true,
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.webhook.unified_storage' => true,
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create(['id' => User::SUPERADMIN_ID]);
    $this->warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    foreach ([1 => 10, 2 => 0] as $n => $stock) {
        $item = Item::factory()->create([
            'code' => 'CLEAR-SKU-'.$n, 'price' => 50000, 'tiktok_shop_product_id' => 'PROD-'.$n, 'tiktok_shop_sku_id' => 'SKU-'.$n,
        ]);
        WarehouseItem::create(['warehouse_id' => $this->warehouse->id, 'item_id' => $item->id, 'quantity' => $stock, 'on_order' => 0]);
        $this->items[$n] = $item;
    }
    seedNativeShopCustomerMapping(MarketplaceWarehouseSync::CHANNEL_TIKTOK, '9001', (int) $this->warehouse->id, (int) $customer->id);
    $this->tiktok = new ClearErrorFakeTikTokApi(app(TikTokShopOAuthService::class));
    app()->instance(TikTokShopOpenApiService::class, $this->tiktok);
});

function clearPush(string $ref, string $status): void
{
    test()->travel(1)->minutes();
    app()->call([new PersistTikTokShopWebhookInboxJob([
        'type' => 1,
        'tts_notification_id' => uniqid('n', true),
        'shop_id' => '9001',
        'timestamp' => now()->timestamp,
        'data' => ['order_id' => $ref, 'order_status' => $status, 'update_time' => now()->timestamp],
    ]), 'handle']);
}

function clearOrder(string $ref, string $status, int $daysOld = 37): void
{
    test()->tiktok->statuses[$ref] = $status;
    clearPush($ref, $status);
    clearFind($ref)->forceFill(['aria_warehouse_id' => test()->warehouse->id, 'commerce_platform' => 'TOKOPEDIA'])->save();
    clearPush($ref, $status);
    $at = now()->subDays($daysOld);
    clearFind($ref)->forceFill(['marketplace_ordered_at' => $at, 'first_received_at' => $at, 'last_event_at' => $at])->save();
    expect(clearFind($ref)->error_status)->toBe(Status::ERROR_STOCK_SHORTAGE);
}

function clearFind(string $ref): MarketplaceChannelOrder
{
    return MarketplaceChannelOrder::query()->where('order_ref', $ref)->sole();
}

/** @return list<string> */
function clearErrorTab(): array
{
    return collect(test()->actingAs(test()->admin)
        ->get(route('omnichannel.orders.index', ['ops_bucket' => 'error']))
        ->assertOk()->viewData('rows')->items())->pluck('order_ref')->sort()->values()->all();
}

/** @return array{0: float, 1: float} quantity and on_order of the SKU that is in stock */
function clearStock(): array
{
    $row = WarehouseItem::query()->where('item_id', test()->items[1]->id)->sole();

    return [(float) $row->quantity, (float) $row->on_order];
}

/** @param list<string> $refs */
function clearClick(array $refs, array $extra = []): void
{
    test()->actingAs(test()->admin)->post(route('omnichannel.orders.bulk-mark-finished'), [
        'rows' => array_map(fn (string $ref): array => ['channel' => 'tiktok', 'order_ref' => $ref], $refs),
        ...$extra,
    ])->assertRedirect();
}

it('clears a group of old unpaid orders that were cancelled at the marketplace and gives their units back', function () {
    clearOrder('OLD-1', 'UNPAID');
    clearOrder('OLD-2', 'UNPAID');
    clearOrder('LIVE', 'UNPAID', daysOld: 1);
    expect(clearErrorTab())->toBe(['LIVE', 'OLD-1', 'OLD-2'])
        ->and(clearStock())->toBe([7.0, 3.0]);
    $this->tiktok->statuses = ['OLD-1' => 'CANCELLED', 'OLD-2' => 'CANCELLED', 'LIVE' => 'AWAITING_SHIPMENT'];

    clearClick(['OLD-1', 'LIVE', 'OLD-2'], ['without_sell' => '1']);

    expect(session('success'))->toContain('2 order ternyata sudah batal di marketplace')->toContain('OLD-1, OLD-2')
        // Paid meanwhile, so a buyer waits for this one: no tick closes it.
        ->and(session('warning'))->toContain('1 order belum ditutup karena masih aktif di marketplace: LIVE (AWAITING_SHIPMENT)')
        ->and(clearErrorTab())->toBe(['LIVE'])
        ->and(clearStock())->toBe([9.0, 1.0])
        ->and(clearFind('OLD-1')->workflow_status)->toBe(Status::CANCELLED)
        ->and(clearFind('OLD-1')->ops_manually_finished_at)->toBeNull()
        ->and(clearFind('LIVE')->only(['order_status', 'ops_manually_finished_at']))
        ->toBe(['order_status' => 'AWAITING_SHIPMENT', 'ops_manually_finished_at' => null]);
});

it('clears one order from its own page', function () {
    clearOrder('OLD-1', 'UNPAID');
    $this->tiktok->statuses['OLD-1'] = 'CANCELLED';
    $this->actingAs($this->admin)
        ->get(route('omnichannel.tokopedia.show', ['orderRef' => 'OLD-1']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-finish-check-hint"', false)
        ->assertDontSee('data-testid="omnichannel-order-finish-without-sell-warning"', false);

    $this->post(route('omnichannel.orders.mark-finished', ['channel' => 'tokopedia', 'orderRef' => 'OLD-1']))
        ->assertSessionHas('success');

    expect(session('success'))->toContain('sudah batal di marketplace')
        ->and(clearErrorTab())->toBe([])
        ->and(clearStock())->toBe([10.0, 0.0]);
});

it('closes an old order the marketplace gives no answer about, and it does not come back or hold stock again', function () {
    clearOrder('OLD', 'UNPAID');
    clearOrder('YOUNG', 'UNPAID', daysOld: 2);
    $this->tiktok->statuses = [];

    clearClick(['OLD', 'YOUNG']);

    expect(session('success'))->toContain('1 order ditandai selesai: OLD')
        ->and(session('warning'))->toContain('marketplace tidak menjawab: YOUNG')
        ->and(clearFind('OLD')->ops_manually_finished_note)->toBe('Ditutup, marketplace tidak menjawab.')
        ->and(clearErrorTab())->toBe(['YOUNG'])
        ->and(clearStock())->toBe([9.0, 1.0]);

    // The next refresh, push and sweep leave it alone.
    $this->tiktok->statuses['OLD'] = 'UNPAID';
    clearPush('OLD', 'UNPAID');
    $this->post(route('omnichannel.tokopedia.update', ['orderRef' => 'OLD']))->assertSessionHas('success');
    $this->artisan('omnichannel:refresh-order-errors')->assertSuccessful();
    expect(clearErrorTab())->toBe(['YOUNG'])
        ->and(clearStock())->toBe([9.0, 1.0])
        ->and(MarketplaceOnOrderReservation::query()->where('order_ref', 'OLD')->count())->toBe(0);
});

it('asks about the missing sale first when the marketplace says the order has left', function () {
    clearOrder('LEFT', 'AWAITING_SHIPMENT');
    $this->tiktok->statuses['LEFT'] = 'DELIVERED';
    $service = app(OmnichannelMarkOrderFinishedService::class);
    expect($service->finishMode(clearFind('LEFT')))->toBe(OmnichannelMarkOrderFinishedService::MODE_CHECK);

    // Ticked for other orders of the group: nobody has seen yet that this one left without a sale.
    clearClick(['LEFT'], ['without_sell' => '1']);
    expect(session('success'))->toBeNull()
        ->and(session('warning'))->toContain('belum ada SELL di Aria: LEFT')
        ->and(clearErrorTab())->toBe(['LEFT'])
        ->and($service->finishMode(clearFind('LEFT')))->toBe(OmnichannelMarkOrderFinishedService::MODE_WITHOUT_SELL);

    $calls = $this->tiktok->calls;
    clearClick(['LEFT'], ['without_sell' => '1']);
    expect(session('success'))->toContain('LEFT')
        ->and(clearErrorTab())->toBe([])
        ->and($this->tiktok->calls)->toBe($calls)
        // It left without a sale: only a sale or a verified return may change these numbers.
        ->and(clearStock())->toBe([9.0, 1.0]);
});

it('says what Ambil data terbaru changed, or that the marketplace did not answer', function () {
    clearOrder('OLD', 'UNPAID');
    $click = fn () => $this->actingAs($this->admin)->post(route('omnichannel.tokopedia.update', ['orderRef' => 'OLD']));

    $click()->assertSessionHas('success', 'Detail order diperbarui dari API marketplace. Status tetap UNPAID. Masih di tab Error: Stok kurang.');

    $this->tiktok->statuses = [];
    $click()->assertSessionHas('error');
    expect(session('error'))->toContain('tidak ada yang berubah');

    $this->tiktok->statuses['OLD'] = 'CANCELLED';
    $click()->assertSessionHas('success', 'Detail order diperbarui dari API marketplace. Status berubah: UNPAID → CANCELLED. Error sudah hilang.');
    expect(clearErrorTab())->toBe([]);
});

/*
 * ari, 2027-01-02: "is it possible to repopulate the status? ... if user can somehow know the status of the
 * order, it will make decision making easier".
 */

it('lists what the marketplace says about every unfinished order, and saves it only with --execute', function () {
    foreach (['GONE', 'EMPTY', 'PAID', 'SILENT', 'DONE'] as $ref) {
        clearOrder($ref, 'UNPAID');
    }
    // Two kinds of orders that no tab shows: saved without a status, and saved before its tab existed.
    clearFind('EMPTY')->forceFill(['order_status' => null, 'ops_bucket_code' => null])->saveQuietly();
    clearFind('SILENT')->forceFill(['ops_bucket_code' => null])->saveQuietly();
    clearFind('DONE')->forceFill(['order_status' => 'COMPLETED'])->saveQuietly();
    $this->tiktok->statuses = ['GONE' => 'CANCELLED', 'EMPTY' => 'CANCELLED', 'PAID' => 'AWAITING_SHIPMENT', 'DONE' => 'CANCELLED'];
    $rows = fn (): array => MarketplaceChannelOrder::query()->orderBy('id')->get()->map->getAttributes()->all();
    $before = $rows();
    $this->tiktok->calls = 0;

    $this->artisan('omnichannel:refresh-open-orders')
        ->expectsOutputToContain('Status akan disamakan (3)')
        ->expectsOutputToContain('Marketplace tidak menjawab, status dibiarkan (1)')
        ->expectsOutputToContain('Belum ada yang diubah')
        ->assertSuccessful();
    expect($rows())->toBe($before)
        ->and($this->tiktok->calls)->toBe(4)
        ->and(clearStock())->toBe([5.0, 5.0]);

    $this->artisan('omnichannel:refresh-open-orders --execute')
        ->expectsOutputToContain('Dicek: 4, status berubah: 3, tidak berubah: 0, tidak dijawab: 1, gagal: 0')
        ->assertSuccessful();
    expect(clearFind('GONE')->workflow_status)->toBe(Status::CANCELLED)
        ->and(clearFind('EMPTY')->ops_bucket_code)->toBe('cancelled')
        ->and(clearFind('PAID')->order_status)->toBe('AWAITING_SHIPMENT')
        ->and(clearFind('SILENT')->only(['order_status', 'ops_bucket_code']))->toBe(['order_status' => 'UNPAID', 'ops_bucket_code' => 'unpaid'])
        ->and(clearStock())->toBe([7.0, 3.0]);
});

it('gets the latest status of a selected group and says per order what changed', function () {
    clearOrder('GONE', 'UNPAID');
    clearOrder('SAME', 'UNPAID');
    clearOrder('SILENT', 'UNPAID');
    foreach (['GONE', 'SAME', 'SILENT'] as $ref) {
        clearFind($ref)->forceFill(['detail_enriched_at' => now()->subDays(37)])->saveQuietly();
    }
    $this->tiktok->statuses = ['GONE' => 'CANCELLED', 'SAME' => 'UNPAID'];
    $tab = route('omnichannel.orders.index', ['ops_bucket' => 'error']);

    $page = $this->actingAs($this->admin)->from($tab)->followingRedirects()->post(route('omnichannel.orders.refresh-status'), [
        'rows' => array_map(fn (string $ref): array => ['channel' => 'tiktok', 'order_ref' => $ref], ['GONE', 'SAME', 'SILENT']),
    ])->assertOk();

    $page->assertSee('Status dari marketplace: 1 batal, 1 tidak berubah, 1 tidak dijawab marketplace')
        ->assertSeeInOrder([
            'UNPAID → CANCELLED', 'Batal di marketplace. 1 unit kembali ke stok.', 'Ada di Dibatalkan.',
        ])
        ->assertSee('Ada di Belum dibayar. Error: Stok kurang.')
        ->assertSee('Marketplace tidak menjawab, status tidak diubah.');
    expect(clearErrorTab())->toBe(['SAME', 'SILENT'])
        ->and(clearStock())->toBe([8.0, 2.0]);

    // The row shows how old its status is: SAME was read just now, SILENT was last heard 37 days ago.
    $page->assertSee('per '.now()->format('d/m/Y H:i'))
        ->assertSee('per '.clearFind('SILENT')->last_event_at->format('d/m/Y H:i').' · 37 hari lalu');
});

it('offers Tandai selesai for an old order without an error, in every tab', function () {
    WarehouseItem::query()->update(['quantity' => 50]);
    foreach (['OLD' => 37, 'YOUNG' => 3] as $ref => $days) {
        $this->tiktok->statuses[$ref] = 'UNPAID';
        clearPush($ref, 'UNPAID');
        clearFind($ref)->forceFill(['aria_warehouse_id' => $this->warehouse->id, 'commerce_platform' => 'TOKOPEDIA'])->save();
        clearPush($ref, 'UNPAID');
        $at = now()->subDays($days);
        clearFind($ref)->forceFill(['marketplace_ordered_at' => $at, 'first_received_at' => $at, 'last_event_at' => $at])->save();
        expect(clearFind($ref)->error_status)->toBeNull();
    }

    $this->actingAs($this->admin)->get(route('omnichannel.orders.index', ['ops_bucket' => 'unpaid']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-finish-'.clearFind('OLD')->id.'"', false)
        ->assertDontSee('data-testid="omnichannel-order-finish-'.clearFind('YOUNG')->id.'"', false);

    $this->tiktok->statuses = ['OLD' => 'CANCELLED', 'YOUNG' => 'CANCELLED'];
    clearClick(['OLD', 'YOUNG']);
    expect(session('success'))->toContain('1 order ternyata sudah batal di marketplace')
        ->and(clearFind('OLD')->workflow_status)->toBe(Status::CANCELLED)
        ->and(clearFind('YOUNG')->order_status)->toBe('UNPAID');
});
