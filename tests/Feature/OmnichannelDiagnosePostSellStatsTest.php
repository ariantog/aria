<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => false,
        'marketplace.post_sell.channels' => ['shopee', 'tiktok'],
        'marketplace.post_sell.max_age_days' => 30,
    ]);

    foreach ([
        'database/migrations/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php',
        'database/migrations/2026_11_28_210000_create_omnichannel_post_sell_stats_table.php',
    ] as $migration) {
        Artisan::call('migrate', ['--path' => $migration, '--force' => true]);
    }
});

it('runs diagnose post sell stats and samples eligible rows', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'DIAG-ELIG',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'DIAG-ELIG')->first();
    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'post_sell_shipped' => true,
        'post_sell_kpi_eligible' => true,
        'has_sell_invoice' => false,
    ]);

    Artisan::call('omnichannel:diagnose-post-sell-stats', ['--sample' => 3]);

    $output = Artisan::output();

    expect($output)
        ->toContain('Dashboard snapshot')
        ->and($output)->toContain('Live post_sell_kpi_eligible=true count: 1')
        ->and($output)->toContain('post_sells_enabled');
});