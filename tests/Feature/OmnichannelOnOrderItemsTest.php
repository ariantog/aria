<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOnOrderItemsQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    if (! Schema::hasTable('marketplace_on_order_reservations')) {
        $this->markTestSkipped('marketplace_on_order_reservations missing');
    }
});

it('blocks guests from on-order items page', function () {
    $this->get(route('omnichannel.on-order-items.index'))
        ->assertRedirect();
});

it('blocks users without omnichannel orders access', function () {
    $user = User::factory()->create(['id' => 50]);

    actingAs($user)
        ->get(route('omnichannel.on-order-items.index'))
        ->assertForbidden();
});

it('renders on-order items for omnichannel orders permission', function () {
    $user = User::factory()->create(['id' => 1]);

    actingAs($user)
        ->get(route('omnichannel.on-order-items.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-on-order-items-page"', false);
});

it('filters on-order items by order ref and sku', function () {
    $user = User::factory()->create(['id' => 1]);
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH On Order Test']);
    $itemA = Item::factory()->create(['code' => 'ONORD-FILTER-A', 'name' => 'Alpha Tee']);
    $itemB = Item::factory()->create(['code' => 'ONORD-FILTER-B', 'name' => 'Beta Tee']);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-MATCH-001',
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemA->id,
        'qty' => 2,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-OTHER-999',
        'warehouse_id' => $warehouse->id,
        'item_id' => $itemB->id,
        'qty' => 5,
    ]);

    if (Schema::hasTable('marketplace_channel_orders')) {
        createMarketplaceChannelOrder([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => 'ORD-MATCH-001',
            'shop_ref' => '1001',
            'order_status' => 'READY_TO_SHIP',
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => now(),
            'first_received_at' => now(),
        ]);
    }

    actingAs($user)
        ->get(route('omnichannel.on-order-items.index', [
            'order_ref' => 'MATCH-001',
            'sku' => 'ONORD-FILTER-A',
        ]))
        ->assertOk()
        ->assertSee('ORD-MATCH-001')
        ->assertSee('ONORD-FILTER-A')
        ->assertDontSee('ONORD-FILTER-B');
});

it('page stats match raw ledger aggregate for the same filters', function () {
    $user = User::factory()->create(['id' => 1]);
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH Stats Test']);
    $item = Item::factory()->create(['code' => 'ONORD-STATS-1', 'name' => 'Stats Tee']);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-STATS-100',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 3,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-STATS-200',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 0,
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-STATS-ORPHAN',
        'warehouse_id' => $warehouse->id,
        'item_id' => 999_999_991,
        'qty' => 4,
    ]);

    $filters = [
        'channel' => 'all',
        'order_ref' => '',
        'sku' => '',
        'warehouse_id' => $warehouse->id,
        'per_page' => 50,
    ];

    /** @var OmnichannelOnOrderItemsQuery $queryService */
    $queryService = app(OmnichannelOnOrderItemsQuery::class);
    $stats = $queryService->stats($filters);

    $raw = DB::table('marketplace_on_order_reservations')
        ->where('warehouse_id', $warehouse->id)
        ->where('qty', '>', 0)
        ->selectRaw('COUNT(*) as lines, COALESCE(SUM(qty), 0) as qty_sum')
        ->first();

    expect($stats['reservation_lines'])->toBe((int) $raw->lines)
        ->and($stats['total_qty'])->toBe((float) $raw->qty_sum);

    actingAs($user)
        ->get(route('omnichannel.on-order-items.index', ['warehouse_id' => $warehouse->id]))
        ->assertOk()
        ->assertSee(number_format($stats['total_qty'], 0, ',', '.'), false)
        ->assertSee('#999999991')
        ->assertSee('ORD-STATS-ORPHAN');
});

it('still lists stale reservation rows for posted channel orders', function () {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('marketplace_channel_orders missing');
    }

    $user = User::factory()->create(['id' => 1]);
    $warehouse = Addrbook::factory()->warehouse()->create();
    $item = Item::factory()->create(['code' => 'ONORD-STALE-1']);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-STALE-POSTED',
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 6,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ORD-STALE-POSTED',
        'shop_ref' => '42',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 9001,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    /** @var OmnichannelOnOrderItemsQuery $queryService */
    $queryService = app(OmnichannelOnOrderItemsQuery::class);
    $stats = $queryService->stats([
        'channel' => 'all',
        'order_ref' => '',
        'sku' => '',
        'warehouse_id' => 0,
        'per_page' => 50,
    ]);

    expect($stats['total_qty'])->toBeGreaterThanOrEqual(6.0);

    actingAs($user)
        ->get(route('omnichannel.on-order-items.index', ['order_ref' => 'STALE-POSTED']))
        ->assertOk()
        ->assertSee('ORD-STALE-POSTED')
        ->assertSee('6');
});

/**
 * ari, 2027-01-01: an order that waits for payment holds its stock, so "you also need user to be able to see
 * unpaid orders, you need unpaid pills and filter".
 */
describe('stock held by orders that still wait for payment', function () {
    beforeEach(function () {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            $this->markTestSkipped('marketplace_channel_orders missing');
        }

        $this->user = User::factory()->create(['id' => 1]);
        $this->warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH Unpaid Test']);
        $this->shirt = Item::factory()->create(['code' => 'ONORD-PAY-SHIRT', 'name' => 'Pay Shirt']);
        $this->cap = Item::factory()->create(['code' => 'ONORD-PAY-CAP', 'name' => 'Pay Cap']);

        $reserve = function (string $channel, string $orderRef, Item $item, float $qty, ?string $status): void {
            MarketplaceOnOrderReservation::query()->create([
                'channel' => $channel,
                'order_ref' => $orderRef,
                'warehouse_id' => $this->warehouse->id,
                'item_id' => $item->id,
                'qty' => $qty,
            ]);
            if ($status !== null) {
                createMarketplaceChannelOrder([
                    'channel' => $channel,
                    'order_ref' => $orderRef,
                    'shop_ref' => '1001',
                    'order_status' => $status,
                    'aria_warehouse_id' => $this->warehouse->id,
                    'last_event_at' => now(),
                    'first_received_at' => now(),
                ]);
            }
        };

        $reserve('shopee', 'PAY-SP-UNPAID', $this->shirt, 2, 'UNPAID');
        $reserve('tiktok', 'PAY-TT-UNPAID', $this->shirt, 1, 'UNPAID');
        $reserve('shopee', 'PAY-SP-PAID', $this->cap, 5, 'READY_TO_SHIP');
        $reserve('tiktok', 'PAY-TT-HOLD', $this->cap, 1, 'ON_HOLD');
        $reserve('shopee', 'PAY-SP-NO-ORDER', $this->cap, 1, null);
    });

    it('counts them on a Belum Dibayar pill and labels their rows', function () {
        $html = actingAs($this->user)
            ->get(route('omnichannel.on-order-items.index'))
            ->assertOk()
            ->assertSee('data-testid="omnichannel-on-order-items-pill-count-all">5<', false)
            ->assertSee('data-testid="omnichannel-on-order-items-pill-count-unpaid">2<', false)
            ->assertSee('PAY-SP-PAID')
            ->getContent();

        expect(substr_count($html, 'data-testid="omnichannel-on-order-items-unpaid-chip"'))->toBe(2);
    });

    it('lists only their stock with the Belum dibayar filter', function () {
        $response = actingAs($this->user)
            ->get(route('omnichannel.on-order-items.index', ['payment' => 'unpaid']))
            ->assertOk()
            ->assertSee('PAY-SP-UNPAID')
            ->assertSee('PAY-TT-UNPAID')
            ->assertDontSee('PAY-SP-PAID')
            ->assertDontSee('PAY-TT-HOLD')
            ->assertDontSee('PAY-SP-NO-ORDER')
            // The pills keep their numbers while one of them is chosen.
            ->assertSee('data-testid="omnichannel-on-order-items-pill-count-all">5<', false)
            ->assertSee('data-testid="omnichannel-on-order-items-pill-count-unpaid">2<', false);

        expect($response->viewData('stats'))->toMatchArray([
            'reservation_lines' => 2,
            'total_qty' => 3.0,
            'distinct_items' => 1,
            'distinct_orders' => 2,
        ]);
    });

    it('keeps the other filters when a pill is chosen, and counts with them', function () {
        $response = actingAs($this->user)
            ->get(route('omnichannel.on-order-items.index', ['channel' => 'shopee', 'payment' => 'unpaid']))
            ->assertOk()
            ->assertSee('PAY-SP-UNPAID')
            ->assertDontSee('PAY-TT-UNPAID')
            ->assertSee('data-testid="omnichannel-on-order-items-pill-count-all">3<', false)
            ->assertSee('data-testid="omnichannel-on-order-items-pill-count-unpaid">1<', false);

        expect($response->getContent())
            ->toContain(e(route('omnichannel.on-order-items.index', ['channel' => 'shopee'])).'"')
            ->toContain(e(route('omnichannel.on-order-items.index', ['channel' => 'shopee', 'payment' => 'unpaid'])).'"');
    });

    it('ignores any other value of the payment filter', function () {
        actingAs($this->user)
            ->get(route('omnichannel.on-order-items.index', ['payment' => 'paid']))
            ->assertOk()
            ->assertSee('PAY-SP-PAID')
            ->assertSee('PAY-SP-UNPAID');
    });
});
