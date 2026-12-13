<?php

uses(Tests\TestCase::class);

use App\Models\MarketplaceWarehouseSync;
use App\Services\Shopee\ShopeeShipOrderPickupAddressResolver;
use App\Services\Shopee\ShopeeWarehouseFilterConfigService;
use App\Services\Shopee\ShopeeShipOrderPickupHints;
use App\Services\Shopee\ShopeeShipOrderPayloadBuilder;

beforeEach(function () {
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_23_160000_install_marketplace_warehouse_syncs_table.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_13_100000_install_shopee_pickup_address_mappings_table.php']);
});

it('prefers explicit pickup_address_id on marketplace warehouse sync row over filter config', function () {
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '100',
        'shop_name' => 'Test',
        'platform_location_id' => 'IDW',
        'platform_warehouse_id' => 'wh-1',
        'warehouse_id' => 5,
        'pickup_address_id' => 333,
    ]);

    $api = Mockery::mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class);
    $api->shouldReceive('shopApiGet')->never();
    $api->shouldReceive('decodeShopResponse')->never();

    $resolver = new ShopeeShipOrderPickupAddressResolver(new ShopeeWarehouseFilterConfigService($api));
    $builder = new ShopeeShipOrderPayloadBuilder($resolver);

    $parameters = [
        'response' => [
            'info_needed' => ['pickup' => ['address_id', 'pickup_time_id']],
            'pickup' => [
                'address_list' => [
                    [
                        'address_id' => 111,
                        'time_slot_list' => [['pickup_time_id' => 't-filter']],
                    ],
                    [
                        'address_id' => 333,
                        'time_slot_list' => [['pickup_time_id' => 't-explicit']],
                    ],
                ],
            ],
        ],
    ];

    $hints = new ShopeeShipOrderPickupHints('IDW', 5, '100');
    $body = $builder->fromShippingParameter('ORD-EX', null, $parameters, 100, $hints);

    expect($body)->not->toBeNull()
        ->and($body['pickup']['address_id'])->toBe(333)
        ->and($body['pickup']['pickup_time_id'])->toBe('t-explicit');
});

it('falls back to filter config when marketplace sync pickup_address_id is unset', function () {
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => '100',
        'platform_location_id' => 'IDW',
        'platform_warehouse_id' => 'wh-1',
        'warehouse_id' => 5,
        'pickup_address_id' => null,
    ]);

    $api = Mockery::mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class);
    $api->shouldReceive('hasShopAuthorizationFor')->with(100)->andReturn(true);
    $api->shouldReceive('shopApiGet')
        ->once()
        ->with('/api/v2/order/get_warehouse_filter_config', [], 100)
        ->andReturn(new \Illuminate\Http\Client\Response(
            new \GuzzleHttp\Psr7\Response(200, [], json_encode([
                'error' => '',
                'response' => [
                    'warehouse_filters' => [
                        ['product_location_id' => 'IDW', 'address_id' => 111],
                    ],
                ],
            ]))
        ));
    $api->shouldReceive('decodeShopResponse')
        ->once()
        ->andReturnUsing(fn ($response) => $response->json());

    $resolver = new ShopeeShipOrderPickupAddressResolver(new ShopeeWarehouseFilterConfigService($api));
    $builder = new ShopeeShipOrderPayloadBuilder($resolver);

    $parameters = [
        'response' => [
            'info_needed' => ['pickup' => ['address_id', 'pickup_time_id']],
            'pickup' => [
                'address_list' => [
                    [
                        'address_id' => 222,
                        'time_slot_list' => [['pickup_time_id' => 't-other']],
                    ],
                    [
                        'address_id' => 111,
                        'time_slot_list' => [['pickup_time_id' => 't-wtc']],
                    ],
                ],
            ],
        ],
    ];

    $hints = new ShopeeShipOrderPickupHints('IDW', 5, '100');
    $body = $builder->fromShippingParameter('ORD-FB', null, $parameters, 100, $hints);

    expect($body['pickup']['address_id'])->toBe(111)
        ->and($body['pickup']['pickup_time_id'])->toBe('t-wtc');
});

it('selects pickup address_id mapped to fulfilment product_location_id', function () {
    $api = Mockery::mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class);
    $api->shouldReceive('hasShopAuthorizationFor')->with(100)->andReturn(true);
    $api->shouldReceive('shopApiGet')
        ->once()
        ->with('/api/v2/order/get_warehouse_filter_config', [], 100)
        ->andReturn(new \Illuminate\Http\Client\Response(
            new \GuzzleHttp\Psr7\Response(200, [], json_encode([
                'error' => '',
                'response' => [
                    'warehouse_filters' => [
                        ['product_location_id' => 'IDW', 'address_id' => 111],
                        ['product_location_id' => 'IDA', 'address_id' => 222],
                    ],
                ],
            ]))
        ));
    $api->shouldReceive('decodeShopResponse')
        ->once()
        ->andReturnUsing(fn ($response) => $response->json());

    $resolver = new ShopeeShipOrderPickupAddressResolver(new ShopeeWarehouseFilterConfigService($api));
    $builder = new ShopeeShipOrderPayloadBuilder($resolver);

    $parameters = [
        'response' => [
            'info_needed' => ['pickup' => ['address_id', 'pickup_time_id']],
            'pickup' => [
                'address_list' => [
                    [
                        'address_id' => 222,
                        'time_slot_list' => [['pickup_time_id' => 't-citos']],
                    ],
                    [
                        'address_id' => 111,
                        'time_slot_list' => [['pickup_time_id' => 't-wtc']],
                    ],
                ],
            ],
        ],
    ];

    $hints = new ShopeeShipOrderPickupHints('IDW', 5, '100');
    $body = $builder->fromShippingParameter('ORD-1', null, $parameters, 100, $hints);

    expect($body)->not->toBeNull()
        ->and($body['pickup']['address_id'])->toBe(111)
        ->and($body['pickup']['pickup_time_id'])->toBe('t-wtc');
});

it('prefers current_address flag when warehouse filter config has no match', function () {
    $api = Mockery::mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class);
    $api->shouldReceive('hasShopAuthorizationFor')->with(100)->andReturn(true);
    $api->shouldReceive('shopApiGet')->once()->andReturn(new \Illuminate\Http\Client\Response(
        new \GuzzleHttp\Psr7\Response(200, [], '{"error":"","response":{"warehouse_filters":[]}}')
    ));
    $api->shouldReceive('decodeShopResponse')->once()->andReturnUsing(fn ($response) => $response->json());

    $resolver = new ShopeeShipOrderPickupAddressResolver(new ShopeeWarehouseFilterConfigService($api));
    $addressList = [
        [
            'address_id' => 10,
            'address_flag' => ['default_address', 'pickup_address'],
            'time_slot_list' => [['pickup_time_id' => 't-default']],
        ],
        [
            'address_id' => 20,
            'address_flag' => ['current_address', 'pickup_address'],
            'time_slot_list' => [['pickup_time_id' => 't-current']],
        ],
    ];

    $selected = $resolver->selectPickupAddress(100, $addressList, new ShopeeShipOrderPickupHints('IDW', 5, '100'));

    expect($selected['address_id'])->toBe(20);
});

it('fails when fulfilment maps to address_id absent from get_shipping_parameter list', function () {
    $api = Mockery::mock(\App\Services\Shopee\ShopeeAdminOpenApiService::class);
    $api->shouldReceive('hasShopAuthorizationFor')->with(100)->andReturn(true);
    $api->shouldReceive('shopApiGet')->once()->andReturn(new \Illuminate\Http\Client\Response(
        new \GuzzleHttp\Psr7\Response(200, [], '{"error":"","response":{"warehouse_filters":[{"product_location_id":"IDW","address_id":999}]}}')
    ));
    $api->shouldReceive('decodeShopResponse')->once()->andReturnUsing(fn ($response) => $response->json());

    $resolver = new ShopeeShipOrderPickupAddressResolver(new ShopeeWarehouseFilterConfigService($api));
    $builder = new ShopeeShipOrderPayloadBuilder($resolver);

    $parameters = [
        'response' => [
            'info_needed' => ['pickup' => ['address_id', 'pickup_time_id']],
            'pickup' => [
                'address_list' => [
                    ['address_id' => 222, 'time_slot_list' => [['pickup_time_id' => 't1']]],
                ],
            ],
        ],
    ];

    $hints = new ShopeeShipOrderPickupHints('IDW', 5, '100');

    expect(fn () => $builder->fromShippingParameter('ORD-2', null, $parameters, 100, $hints))
        ->toThrow(\RuntimeException::class, 'address_id 999');
});