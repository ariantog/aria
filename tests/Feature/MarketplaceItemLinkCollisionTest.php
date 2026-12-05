<?php

use App\Models\Item;
use App\Services\Shopee\ShopeeItemAutoLinkService;
use App\Services\Shopee\ShopeeItemLinkApplier;
use App\Services\Shopee\ShopeeStockApiService;
use App\Services\TikTokShop\TikTokShopItemAutoLinkService;
use App\Services\TikTokShop\TikTokShopItemLinkApplier;
use App\Services\TikTokShop\TikTokShopItemSearchService;
use Mockery\MockInterface;

it('rejects shopee manual link when another item owns the pair', function () {
    $owner = Item::factory()->create([
        'code' => 'SHP-OWNER',
        'shopee_item_id' => 88001,
        'shopee_model_id' => 99001,
    ]);
    $candidate = Item::factory()->create([
        'code' => 'SHP-CANDIDATE',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);

    $result = app(ShopeeItemLinkApplier::class)->apply($candidate, 88001, 99001, []);

    expect($result['ok'])->toBeFalse()
        ->and($result['message'] ?? '')->toContain('SHP-OWNER');

    $candidate->refresh();
    expect($candidate->shopee_item_id)->toBeNull();

    $owner->refresh();
    expect((int) $owner->shopee_item_id)->toBe(88001);
});

it('allows shopee link update on the same item', function () {
    $item = Item::factory()->create([
        'code' => 'SHP-SAME',
        'shopee_item_id' => 88002,
        'shopee_model_id' => 99002,
    ]);

    $result = app(ShopeeItemLinkApplier::class)->apply($item, 88002, 99002, []);

    expect($result['ok'])->toBeTrue()
        ->and($result['unchanged'] ?? false)->toBeTrue();
});

it('rejects tiktok manual link when another item owns the pair', function () {
    Item::factory()->create([
        'code' => 'TT-OWNER',
        'tiktok_shop_product_id' => 'PROD-COLLIDE',
        'tiktok_shop_sku_id' => 'SKU-COLLIDE',
    ]);
    $candidate = Item::factory()->create([
        'code' => 'TT-CANDIDATE',
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    $result = app(TikTokShopItemLinkApplier::class)->apply($candidate, 'PROD-COLLIDE', 'SKU-COLLIDE', []);

    expect($result['ok'])->toBeFalse()
        ->and($result['message'] ?? '')->toContain('TT-OWNER');

    $candidate->refresh();
    expect($candidate->tiktok_shop_product_id)->toBeNull();
});

it('shopee auto-link does not overwrite pair owned by another item', function () {
    Item::factory()->create([
        'code' => 'SHP-AUTO-OWNER',
        'shopee_item_id' => 77001,
        'shopee_model_id' => 77002,
    ]);

    $item = Item::factory()->create([
        'code' => 'AJD-AUTO-LINK-1',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('itemNameSearchQueries')->andReturn(['AJD-AUTO-LINK-1']);
        $mock->shouldReceive('findExactModelSkuOnCatalogPage')->andReturn([
            'matches' => [],
            'api_calls' => 0,
            'next_offset' => 0,
        ]);
        $mock->shouldReceive('discoverCandidatesForSku')->andReturn([
            ['item_id' => 77001, 'item_sku' => 'X', 'item_name' => 'Y'],
        ]);
        $mock->shouldReceive('modelsByItemIds')->andReturn([
            77001 => [
                ['model_id' => 77002, 'model_sku' => 'AJD-AUTO-LINK-1'],
            ],
        ]);
    });

    $result = app(ShopeeItemAutoLinkService::class)->discoverForItem($item);

    expect($result['outcome'])->not->toBe(\App\Models\ShopeeItemLinkAttempt::OUTCOME_LINKED);

    $item->refresh();
    expect($item->shopee_item_id)->toBeNull();
});

it('tiktok auto-link does not steal pair from another item', function () {
    Item::factory()->create([
        'code' => 'TT-AUTO-OWNER',
        'tiktok_shop_product_id' => '7490000000000000999',
        'tiktok_shop_sku_id' => '7491000000000000999',
    ]);

    $item = Item::factory()->create([
        'code' => 'MOCK-TTS-STEAL-TEST',
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    $this->mock(TikTokShopItemSearchService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('searchForItem')->andReturn([
            [
                'exact_match' => true,
                'product_id' => '7490000000000000999',
                'sku_id' => '7491000000000000999',
                'seller_sku' => 'MOCK-TTS-STEAL-TEST',
            ],
        ]);
    });

    $result = app(TikTokShopItemAutoLinkService::class)->discoverForItem($item);

    expect($result['outcome'])->not->toBe(\App\Models\TikTokShopItemLinkAttempt::OUTCOME_LINKED);

    $item->refresh();
    expect($item->tiktok_shop_product_id)->toBeNull();
});