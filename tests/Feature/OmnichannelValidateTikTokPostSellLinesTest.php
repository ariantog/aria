<?php

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

it('validate command reports strict vs unit-line counts from mocked api', function (): void {
    if (! Schema::hasTable('marketplace_channel_orders')) {
        Artisan::call('migrate', ['--force' => true]);
    }

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => 'VALIDATE-TT-1',
        'shop_ref' => 'shop-1',
        'order_status' => 'IN_TRANSIT',
        'post_sell_shipped' => true,
        'post_sell_kpi_eligible' => true,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $detail = [
        'data' => [
            'orders' => [[
                'line_items' => [[
                    'seller_sku' => 'SKU-VAL',
                    'product_id' => 'P1',
                    'sku_id' => 'S1',
                ]],
            ]],
        ],
    ];

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock) use ($detail): void {
        $mock->shouldReceive('getOrderDetail')->andReturn($detail);
        $mock->shouldReceive('extractFirstOrder')->andReturn($detail['data']['orders'][0]);
    });

    $exit = Artisan::call('omnichannel:validate-tiktok-post-sell-lines', [
        '--order-ref' => 'VALIDATE-TT-1',
    ]);

    expect($exit)->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('VALIDATE-TT-1')
        ->and($output)->toContain('unit-line simulated ON')
        ->and($output)->toContain('explicit qty only');
});