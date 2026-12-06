<?php

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeStockApiService;
use App\Services\Shopee\ShopeeStockOpenApiService;

beforeEach(function () {
    User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Item');
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    app(PermissionGenerator::class)->generateForModule('TikTokShop');
    config(['tiktok_shop.driver' => 'mock']);
});

it('shows shopee etalase count equal to complete link rows on the tab panel', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['items-list', 'shopee-stock-view']);

    $item = Item::factory()->create([
        'shopee_item_id' => 901001,
        'shopee_model_id' => 801001,
    ]);

    foreach ([
        [901001, 801001],
        [901002, 801002],
        [901003, 0],
    ] as [$itemId, $modelId]) {
        ItemMarketplaceLink::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'shop_ref' => '',
            'shopee_item_id' => $itemId,
            'shopee_model_id' => $modelId,
            'tiktok_shop_product_id' => '',
            'tiktok_shop_sku_id' => '',
            'item_id' => (int) $item->id,
            'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
        ]);
    }

    $openApi = app(ShopeeStockOpenApiService::class);
    $this->mock(ShopeeStockApiService::class, function ($mock) use ($openApi) {
        $mock->shouldReceive('isReady')->andReturn(false);
        $mock->shouldReceive('openApiClient')->andReturn($openApi);
    });

    $html = $this->actingAs($user)
        ->get(route('items.shopee', $item))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="item-marketplace-shopee-extra-link-count">(2)');
    expect(substr_count($html, 'data-testid="item-marketplace-shopee-link-row-'))->toBe(2);
});

it('shows tiktok etalase count equal to link rows on the tab panel', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['tiktok-shop-view']);

    $item = Item::factory()->create([
        'tiktok_shop_product_id' => 'prod-a',
        'tiktok_shop_sku_id' => 'sku-a',
    ]);

    foreach ([
        ['prod-a', 'sku-a'],
        ['prod-b', 'sku-b'],
    ] as [$productId, $skuId]) {
        ItemMarketplaceLink::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
            'shop_ref' => '',
            'shopee_item_id' => 0,
            'shopee_model_id' => 0,
            'tiktok_shop_product_id' => $productId,
            'tiktok_shop_sku_id' => $skuId,
            'item_id' => (int) $item->id,
            'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
        ]);
    }

    $html = $this->actingAs($user)
        ->get(route('items.tiktok-shop', $item))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-testid="item-marketplace-tiktok-extra-link-count">(2)');
    expect(substr_count($html, 'data-testid="item-marketplace-tiktok-link-row-'))->toBe(2);
});