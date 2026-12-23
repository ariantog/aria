<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderWarehousePersist;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    config([
        'tiktok_shop.driver' => 'mock',
        'tiktok_shop.enrich_commerce_platform' => false,
        'marketplace.post_sell.enabled' => false,
    ]);
});

it('displays tiktok awb from webhook json when db column is empty and persists tracking', function () {
    $orderRef = 'TT-AWB-WEBHOOK-1';
    $tracking = 'JY2442768540';

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-tt-1',
        'order_status' => 'IN_TRANSIT',
        'tracking_number' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:shop-tt-1:1:'.$orderRef.':tracking',
        'event_type' => '1',
        'shop_ref' => 'shop-tt-1',
        'order_ref' => $orderRef,
        'order_status' => 'IN_TRANSIT',
        'signature_ok' => true,
        'payload' => [
            'data' => [
                'tracking_number' => $tracking,
                'packages' => [
                    ['tracking_number' => $tracking],
                ],
            ],
        ],
        'received_at' => now(),
    ]);

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $this->actingAs($user)
        ->get(route('omnichannel.tiktok.show', $orderRef))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-order-tracking-number"', false)
        ->assertSee($tracking, false);

    expect($order->fresh()->tracking_number)->toBe($tracking);
});

it('displays tokopedia order awb using tiktok storage channel', function () {
    $orderRef = '587938304746423637';
    $tracking = 'TKPD-RESI-9988';

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'tokopedia-shop',
        'commerce_platform' => 'TOKOPEDIA',
        'order_status' => 'IN_TRANSIT',
        'tracking_number' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:tokopedia:'.$orderRef.':tracking',
        'event_type' => '1',
        'shop_ref' => 'tokopedia-shop',
        'order_ref' => $orderRef,
        'commerce_platform' => 'TOKOPEDIA',
        'order_status' => 'IN_TRANSIT',
        'signature_ok' => true,
        'payload' => [
            'data' => [
                'line_items' => [
                    ['tracking_number' => $tracking],
                ],
            ],
        ],
        'received_at' => now(),
    ]);

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $this->actingAs($user)
        ->get(route('omnichannel.tokopedia.show', $orderRef))
        ->assertOk()
        ->assertSee($tracking, false);
});

it('displays shopee awb from shadow json and persists through warehouse apply', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
        $this->markTestSkipped('tracking_number column missing');
    }

    $orderRef = 'SHOPEE-AWB-SHADOW-1';
    $tracking = 'SPX123456789ID';

    $order = MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'SHIPPED',
        'tracking_number' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 76610113,
        'external_order_sn' => $orderRef,
        'channel_status' => 'SHIPPED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'SHIPPED',
                        'package_list' => [
                            ['tracking_number' => $tracking],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $this->actingAs($user)
        ->get(route('omnichannel.shopee.show', $orderRef))
        ->assertOk()
        ->assertSee($tracking, false);

    expect($order->fresh()->tracking_number)->toBe($tracking);

    $payload = [
        'response' => [
            'order_list' => [
                [
                    'order_sn' => $orderRef,
                    'package_list' => [
                        ['tracking_number' => $tracking],
                    ],
                ],
            ],
        ],
    ];
    app(MarketplaceChannelOrderWarehousePersist::class)->applyResolvedFields($order->fresh(), $payload, save: true);
    expect($order->fresh()->tracking_number)->toBe($tracking);
});

it('does not change sell post eligibility when tracking is backfilled on detail view', function () {
    $orderRef = 'TT-AWB-NO-ELIG-1';
    $tracking = 'TRACK-NO-ELIG-1';

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-tt-2',
        'order_status' => 'AWAITING_SHIPMENT',
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
        'tracking_number' => null,
        'awb_printed_at' => null,
        'ready_to_ship_cleared_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $eligibility = app(OmnichannelPostSellEligibility::class);
    $eligibleBefore = $eligibility->isEligibleForPosting($order);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:shop-tt-2:track:'.$orderRef,
        'event_type' => '1',
        'shop_ref' => 'shop-tt-2',
        'order_ref' => $orderRef,
        'order_status' => 'AWAITING_SHIPMENT',
        'signature_ok' => true,
        'payload' => ['data' => ['tracking_number' => $tracking]],
        'received_at' => now(),
    ]);

    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $this->actingAs($user)
        ->get(route('omnichannel.tiktok.show', $orderRef))
        ->assertOk();

    $order->refresh();
    expect($order->tracking_number)->toBe($tracking)
        ->and($order->awb_printed_at)->toBeNull()
        ->and($order->ready_to_ship_cleared_at)->toBeNull()
        ->and($order->ops_bucket_code)->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED)
        ->and($eligibility->isEligibleForPosting($order))->toBe($eligibleBefore);
});
