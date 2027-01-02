<?php

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.max_age_days' => 30,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);
});

it('backfill dry run prints chunk progress without writing', function () {
    $now = now();
    createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BF-DRY-1',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
        'post_sell_shipped' => false,

    ]));

    $order = MarketplaceChannelOrder::query()->where('order_ref', 'BF-DRY-1')->firstOrFail();
    $order->forceFill([
        'post_sell_kpi_eligible' => true,
        'post_sell_kpi_error' => false,
        'post_sell_shipped' => true,
        'ops_bucket_code' => 'unprocessed',
    ])->saveQuietly();
    $before = $order->fresh()->only([
        'post_sell_shipped',
        'post_sell_kpi_error',
        'ops_bucket_code',
        'has_sell_invoice',
    ]);

    $exit = Artisan::call('omnichannel:backfill-post-sell-flags', ['--dry-run' => true]);
    $output = Artisan::output();

    $after = $order->fresh()->only([
        'post_sell_shipped',
        'post_sell_kpi_error',
        'ops_bucket_code',
        'has_sell_invoice',
    ]);

    expect($exit)->toBe(0)
        ->and($output)->toContain('Dry-run')
        ->and($output)->toContain('chunk id')
        ->and($output)->toContain('scanned=')
        ->and($output)->not->toContain('KPI snapshot di-refresh')
        ->and($after)->toBe($before);
});

it('backfill window limits to post sell rolling window', function () {
    $recent = now();
    $stale = now()->subDays(45);

    $inWindow = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BF-WIN',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $recent,
        'first_received_at' => $recent,
        'marketplace_ordered_at' => $recent,
        'post_sell_shipped' => false,
        'post_sell_kpi_error' => false,

    ]));

    $outOfWindow = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BF-OLD',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $stale,
        'first_received_at' => $stale,
        'marketplace_ordered_at' => $stale,
        'post_sell_shipped' => false,
        'post_sell_kpi_error' => false,

    ]));

    // Stored flags that the command would correct if it looked at the order.
    foreach ([$inWindow, $outOfWindow] as $order) {
        $order->forceFill(['post_sell_shipped' => false, 'post_sell_kpi_error' => false])->saveQuietly();
    }

    Artisan::call('omnichannel:backfill-post-sell-flags', ['--window' => true]);

    $inWindow->refresh();
    $outOfWindow->refresh();

    // --window is a lighter scan of recent orders; it is not what decides whether an old order posts.
    expect((bool) $inWindow->post_sell_shipped)->toBeTrue()
        ->and((bool) $inWindow->post_sell_kpi_error)->toBeTrue()
        ->and((bool) $outOfWindow->post_sell_shipped)->toBeFalse()
        ->and((bool) $outOfWindow->post_sell_kpi_error)->toBeFalse();
});

it('backfill default only scans post_sell_kpi_eligible rows', function () {
    $recent = now();

    $eligibleStale = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BF-ELIG',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $recent,
        'first_received_at' => $recent,
        'marketplace_ordered_at' => $recent,

    ]));
    $eligibleStale->forceFill([
        'post_sell_kpi_eligible' => true,
        'post_sell_kpi_error' => false,
        'post_sell_shipped' => true,
        'has_sell_invoice' => false,
    ])->saveQuietly();

    $notEligible = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BF-NOT-ELIG',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $recent,
        'first_received_at' => $recent,
        'marketplace_ordered_at' => $recent,

    ]));
    $notEligible->forceFill([
        'post_sell_kpi_eligible' => false,
        'post_sell_kpi_error' => false,
        'post_sell_shipped' => false,
    ])->saveQuietly();

    Artisan::call('omnichannel:backfill-post-sell-flags');

    $eligibleStale->refresh();
    $notEligible->refresh();

    expect((bool) $eligibleStale->post_sell_kpi_eligible)->toBeFalse()
        ->and((bool) $eligibleStale->post_sell_kpi_error)->toBeTrue()
        ->and((bool) $notEligible->post_sell_shipped)->toBeFalse()
        ->and((bool) $notEligible->post_sell_kpi_error)->toBeFalse();
});

it('backfill all scans historical rows outside rolling window', function () {
    $stale = now()->subDays(45);

    $outOfWindow = createMarketplaceChannelOrder(omnichannelSiapKirimSellPostExtras([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BF-ALL',
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => 0,
        'posted_transaction_id' => 0,
        'last_event_at' => $stale,
        'first_received_at' => $stale,
        'marketplace_ordered_at' => $stale,

    ]));

    $outOfWindow->forceFill([
        'post_sell_shipped' => false,
        'post_sell_kpi_error' => false,
        'ops_bucket_code' => 'unprocessed',
    ])->saveQuietly();

    Artisan::call('omnichannel:backfill-post-sell-flags', ['--all' => true]);

    // 45 days old and handed to the courier: still in the post-sell lifecycle (no age limit), and blocked
    // only by its real problem, the missing gudang.
    $outOfWindow->refresh();
    expect((bool) $outOfWindow->post_sell_shipped)->toBeTrue()
        ->and((bool) $outOfWindow->post_sell_kpi_error)->toBeTrue()
        ->and($outOfWindow->post_sell_block_reason)->toBe('Gudang belum dipetakan.')
        ->and($outOfWindow->ops_bucket_code)->toBe('ready_to_ship');
});
