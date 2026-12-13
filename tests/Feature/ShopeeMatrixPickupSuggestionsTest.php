<?php

use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use App\Models\User;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Support\ShopeeAdminOAuthStore;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
    ]);
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_23_160000_install_marketplace_warehouse_syncs_table.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_13_100000_install_shopee_pickup_address_mappings_table.php']);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee',
            'name' => 'Shopee Admin OAuth',
            'value' => ShopeeAdminOAuthStore::mergeShopAuthorization(['shop_id' => 600100], 600100, [
                'access_token' => 'tok',
                'refresh_token' => 'ref',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ]),
        ]
    );
});

function grantShopeeStockSync(User $user): void
{
    $user->givePermissionTo('shopee-stock-sync');
}

it('returns pickup suggestions json for shopee matrix shop', function () {
    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_warehouse_filter_config*' => Http::response([
            'error' => '',
            'response' => [
                'warehouse_filters' => [
                    [
                        'product_location_id' => 'LOC-A',
                        'address_id' => 9001,
                        'address' => 'Alamat A',
                    ],
                ],
            ],
        ]),
    ]);

    $shopRef = '600100';
    $row = MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_location_id' => 'LOC-A',
        'platform_warehouse_id' => '1',
        'warehouse_id' => 0,
    ]);

    $user = User::factory()->create();
    grantShopeeStockSync($user);

    $this->actingAs($user)
        ->getJson(route('marketplace.warehouse-sync.shopee.pickup-suggestions', ['shopRef' => $shopRef]))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('rows.0.matrix_row_id', $row->id)
        ->assertJsonPath('rows.0.suggestion.address_id', 9001);
});

it('returns sample order pickup address_list without shipping', function () {
    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'pickup' => [
                    'address_list' => [
                        [
                            'address_id' => 55,
                            'address' => 'Pickup BSD',
                            'address_flag' => ['pickup_address', 'current_address'],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $user = User::factory()->create();
    grantShopeeStockSync($user);

    $shopRef = '600100';
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_location_id' => 'X',
        'platform_warehouse_id' => '1',
        'warehouse_id' => 0,
    ]);

    $this->actingAs($user)
        ->getJson(route('marketplace.warehouse-sync.shopee.sample-order-pickup', [
            'shopRef' => $shopRef,
            'order_sn' => 'ORD-SAMPLE-1',
        ]))
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('address_list.0.address_id', 55);

    Http::assertSent(fn ($request) => ! str_contains($request->url(), 'ship_order'));
});

it('renders shopee matrix pickup helper controls', function () {
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '600100',
        'platform_location_id' => 'LOC',
        'platform_warehouse_id' => '1',
        'warehouse_id' => 0,
    ]);

    $user = User::factory()->create();
    grantShopeeStockSync($user);

    $this->actingAs($user)
        ->get(route('marketplace.warehouse-sync.matrix', ['channel' => 'shopee', 'shopRef' => '600100']))
        ->assertOk()
        ->assertSee('data-testid="shopee-matrix-load-pickup-suggestions"', false)
        ->assertSee('data-testid="shopee-matrix-sample-order-sn"', false);
});