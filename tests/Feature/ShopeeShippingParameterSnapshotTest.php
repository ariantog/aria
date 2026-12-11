<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\Setting;
use App\Models\User;
use App\Services\Marketplace\ShopeeShippingParameterSnapshot;
use App\Models\Omnichannel;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeShippingDocumentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
        'services.shopee_admin.shipping_document_type' => 'NORMAL_AIR_WAYBILL',
        'services.shopee_admin.awb_tracking_wait_seconds' => 1,
        'services.shopee_admin.awb_document_poll_seconds' => 30,
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 100,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );
});

it('has guarded shopee_shipping_parameter_snapshot column on marketplace_channel_orders', function () {
    expect(Schema::hasTable('marketplace_channel_orders'))->toBeTrue()
        ->and(Schema::hasColumn('marketplace_channel_orders', 'shopee_shipping_parameter_snapshot'))->toBeTrue();
});

it('persists shipping parameter snapshot during minta awb arrange before ship_order', function () {
    $orderSn = 'SHOPEE-SNAPSHOT-ARRANGE';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'PROCESSED',
                        'tracking_number' => '',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'info_needed' => [
                    'pickup' => ['address_id', 'pickup_time_id'],
                ],
                'pickup' => [
                    'address_list' => [
                        [
                            'address_id' => 424242,
                            'time_slot_list' => [
                                ['pickup_time_id' => 'slot-snapshot'],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response([
            'error' => '',
            'response' => [],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPX-SNAPSHOT'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 snapshot-test',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    app(ShopeeShippingDocumentService::class)->prepareShippingDocumentsForShop(100, [$orderSn]);

    $order = MarketplaceChannelOrder::query()
        ->where('channel', 'shopee')
        ->where('order_ref', $orderSn)
        ->first();

    $entry = app(ShopeeShippingParameterSnapshot::class)->entryForPackage(
        $order?->shopee_shipping_parameter_snapshot,
        null,
    );

    expect($entry)->not->toBeNull()
        ->and($entry['captured_via'])->toBe('arrange')
        ->and($entry['query'])->toBe(['order_sn' => $orderSn])
        ->and($entry['aria_ship_order_body']['pickup']['address_id'])->toBe(424242)
        ->and($entry['aria_ship_order_body']['pickup']['pickup_time_id'])->toBe('slot-snapshot');
});

it('shows saved shipping parameter banner on shopee order detail for superadmin', function () {
    $orderRef = 'SHOPEE-SNAPSHOT-PANEL';
    $capturedAt = now()->toIso8601String();

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'shopee_shipping_parameter_snapshot' => [
            'packages' => [
                ShopeeShippingParameterSnapshot::PACKAGE_KEY_UNSPLIT => [
                    'captured_at' => $capturedAt,
                    'captured_via' => 'arrange',
                    'package_number' => null,
                    'query' => ['order_sn' => $orderRef],
                    'response' => ['error' => '', 'response' => ['info_needed' => []]],
                    'aria_ship_order_body' => ['order_sn' => $orderRef, 'dropoff' => new \stdClass],
                ],
            ],
        ],
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'shop_id' => 76610113,
        'last_push_code' => 3,
        'last_event_at' => now(),
    ]);

    $superadmin = User::factory()->create(['id' => 1]);
    $superadmin->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $this->actingAs($superadmin)
        ->get(route('omnichannel.shopee.show', ['ordersn' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-shopee-shipping-parameter-saved-banner"', false)
        ->assertSee('Tersimpan di Aria', false)
        ->assertSee($capturedAt, false);
});