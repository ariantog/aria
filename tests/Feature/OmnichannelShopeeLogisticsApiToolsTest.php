<?php

use App\Models\Omnichannel;
use App\Models\Setting;
use App\Models\User;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeLogisticsApiToolsService;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::firstOrCreate(['name' => Omnichannel::getPermissions()['tools'], 'guard_name' => 'web']);

    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.shipping_document_type' => 'NORMAL_AIR_WAYBILL',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 76610113,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );
});

it('denies shopee logistics api tools without omnichannel-tools permission', function () {
    User::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.tools.shopee-logistics-api.index'))
        ->assertForbidden();
});

it('renders shopee logistics api tools page for maintainer', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['tools']);

    $this->actingAs($user)
        ->get(route('omnichannel.tools.shopee-logistics-api.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-shopee-logistics-api-page"', false)
        ->assertSee('get_shipping_parameter', false);
});

it('returns mocked get_shipping_parameter json from tools invoke', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['tools']);

    $orderRef = 'SHOPEE-LOG-API-GET-PARAM';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'message' => '',
            'response' => [
                'info_needed' => ['pickup' => ['address_id']],
                'pickup' => ['address_list' => [['address_id' => 99]]],
            ],
        ]),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.tools.shopee-logistics-api.invoke'), [
            'order_sn' => $orderRef,
            'preset' => ShopeeLogisticsApiToolsService::PRESET_GET_SHIPPING_PARAMETER,
        ])
        ->assertRedirect(route('omnichannel.tools.shopee-logistics-api.index', ['order_sn' => $orderRef]))
        ->assertSessionHas('shopee_logistics_api_result');

    $result = session('shopee_logistics_api_result');
    expect($result['ok'])->toBeTrue()
        ->and($result['preset'])->toBe(ShopeeLogisticsApiToolsService::PRESET_GET_SHIPPING_PARAMETER)
        ->and($result['query']['order_sn'])->toBe($orderRef)
        ->and($result['body']['response']['pickup']['address_list'][0]['address_id'])->toBe(99);
});

it('returns mocked get_shipping_document_parameter json from tools invoke', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['tools']);

    $orderRef = 'SHOPEE-LOG-API-POST-PARAM';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'message' => '',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderRef,
                        'suggest_shipping_document_type' => 'NORMAL_AIR_WAYBILL',
                    ],
                ],
            ],
        ]),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.tools.shopee-logistics-api.invoke'), [
            'order_sn' => $orderRef,
            'preset' => ShopeeLogisticsApiToolsService::PRESET_GET_SHIPPING_DOCUMENT_PARAMETER,
        ])
        ->assertRedirect()
        ->assertSessionHas('shopee_logistics_api_result');

    $result = session('shopee_logistics_api_result');
    expect($result['ok'])->toBeTrue()
        ->and($result['body_sent']['order_list'][0]['order_sn'])->toBe($orderRef)
        ->and($result['body']['response']['result_list'][0]['suggest_shipping_document_type'])->toBe('NORMAL_AIR_WAYBILL');
});

it('surfaces shopee api error fields when decode would fail elsewhere', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['tools']);

    $orderRef = 'SHOPEE-LOG-API-ERR';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => 'logistics.package_number_not_exist',
            'message' => 'package not found',
            'request_id' => 'req-log-1',
        ]),
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.tools.shopee-logistics-api.invoke'), [
            'order_sn' => $orderRef,
            'package_number' => 'BAD-PKG',
            'preset' => ShopeeLogisticsApiToolsService::PRESET_GET_TRACKING_NUMBER,
        ])
        ->assertRedirect()
        ->assertSessionHas('shopee_logistics_api_result');

    $result = session('shopee_logistics_api_result');
    expect($result['ok'])->toBeFalse()
        ->and($result['body']['error'])->toBe('logistics.package_number_not_exist')
        ->and($result['error'])->toContain('package_number_not_exist');
});