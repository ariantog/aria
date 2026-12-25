<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellOrderFlagsRefresher;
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

    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_block_reason')) {
        Artisan::call('migrate', [
            '--path' => 'database/migrations/2026_12_03_160000_add_post_sell_block_reason_to_marketplace_channel_orders.php',
            '--force' => true,
        ]);
    }
});

it('refreshes tokopedia order post flags via resolved pending line after secondary etalase link', function () {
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

    \App\Models\WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'quantity' => 10,
        'on_order' => 0,
    ]);

    \App\Models\Jubeliosync::create([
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

    $orderRef = '587597445129077976';
    $order = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => now()->subHour(),
        'post_sell_block_reason' => 'Item tidak ditemukan untuk tiktok_shop_sku_id 1731317803947230727.',

    ]));

    MarketplaceOnOrderPendingLine::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'aria_warehouse_id' => $warehouse->id,
        'tiktok_shop_product_id' => '1731162595051210247',
        'tiktok_shop_sku_id' => '1731317803947230727',
        'seller_sku' => 'ANKLESTRAP-03-BLACK',
        'qty' => 1,
        'item_id' => (int) $item->id,
        'resolved_at' => now()->subMinutes(30),
    ]);

    $updated = app(OmnichannelPostSellOrderFlagsRefresher::class)
        ->refreshOrdersAffectedByItemLinkChange($item->fresh(), ['tiktok_shop_sku_id']);

    expect($updated)->toBeGreaterThanOrEqual(1);

    $fresh = $order->fresh();
    expect($fresh->post_sell_block_reason)->toBeNull();
});
