<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\ShopeePostShipReturnDetector;

it('passes return gate for COMPLETED shopee order when detail has return_requested_qty', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'COMPLETED-RETURN-1',
        'order_status' => 'COMPLETED',
        'shop_ref' => '501',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now()->subDay(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'COMPLETED-RETURN-1',
        'shop_id' => 501,
        'channel_status' => 'COMPLETED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'COMPLETED-RETURN-1',
                        'order_status' => 'COMPLETED',
                        'item_list' => [
                            ['model_sku' => 'X', 'return_requested_qty' => 1],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $detector = app(ShopeePostShipReturnDetector::class);
    $eligibility = app(OmnichannelPostReturnEligibility::class);

    expect($detector->orderHasPostShipReturnSignal($order))->toBeTrue()
        ->and($eligibility->passesReturnGate($order))->toBeTrue();
});

it('does not pass return gate for COMPLETED shopee without return detail fields', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'COMPLETED-CLEAN-1',
        'order_status' => 'COMPLETED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'COMPLETED-CLEAN-1',
        'channel_status' => 'COMPLETED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'COMPLETED-CLEAN-1',
                        'order_status' => 'COMPLETED',
                        'item_list' => [
                            ['model_sku' => 'X', 'model_quantity_purchased' => 1],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    expect(app(OmnichannelPostReturnEligibility::class)->passesReturnGate($order))->toBeFalse();
});