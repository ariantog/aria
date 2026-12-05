<?php

use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->user = User::factory()->create(['id' => 1]);

    if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_05_180000_add_awb_scan_columns_to_marketplace_channel_orders.php',
        ]);
    }
});

it('filters current orders by normalized tracking number', function () {
    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'TRACK-FILTER-HIT',
        'order_status' => 'AWAITING_COLLECTION',
        'tracking_number' => 'TG 3599-572608',
        'last_event_at' => now()->subMonth(),
        'first_received_at' => now()->subMonth(),
        'marketplace_ordered_at' => now()->subMonth(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'TRACK-FILTER-MISS',
        'order_status' => 'READY_TO_SHIP',
        'tracking_number' => 'SPX-OTHER-999',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $request = Request::create('/omnichannel/orders', 'GET', [
        'view' => 'orders',
        'ops_bucket' => 'all',
        'tracking' => 'TG3599572608',
        'date_from' => now()->subDays(3)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);
    $filters = $inbox->parseFilters($request);
    $refs = $inbox->ordersQuery($filters, $this->user)->pluck('order_ref')->all();

    expect($refs)->toContain('TRACK-FILTER-HIT')
        ->and($refs)->not->toContain('TRACK-FILTER-MISS');
});