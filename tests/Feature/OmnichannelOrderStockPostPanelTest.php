<?php

use App\Enums\ItemType;
use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelOrderStockPostPresenter;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_160000_add_post_sell_block_reason_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }

    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);
});

function stockPanelUser(): User
{
    Permission::findOrCreate('omnichannel-orders', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    return $user;
}

function seedStockPanelFixture(array $orderOverrides = []): array
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'STOCK-PANEL-SKU',
        'price' => 40000,
        'tiktok_shop_product_id' => 'PROD-SP-1',
        'tiktok_shop_sku_id' => 'SKU-SP-1',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 8,
        'on_order' => 3,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = $orderOverrides['order_ref'] ?? 'STOCK-PANEL-1';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras(array_merge([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ], $orderOverrides)));

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 2,
    ]);

    return compact('warehouse', 'customer', 'item', 'order');
}

it('renders stock and post panel with reservation row', function () {
    ['item' => $item, 'order' => $order] = seedStockPanelFixture(['order_ref' => 'STOCK-PANEL-RENDER']);

    $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.tiktok.show', $order->order_ref))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-stock-post-panel"', false)
        ->assertSee('STOCK-PANEL-SKU', false)
        ->assertSee('data-testid="omnichannel-order-stock-post-table"', false)
        ->assertDontSee('Sesuaikan on_order', false)
        ->assertDontSee('data-testid="omnichannel-adjust-on-order-form"', false);
});

it('forbids adjust-on-order POST for non-superadmin omnichannel users', function () {
    User::factory()->create();
    $opsUser = stockPanelUser();
    expect($opsUser->is_superadmin)->toBeFalse();

    ['warehouse' => $warehouse, 'item' => $item, 'order' => $order] = seedStockPanelFixture(['order_ref' => 'STOCK-PANEL-ADJ-FORBID']);

    $this->actingAs($opsUser)
        ->post(route('omnichannel.orders.adjust-on-order', [
            'channel' => 'tiktok',
            'orderRef' => $order->order_ref,
        ]), [
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'adjust_mode' => 'target',
            'target_on_order' => 1,
        ])
        ->assertForbidden();

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(3.0);
});

it('allows superadmin to adjust on_order via POST without UI form', function () {
    $superadmin = User::factory()->create();
    expect($superadmin->is_superadmin)->toBeTrue();

    ['warehouse' => $warehouse, 'item' => $item, 'order' => $order] = seedStockPanelFixture(['order_ref' => 'STOCK-PANEL-ADJ-SA']);

    $this->actingAs($superadmin)
        ->post(route('omnichannel.orders.adjust-on-order', [
            'channel' => 'tiktok',
            'orderRef' => $order->order_ref,
        ]), [
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'adjust_mode' => 'target',
            'target_on_order' => 1,
            'note' => 'emergency maintainer',
        ])
        ->assertRedirect(route('omnichannel.tiktok.show', $order->order_ref));

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(1.0);
});

it('shows persisted post_sell_block_reason on panel when set', function () {
    ['order' => $order] = seedStockPanelFixture([
        'order_ref' => 'STOCK-PANEL-BLOCK',
    ]);

    $order->forceFill(['post_sell_block_reason' => 'Stok tidak cukup: DEMO-SKU'])->saveQuietly();
    expect($order->fresh()->post_sell_block_reason)->toBe('Stok tidak cukup: DEMO-SKU');

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');
    expect($presented['show'])->toBeTrue()
        ->and($presented['post_sell_block_reason'])->toBe('Stok tidak cukup: DEMO-SKU');
});

it('hides stale shopee link block banner on panel when sku is linked now', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        '9001',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $item = Item::factory()->create([
        'code' => 'BAG-16-08-BLACK',
        'price' => 50000,
        'shopee_item_id' => 18512016157,
        'shopee_model_id' => 247796010528,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 3,
        'on_order' => 0,
    ]);

    $orderRef = 'STALE-PANEL-LINK-BANNER';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]));

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'COMPLETED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'BAG-16-08-BLACK',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 18512016157,
                    'shopee_model_id' => 247796010528,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $order->forceFill([
        'post_sell_block_reason' => 'SKU belum terhubung Shopee: model_id 247796010528 (item_id 18512016157).',
    ])->saveQuietly();

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'shopee');

    expect($presented['show'])->toBeTrue()
        ->and($presented['post_sell_block_reason'])->toBeNull()
        ->and($presented['lines'][0]['match_error'] ?? null)->toBeNull();
});

it('shows stock panel for shopee ready to ship when warehouse mapped and not posted', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'RTS-PANEL-SKU',
        'price' => 50000,
        'shopee_item_id' => 88002,
        'shopee_model_id' => 99002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = '261203UH3RU99V';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_printed_at' => now(),
        'shipping_agent' => 'JNE',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'READY_TO_SHIP',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'RTS-PANEL-SKU',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88002,
                    'shopee_model_id' => 99002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'shopee');
    expect($presented['show'])->toBeTrue()
        ->and($presented['lines'])->not->toBeEmpty();

    $html = $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/data-testid="omnichannel-order-manual-post-actions"[\s\S]*disabled[\s\S]*data-testid="omnichannel-manual-post-sell"/s');
});

it('maps unlinked Shopee line to primary item-links fix action with warehouse and sku query', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'SHOPEE-FIX-SKU',
        'price' => 50000,
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = 'SHOPEE-FIX-ACTION-1';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
        'post_sell_block_reason' => 'SKU belum terhubung Shopee: model_id 44001.',
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'COMPLETED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'SHOPEE-FIX-SKU',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88001,
                    'shopee_model_id' => 44001,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'shopee');

    expect($presented['lines'])->not->toBeEmpty();
    $line = $presented['lines'][0];
    expect($line['match_error'])->toContain('model_id 44001');

    $primary = collect($line['fix_actions'] ?? [])->firstWhere('style', 'primary');
    expect($primary)->not->toBeNull()
        ->and($primary['label'])->toBe('Hubungkan di Item links');

    expect($primary['url'])->toBe(route('items.shopee', $item));

    $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-line-fix-item-links-shopee"', false)
        ->assertSee('Hubungkan di Item links', false);
});

it('shows matched stock post row from resolved pending line after etalase link', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        $this->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'ANKLESTRAP-03-BLACK',
        'price' => 50000,
        'tiktok_shop_product_id' => 'PRIMARY-PROD',
        'tiktok_shop_sku_id' => 'PRIMARY-SKU',
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => '1731162595051210247',
        'tiktok_shop_sku_id' => '1731317803947230727',
        'item_id' => (int) $item->id,
        'label' => 'etalase',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 4,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = '587597445129077976';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'DELIVERED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => '1731162595051210247',
        'tiktok_shop_sku_id' => '1731317803947230727',
        'seller_sku' => 'ANKLESTRAP-03-BLACK',
        'qty' => 1,
        'item_id' => (int) $item->id,
        'resolved_at' => now()->subHour(),
    ]);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');

    expect($presented['show'])->toBeTrue()
        ->and($presented['lines'])->toHaveCount(1)
        ->and($presented['lines'][0]['match_error'])->toBeNull()
        ->and($presented['lines'][0]['item_code'])->toBe('ANKLESTRAP-03-BLACK');
});

it('falls back to live tiktok order detail for stock post when persisted sources are empty', function () {
    config(['marketplace.post_sell.fetch_tiktok_lines_on_post' => true]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'LIVE-PANEL-SKU',
        'tiktok_shop_product_id' => 'PROD-LIVE-1',
        'tiktok_shop_sku_id' => 'SKU-LIVE-1',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 6,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = '587599999999999999';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'DELIVERED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    $detailResponse = [
        'data' => [
            'orders' => [[
                'commerce_platform' => 'TOKOPEDIA',
                'line_items' => [[
                    'seller_sku' => 'LIVE-PANEL-SKU',
                    'quantity' => 1,
                    'product_id' => 'PROD-LIVE-1',
                    'sku_id' => 'SKU-LIVE-1',
                ]],
            ]],
        ],
    ];

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock) use ($detailResponse): void {
        $mock->shouldReceive('getOrderDetail')->andReturn($detailResponse);
        $mock->shouldReceive('extractFirstOrder')->andReturnUsing(function (?array $response) {
            if ($response === null) {
                return null;
            }
            $orders = $response['data']['orders'] ?? null;
            if (! is_array($orders) || $orders === []) {
                return null;
            }
            $first = $orders[0] ?? null;

            return is_array($first) ? $first : null;
        });
    });

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');

    expect($presented['lines'])->toHaveCount(1)
        ->and($presented['lines'][0]['item_code'])->toBe('LIVE-PANEL-SKU')
        ->and($presented['lines'][0]['match_error'])->toBeNull();
});

it('shows stock post table row from open on order pending line without reservation', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        $this->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'TOKO-PENDING-SKU',
        'price' => 50000,
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = '587597445129077976';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => '1740418928349284220',
        'tiktok_shop_sku_id' => '1740418928349284221',
        'seller_sku' => 'TOKO-PENDING-SKU',
        'qty' => 1,
    ]);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');

    expect($presented['show'])->toBeTrue()
        ->and($presented['lines'])->toHaveCount(1)
        ->and($presented['lines'][0]['marketplace_sku'])->toBe('TOKO-PENDING-SKU')
        ->and($presented['lines'][0]['match_error'])->toContain('tiktok_shop_sku_id');

    $primary = collect($presented['lines'][0]['fix_actions'] ?? [])->firstWhere('style', 'primary');
    expect($primary)->not->toBeNull()
        ->and($primary['url'])->toBe(route('items.tiktok-shop', $item));

    $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.tiktok.show', $order->order_ref))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-stock-post-table"', false)
        ->assertSee('TOKO-PENDING-SKU', false)
        ->assertSee('Hubungkan di Item links', false);
});

it('shows linked reservation and pending unlinked line together for tokopedia two sku package', function () {
    if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
        $this->markTestSkipped('marketplace_on_order_pending_lines missing');
    }

    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $beltItem = Item::factory()->create([
        'code' => 'BELT-24-BLACK-M',
        'price' => 558741,
        'tiktok_shop_product_id' => '1735460790892791303',
        'tiktok_shop_sku_id' => '1735460790892791303',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $beltItem->id,
        'quantity' => 3,
        'on_order' => 1,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping(
        \App\Models\MarketplaceWarehouseSync::CHANNEL_TIKTOK,
        '7023563899186267906',
        (int) $warehouse->id,
        (int) $customer->id,
    );

    $orderRef = '587924706802042863';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => $orderRef,
        'shop_ref' => '7023563899186267906',
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $beltItem->id,
        'qty' => 1,
    ]);

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => '1733220422739920391',
        'tiktok_shop_sku_id' => '1733220422739920391',
        'seller_sku' => 'CLN-CX90056-04-L',
        'qty' => 1,
    ]);

    config(['marketplace.post_sell.fetch_tiktok_lines_on_post' => false]);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');

    $marketplaceSkus = collect($presented['lines'])->pluck('marketplace_sku')->all();

    expect($presented['lines'])->toHaveCount(2)
        ->and($marketplaceSkus)->toContain('BELT-24-BLACK-M', 'CLN-CX90056-04-L');

    $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.tokopedia.show', $order->order_ref))
        ->assertOk()
        ->assertSee('BELT-24-BLACK-M', false)
        ->assertSee('CLN-CX90056-04-L', false);
});

it('maps unlinked TikTok line to primary TikTok item tab when SKU exists in Aria', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'TIKTOK-FIX-SKU',
        'price' => 50000,
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 5,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = 'TIKTOK-FIX-ACTION-1';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');

    $primary = collect($presented['lines'][0]['fix_actions'] ?? [])->firstWhere('style', 'primary');
    expect($primary)->not->toBeNull()
        ->and($primary['url'])->toBe(route('items.tiktok-shop', $item));

    $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.tiktok.show', $order->order_ref))
        ->assertOk()
        ->assertSee(e(route('items.tiktok-shop', $item)), false);
});

it('does not set item_links_url or standalone link when Shopee line is already linked', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'BRACUP-03-BLACK-S',
        'price' => 50000,
        'shopee_item_id' => 880631,
        'shopee_model_id' => 990631,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = '261203V631CAMX';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_printed_at' => now(),
        'shipping_agent' => 'JNE',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'READY_TO_SHIP',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'BRACUP-03-BLACK-S',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 880631,
                    'shopee_model_id' => 990631,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'shopee');

    expect($presented['lines'])->not->toBeEmpty();
    $line = $presented['lines'][0];
    expect($line['match_error'])->toBeNull()
        ->and($line['item_code'])->toBe('BRACUP-03-BLACK-S')
        ->and($line['item_links_url'])->toBeNull()
        ->and($line['fix_actions'])->toBe([]);

    $html = $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->assertSee('BRACUP-03-BLACK-S', false)
        ->assertSee('data-testid="omnichannel-order-stock-post-panel"', false)
        ->assertDontSee('data-testid="omnichannel-line-fix-item-links-shopee"', false)
        ->assertDontSee('Hubungkan di Item links', false)
        ->getContent();

    expect($html)->not->toMatch(
        '/<a href="[^"]*item-links[^"]*"[^>]*class="mt-1 inline-flex[^"]*"[^>]*>\s*Hubungkan di Item links\s*<\/a>/',
    );
});

it('exposes catalog index search url on presenter line for matched SKU', function () {
    ['item' => $item, 'order' => $order] = seedStockPanelFixture(['order_ref' => 'STOCK-PANEL-SKU-URL']);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');
    $line = $presented['lines'][0];

    $expected = $item->catalogIndexSearchUrl();
    expect($line['item_code_url'])->toBe($expected)
        ->and($expected)->toContain('search=')
        ->and($expected)->toContain('STOCK-PANEL-SKU');

    $html = $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.tiktok.show', $order->order_ref))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-stock-post-sku-link"', false)
        ->getContent();

    expect($html)->toContain(e($expected));
});

it('routes asset lancar matched SKU to assetlancar index search', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'type' => ItemType::ASSET_LANCAR,
        'code' => 'BAG-16-08-BLACK',
        'price' => 40000,
        'tiktok_shop_product_id' => 'PROD-AL-1',
        'tiktok_shop_sku_id' => 'SKU-AL-1',
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = 'STOCK-PANEL-AL-SKU';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $presented = app(OmnichannelOrderStockPostPresenter::class)->forOrder($order->fresh(), 'tiktok');
    $line = $presented['lines'][0];

    $expected = route('assetlancar.index', ['search' => 'BAG-16-08-BLACK']);
    expect($line['item_code_url'])->toBe($expected);

    $html = $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.tiktok.show', $order->order_ref))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-stock-post-sku-link"', false)
        ->getContent();

    expect($html)->toContain(e($expected))
        ->and($html)->not->toContain('/items?'.'search=BAG');
});

it('links unmatched marketplace sku to items index search while keeping item links fix', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();

    Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Test',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'bin_id' => 0,
    ]);

    $orderRef = 'SHOPEE-SKU-SEARCH-LINK';
    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
        'post_sell_block_reason' => 'SKU belum terhubung Shopee: model_id 44002.',
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 9001,
        'external_order_sn' => $orderRef,
        'channel_status' => 'COMPLETED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'SHOPEE-FIX-SKU-2',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 88002,
                    'shopee_model_id' => 44002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $expectedSearch = route('items.index', [
        'search' => 'SHOPEE-FIX-SKU-2',
        'search_catalog' => 'items_and_asset_lancar',
    ]);

    $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-stock-post-sku-link"', false)
        ->assertSee(e($expectedSearch), false)
        ->assertSee('data-testid="omnichannel-line-fix-item-links-shopee"', false);
});

it('shows reconcile SKU action when on_order drifts below reservation ledger', function () {
    ['warehouse' => $warehouse, 'item' => $item, 'order' => $order] = seedStockPanelFixture([
        'order_ref' => 'STOCK-PANEL-ON-ORDER-DRIFT',
    ]);

    WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->update(['on_order' => 0]);

    $this->actingAs(stockPanelUser())
        ->get(route('omnichannel.tiktok.show', $order->order_ref))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-on-order-actions"', false)
        ->assertSee('data-testid="omnichannel-reconcile-on-order-line-submit"', false)
        ->assertSee('Reconcile SKU', false);
});

it('reconciles scoped on_order from order detail POST', function () {
    ['warehouse' => $warehouse, 'item' => $item, 'order' => $order] = seedStockPanelFixture([
        'order_ref' => 'STOCK-PANEL-ON-ORDER-RECON',
    ]);

    WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->update(['on_order' => 0]);

    $this->actingAs(stockPanelUser())
        ->post(route('omnichannel.orders.reconcile-on-order-line', [
            'channel' => 'tiktok',
            'orderRef' => $order->order_ref,
        ]), [
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
        ])
        ->assertRedirect(route('omnichannel.tiktok.show', $order->order_ref));

    $row = WarehouseItem::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('item_id', $item->id)
        ->first();

    expect((float) $row->on_order)->toBe(2.0)
        ->and((float) $row->quantity)->toBe(8.0);
});
