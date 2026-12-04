<?php

use App\Services\Marketplace\ShopeeOrderPickupLocation;

it('prefers package_list product_location_id over item_list for get_order_detail row', function () {
    $extractor = app(ShopeeOrderPickupLocation::class);

    $orderRow = [
        'item_list' => [
            ['product_location_id' => ['ID00XPBYZ']],
        ],
        'package_list' => [
            [
                'item_list' => [
                    ['product_location_id' => ['ID00UUL4Z']],
                ],
            ],
        ],
    ];

    $pickup = $extractor->extract([], $orderRow);

    expect($pickup)->not->toBeNull()
        ->and($pickup['shopee_location_id'])->toBe('ID00UUL4Z');
});