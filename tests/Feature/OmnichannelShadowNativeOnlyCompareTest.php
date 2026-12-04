<?php

use App\Models\MarketplaceOrderShadow;
use App\Services\Marketplace\OmnichannelJubelioCutoverGate;
use App\Services\Marketplace\ShopeeJubelioShadowComparer;
use Mockery\MockInterface;

it('returns native_only when cutover stops jubelio queue and no jubelio row', function () {
    $result = app(ShopeeJubelioShadowComparer::class)->compare('NATIVESHAD1', 'SHIPPED');

    expect($result['compare_status'])->toBe(MarketplaceOrderShadow::COMPARE_NATIVE_ONLY)
        ->and($result['compare_note'])->toBe('Native omnichannel — antrean Jubelio tidak digunakan');
});

it('returns jubelio_missing when cutover gate would still feed queue and no jubelio row', function () {
    $this->mock(OmnichannelJubelioCutoverGate::class, function (MockInterface $mock) {
        $mock->shouldReceive('stopFeedingJubelioQueue')->andReturn(false);
        $mock->shouldReceive('jubelioShouldSkipNativeMarketplaceSell')->andReturn(false)->byDefault();
        $mock->shouldReceive('isNativeMarketplaceInvoice')->andReturn(false)->byDefault();
    });

    $result = app(ShopeeJubelioShadowComparer::class)->compare('MISSJUBSH1', 'SHIPPED');

    expect($result['compare_status'])->toBe(MarketplaceOrderShadow::COMPARE_JUBELIO_MISSING)
        ->and($result['compare_note'])->toContain('jubelioorders');
});

it('renders native_only shadow detail without jubelio error copy', function () {
    $user = \App\Models\User::factory()->create();

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'NATIVEDET1',
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'compare_note' => 'Native omnichannel — antrean Jubelio tidak digunakan',
        'line_summary' => ['line_count' => 0, 'lines' => []],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    ['order_sn' => 'NATIVEDET1', 'order_status' => 'SHIPPED', 'item_list' => []],
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.shopee.show', 'NATIVEDET1'))
        ->assertOk()
        ->assertSee('Native only', false)
        ->assertSee('Posting native', false)
        ->assertSee('antrean', false)
        ->assertDontSee('Belum ada baris jubelioorders yang cocok', false);
});