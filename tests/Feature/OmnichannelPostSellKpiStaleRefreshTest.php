<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\OmnichannelPostSellStat;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelSellPostOrderFilter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.dry_run' => false,
        'marketplace.post_sell.gate' => 'shipped',
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
    ]);

    foreach ([
        'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_03_160000_add_post_sell_block_reason_to_marketplace_channel_orders.php',
    ] as $migration) {
        if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')
            && str_contains($migration, '160000')) {
            Artisan::call('migrate', ['--path' => $migration, '--force' => true]);
        } elseif (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible')
            && str_contains($migration, '140000')) {
            Artisan::call('migrate', ['--path' => $migration, '--force' => true]);
        } elseif (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_shipped')
            && str_contains($migration, '120000')) {
            Artisan::call('migrate', ['--path' => $migration, '--force' => true]);
        }
    }
});

it('clears stale post_sell_block_reason when shopee link is saved on item', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $orderRef = 'STALE-BLOCK-LINK-FIX';
    $shopeeItemId = 18512016157;
    $shopeeModelId = 247796010528;

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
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
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 3,
        'on_order' => 0,
    ]);

    $now = now();
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'expected_sell_invoice' => $orderRef,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,

    ]));

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'SHIPPED',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'BAG-16-08-BLACK',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => $shopeeItemId,
                    'shopee_model_id' => $shopeeModelId,
                ],
            ],
        ],
        'last_event_at' => $now,
    ]);

    $staleReason = 'SKU belum terhubung Shopee: model_id '.$shopeeModelId.' (item_id '.$shopeeItemId.').';
    $order->forceFill([
        'post_sell_shipped' => true,
        'post_sell_kpi_eligible' => false,
        'post_sell_kpi_error' => true,
        'post_sell_block_reason' => $staleReason,
        'has_sell_invoice' => false,
    ])->saveQuietly();

    app(\App\Services\Shopee\ShopeeItemLinkApplier::class)->apply(
        $item,
        $shopeeItemId,
        $shopeeModelId,
        prefetchedModels: [
            ['model_id' => $shopeeModelId, 'model_sku' => 'BAG-16-08-BLACK'],
        ],
    );

    $order->refresh();
    $item->refresh();

    expect((int) $item->shopee_item_id)->toBe($shopeeItemId)
        ->and((int) $item->shopee_model_id)->toBe($shopeeModelId)
        ->and($order->post_sell_block_reason)->toBeNull()
        ->and((bool) $order->post_sell_kpi_error)->toBeFalse()
        ->and((bool) $order->post_sell_kpi_eligible)->toBeTrue();

    $presented = app(\App\Services\Marketplace\OmnichannelOrderStockPostPresenter::class)
        ->forOrder($order->fresh(), 'shopee');
    expect($presented['post_sell_block_reason'])->toBeNull();
});

it('clears stale eligible kpi when item marketplace links are saved', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $orderRef = 'STALE-LINK-FIX';
    $shopeeItemId = 6611001;
    $shopeeModelId = 6611002;

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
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
        'code' => 'STALE-SKU',
        'price' => 50000,
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    $now = now();
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,

    ]));

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'SHIPPED',
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'STALE-SKU',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => $shopeeItemId,
                    'shopee_model_id' => $shopeeModelId,
                ],
            ],
        ],
        'last_event_at' => $now,
    ]);

    $order->forceFill([
        'post_sell_shipped' => true,
        'post_sell_kpi_eligible' => true,
        'post_sell_kpi_error' => false,
        'post_sell_block_reason' => null,
        'has_sell_invoice' => false,
    ])->saveQuietly();

    $item->update([
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    $order->refresh();

    expect((bool) $order->post_sell_kpi_eligible)->toBeTrue()
        ->and((bool) $order->post_sell_kpi_error)->toBeFalse()
        ->and($order->post_sell_block_reason)->toBeNull();

    $listQuery = MarketplaceChannelOrder::query()->whereKey($order->id);
    app(OmnichannelSellPostOrderFilter::class)->apply($listQuery, OmnichannelSellPostOrderFilter::FILTER_ELIGIBLE, true);
    expect($listQuery->exists())->toBeTrue();
});

it('moves stale eligible to blocked when shadow lines refresh without sku links', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $orderRef = 'STALE-SHADOW-BLOCK';

    \App\Models\Jubeliosync::create([
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Shopee Test',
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

    $now = now();
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,

    ]));

    $shadow = MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'SHIPPED',
        'line_summary' => ['lines' => []],
        'last_event_at' => $now,
    ]);

    $order->forceFill([
        'post_sell_shipped' => true,
        'post_sell_kpi_eligible' => true,
        'post_sell_kpi_error' => false,
        'post_sell_block_reason' => null,
        'has_sell_invoice' => false,
    ])->saveQuietly();

    $shadow->update([
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'MISSING',
                    'qty' => 1,
                    'amount' => 10000,
                    'shopee_item_id' => 919191,
                    'shopee_model_id' => 929292,
                ],
            ],
        ],
    ]);

    $order->refresh();

    expect((bool) $order->post_sell_kpi_eligible)->toBeFalse()
        ->and((bool) $order->post_sell_kpi_error)->toBeTrue()
        ->and((string) $order->post_sell_block_reason)->not->toBe('');

    $eligibleQuery = MarketplaceChannelOrder::query()->whereKey($order->id);
    app(OmnichannelSellPostOrderFilter::class)->apply($eligibleQuery, OmnichannelSellPostOrderFilter::FILTER_ELIGIBLE, true);
    expect($eligibleQuery->exists())->toBeFalse();
});

it('backfill rebuilds post sell stats snapshot when rows are patched', function () {
    if (! Schema::hasTable('omnichannel_post_sell_stats')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_11_28_210000_create_omnichannel_post_sell_stats_table.php',
            '--force' => true,
        ]);
    }

    $now = now();
    $warehouse = Addrbook::factory()->warehouse()->create();

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BF-STAT-REBUILD',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,

    ]));

    $order->forceFill([
        'post_sell_shipped' => true,
        'post_sell_kpi_eligible' => true,
        'post_sell_kpi_error' => false,
        'has_sell_invoice' => false,
    ])->saveQuietly();

    OmnichannelPostSellStat::query()->updateOrInsert(
        ['id' => OmnichannelPostSellStat::ROW_ID],
        [
            'scope_key' => app(\App\Services\Marketplace\OmnichannelPostSellStatsScope::class)->scopeKey(),
            'posted' => 0,
            'eligible_to_post' => 99,
            'errors' => 0,
            'updated_at' => now()->subHour(),
        ],
    );

    Artisan::call('omnichannel:backfill-post-sell-flags');

    expect(Artisan::output())->toContain('KPI snapshot di-refresh');

    $row = OmnichannelPostSellStat::query()->findOrFail(OmnichannelPostSellStat::ROW_ID);
    $order->refresh();

    expect((int) $row->eligible_to_post)->not->toBe(99)
        ->and((bool) $order->post_sell_kpi_eligible)->toBeFalse()
        ->and((bool) $order->post_sell_kpi_error)->toBeTrue();
});
