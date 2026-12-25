<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
use App\Services\Marketplace\OmnichannelPostSellStatsClassifier;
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

function seedKpiPostableOrder(string $orderRef = 'KPI-POSTABLE'): MarketplaceChannelOrder
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $item = Item::factory()->create([
        'code' => 'KPI-SKU-'.$orderRef,
        'price' => 50000,
        'shopee_item_id' => 88011,
        'shopee_model_id' => 99011,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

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

    MarketplaceOrderShadow::query()->updateOrCreate(
        [
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $orderRef,
        ],
        [
            'shop_id' => 9001,
            'channel_status' => 'SHIPPED',
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => 'KPI-SKU-'.$orderRef,
                        'qty' => 1,
                        'amount' => 50000,
                        'shopee_item_id' => (int) $item->shopee_item_id,
                        'shopee_model_id' => (int) $item->shopee_model_id,
                    ],
                ],
            ],
            'last_event_at' => $now,
        ],
    );

    $order->save();

    return $order->fresh();
}

it('kpi flags mark missing lines as error not eligible', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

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

    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'KPI-NO-LINES',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]));

    $flags = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrder($order);

    expect($flags['post_sell_kpi_eligible'])->toBeFalse()
        ->and($flags['post_sell_kpi_error'])->toBeTrue()
        ->and($flags['post_sell_block_reason'] ?? '')->toContain('Baris item tidak ditemukan');

    $classifier = app(OmnichannelPostSellStatsClassifier::class);
    expect($classifier->classify($order))->toBe(OmnichannelPostSellStatsClassifier::BUCKET_ERROR);
});

it('kpi flags eligible only when poster gates pass', function () {
    $order = seedKpiPostableOrder('KPI-OK');

    $flags = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrder($order);

    expect($flags['post_sell_kpi_eligible'])->toBeTrue()
        ->and($flags['post_sell_kpi_error'])->toBeFalse()
        ->and($flags['post_sell_block_reason'] ?? null)->toBeNull();
});

it('kpi flags error for unlinked shopee sku', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();
    $orderRef = 'KPI-UNLINK';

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
                    'sku' => 'MISSING-SKU',
                    'qty' => 1,
                    'amount' => 10000,
                    'shopee_item_id' => 77777,
                    'shopee_model_id' => 88888,
                ],
            ],
        ],
        'last_event_at' => $now,
    ]);

    $flags = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrder($order);

    expect($flags['post_sell_kpi_eligible'])->toBeFalse()
        ->and($flags['post_sell_kpi_error'])->toBeTrue();
});

it('kpi flags error when stock insufficient', function () {
    $order = seedKpiPostableOrder('KPI-STOCK');
    $warehouseId = (int) $order->aria_warehouse_id;

    WarehouseItem::query()
        ->where('warehouse_id', $warehouseId)
        ->update(['quantity' => 0]);

    $flags = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrder($order->fresh());

    expect($flags['post_sell_kpi_eligible'])->toBeFalse()
        ->and($flags['post_sell_kpi_error'])->toBeTrue()
        ->and($flags['post_sell_block_reason'] ?? '')->toContain('Stok tidak cukup');
});

it('kpi flags neutral when sell invoice exists but flags stale', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'KPI-STALE-TXN',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => (string) $order->expected_sell_invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    $flags = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrderBackfill(
        $order,
        false,
        false,
        false,
    );

    expect($flags['post_sell_kpi_eligible'])->toBeFalse()
        ->and($flags['post_sell_kpi_error'])->toBeFalse()
        ->and($flags['post_sell_block_reason'] ?? null)->toBeNull();
});

it('blocked list excludes order after refresh when sell txn exists but kpi error was stale', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    $now = now();
    $orderRef = 'KPI-STALE-ERR-LIST';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
        'post_sell_shipped' => true,
        'has_sell_invoice' => false,
        'post_sell_kpi_eligible' => false,
        'post_sell_kpi_error' => true,
        'post_sell_block_reason' => 'Transaction sudah ada.',
    ]);

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => (string) $order->expected_sell_invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    app(OmnichannelPostSellOrderFlagsRefresher::class)->refreshOrder($order->fresh());

    $blockedQuery = MarketplaceChannelOrder::query()->where('order_ref', $orderRef);
    app(OmnichannelSellPostOrderFilter::class)->applyBlockedDenormalized($blockedQuery, includeShippedScope: true);
    $blockedIds = $blockedQuery->pluck('id')->all();

    expect($blockedIds)->toBeEmpty();

    $order->refresh();
    expect($order->post_sell_kpi_error)->toBeFalse()
        ->and($order->has_sell_invoice)->toBeTrue()
        ->and($order->post_sell_block_reason)->toBeNull();
});
