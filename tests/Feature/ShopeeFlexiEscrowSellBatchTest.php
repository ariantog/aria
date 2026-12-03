<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\ShopeeFlexiShop;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\ShopeeFlexiEscrowSellPoster;
use Illuminate\Support\Facades\Schema;

it('no-ops batch when SHOPEE_FLEXI_AUTO_POST_ESCROW_SELL is false', function () {
    config(['marketplace.flexi.auto_post_escrow_sell' => false]);

    ShopeeFlexiShop::query()->create([
        'shop_id' => 9999,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'SHOULD-NOT-RUN',
        'shop_ref' => '9999',
        'order_status' => 'COMPLETED',
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $poster = Mockery::mock(ShopeeFlexiEscrowSellPoster::class);
    $poster->shouldReceive('enabled')->andReturn(false);
    $poster->shouldNotReceive('postIfEligible');
    app()->instance(ShopeeFlexiEscrowSellPoster::class, $poster);

    $this->artisan('shopee:flexi-post-escrow-sells')
        ->assertSuccessful()
        ->expectsOutputToContain('SHOPEE_FLEXI_AUTO_POST_ESCROW_SELL=false');
});

it('batch scans completed flexi shadow row and calls escrow sell poster', function () {
    if (! Schema::hasTable('shopee_flexi_shops') || ! Schema::hasTable('marketplace_channel_orders')) {
        $this->markTestSkipped('required tables missing');
    }

    config(['marketplace.flexi.auto_post_escrow_sell' => true]);

    ShopeeFlexiShop::query()->create([
        'shop_id' => 8888,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'BATCH-ESCROW-001',
        'shop_ref' => '8888',
        'order_status' => 'COMPLETED',
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
        'posted_transaction_id' => 0,
        'has_sell_invoice' => false,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'OLD-SKIP',
        'shop_ref' => '8888',
        'order_status' => 'COMPLETED',
        'posted_transaction_id' => 0,
        'last_event_at' => now()->subDays(60),
        'first_received_at' => now()->subDays(60),
        'marketplace_ordered_at' => now()->subDays(60),
    ]);

    $poster = Mockery::mock(ShopeeFlexiEscrowSellPoster::class);
    $poster->shouldReceive('enabled')->andReturn(true);
    $poster->shouldReceive('postIfEligible')
        ->once()
        ->with(8888, 'BATCH-ESCROW-001')
        ->andReturn([
            'posted' => true,
            'skipped' => false,
            'transaction_id' => 42,
            'error' => null,
        ]);
    app()->instance(ShopeeFlexiEscrowSellPoster::class, $poster);

    $this->artisan('shopee:flexi-post-escrow-sells')
        ->assertSuccessful()
        ->expectsOutputToContain('posted=1');

    expect(MarketplaceChannelOrder::query()->where('order_ref', 'OLD-SKIP')->exists())->toBeTrue();
});