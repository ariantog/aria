<?php

use App\Models\User;
use App\Support\OmnichannelChannelOrderDetailUrl;

it('builds canonical channel detail page urls', function () {
    expect(OmnichannelChannelOrderDetailUrl::pageUrl('shopee', 'SP-REF-1'))
        ->toBe(route('omnichannel.shopee.show', ['ordersn' => 'SP-REF-1']))
        ->and(OmnichannelChannelOrderDetailUrl::pageUrl('tiktok', 'TT-REF-1'))
        ->toBe(route('omnichannel.tiktok.show', ['orderRef' => 'TT-REF-1']))
        ->and(OmnichannelChannelOrderDetailUrl::pageUrl('tiktok', 'TK-REF-1', 'TOKOPEDIA'))
        ->toBe(route('omnichannel.tokopedia.show', ['orderRef' => 'TK-REF-1']));
});

it('links order_ref on current orders list to full channel detail page', function () {
    $admin = User::factory()->create();

    $shopeeRef = 'LIST-LINK-SHOPEE-1';
    $shopeeOrder = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $shopeeRef,
        'shop_ref' => '100',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $tiktokRef = 'LIST-LINK-TT-1';
    $tiktokOrder = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $tiktokRef,
        'shop_ref' => '200',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $tokopediaRef = 'LIST-LINK-TKPD-1';
    $tokopediaOrder = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $tokopediaRef,
        'commerce_platform' => 'TOKOPEDIA',
        'shop_ref' => '300',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $html = $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => $shopeeRef]))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="omnichannel-order-ref-link-'.$shopeeOrder->id.'"')
        ->and($html)->toContain('href="'.route('omnichannel.shopee.show', ['ordersn' => $shopeeRef]).'"');

    $tiktokHtml = $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => $tiktokRef]))
        ->assertOk()
        ->getContent();

    expect($tiktokHtml)->toContain('data-testid="omnichannel-order-ref-link-'.$tiktokOrder->id.'"')
        ->and($tiktokHtml)->toContain('href="'.route('omnichannel.tiktok.show', ['orderRef' => $tiktokRef]).'"');

    $tokopediaHtml = $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => $tokopediaRef]))
        ->assertOk()
        ->getContent();

    expect($tokopediaHtml)->toContain('data-testid="omnichannel-order-ref-link-'.$tokopediaOrder->id.'"')
        ->and($tokopediaHtml)->toContain('href="'.route('omnichannel.tokopedia.show', ['orderRef' => $tokopediaRef]).'"');
});