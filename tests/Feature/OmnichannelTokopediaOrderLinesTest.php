<?php

use App\Models\User;

it('renders tokopedia order detail baris from data-level tiktok api line_items', function (): void {
    config([
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'TOKOPEDIA-DATA-LEVEL-1',
        'shop_ref' => '7495540735365777507',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $admin = User::factory()->create();

    $this->actingAs($admin)
        ->getJson(route('omnichannel.orders.show', ['channel' => 'tiktok', 'orderRef' => 'TOKOPEDIA-DATA-LEVEL-1']))
        ->assertOk()
        ->assertJsonPath('line_summary.0.sku', 'ANKLESTRAP-03-BLACK')
        ->assertJsonPath('line_summary.0.qty', 1);

    $this->actingAs($admin)
        ->get(route('omnichannel.tokopedia.show', ['orderRef' => 'TOKOPEDIA-DATA-LEVEL-1']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-tiktok-line-table"', false)
        ->assertSee('ANKLESTRAP-03-BLACK', false);
});