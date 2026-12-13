<?php

uses(Tests\TestCase::class);

use App\Models\MarketplaceWarehouseSync;
use App\Services\Shopee\ShopeeWarehouseFilterConfigService;

beforeEach(function () {
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_23_160000_install_marketplace_warehouse_syncs_table.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_13_100000_install_shopee_pickup_address_mappings_table.php']);
});

it('matches filter row to matrix platform_location_id case-insensitively', function () {
    $api = Mockery::mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class);
    $api->shouldReceive('hasShopAuthorizationFor')->with(100)->andReturn(true);
    $api->shouldReceive('shopApiGet')->once()->andReturn(new \Illuminate\Http\Client\Response(
        new \GuzzleHttp\Psr7\Response(200, [], json_encode([
            'error' => '',
            'response' => [
                'warehouse_filters' => [
                    [
                        'product_location_id' => 'idw',
                        'address_id' => 42,
                        'address' => 'Jl. Contoh 1',
                        'warehouse_name' => 'WTC',
                    ],
                ],
            ],
        ]))
    ));
    $api->shouldReceive('decodeShopResponse')->once()->andReturnUsing(fn ($response) => $response->json());

    $service = new ShopeeWarehouseFilterConfigService($api);

    $row = MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '100',
        'platform_location_id' => 'IDW',
        'platform_warehouse_id' => '9',
        'warehouse_id' => 0,
    ]);

  $suggestions = $service->matrixRowSuggestions(100, collect([$row]));

    expect($suggestions)->toHaveCount(1)
        ->and($suggestions[0]['suggestion']['address_id'])->toBe(42)
        ->and($suggestions[0]['suggestion']['address'])->toBe('Jl. Contoh 1');
});

it('returns null suggestion when platform_location_id missing from filters', function () {
    $api = Mockery::mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class);
    $api->shouldReceive('hasShopAuthorizationFor')->with(100)->andReturn(true);
    $api->shouldReceive('shopApiGet')->once()->andReturn(new \Illuminate\Http\Client\Response(
        new \GuzzleHttp\Psr7\Response(200, [], '{"error":"","response":{"warehouse_filters":[]}}')
    ));
    $api->shouldReceive('decodeShopResponse')->once()->andReturnUsing(fn ($response) => $response->json());

    $service = new ShopeeWarehouseFilterConfigService($api);

    $row = MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '100',
        'platform_location_id' => 'UNKNOWN',
        'platform_warehouse_id' => '9',
        'warehouse_id' => 0,
    ]);

    $suggestions = $service->matrixRowSuggestions(100, collect([$row]));

    expect($suggestions[0]['suggestion'])->toBeNull();
});