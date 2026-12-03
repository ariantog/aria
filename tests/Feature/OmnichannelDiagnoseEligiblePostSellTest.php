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
    ] as $migration) {
        Artisan::call('migrate', ['--path' => $migration, '--force' => true]);
    }
});

it('diagnoses eligible rows with master post sell disabled', function () {
    $warehouse = Addrbook::factory()->warehouse()->create();
    $now = now();

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'ELIG-STUCK-1',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => 'SP-ELIG-STUCK-1',
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'ELIG-STUCK-1')->first();
    MarketplaceChannelOrder::query()->whereKey($order->id)->update([
        'post_sell_shipped' => true,
        'post_sell_kpi_eligible' => true,
        'has_sell_invoice' => false,
    ]);

    Artisan::call('omnichannel:diagnose-eligible-post-sell');
    $output = Artisan::output();

    expect($output)
        ->toContain('post_sell_kpi_eligible=true')
        ->and($output)->toContain('ELIG-STUCK-1')
        ->and($output)->toContain('Native post-sell disabled')
        ->and($output)->toContain('Summary by reason');
});

it('emits json summary for eligible diagnose command', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'post_sell_kpi_eligible')) {
        $this->markTestSkipped('KPI columns missing');
    }

    config(['marketplace.post_sell.enabled' => false]);

    Artisan::call('omnichannel:diagnose-eligible-post-sell', ['--json' => true]);

    expect(Artisan::output())->toContain('summary_by_reason');
});