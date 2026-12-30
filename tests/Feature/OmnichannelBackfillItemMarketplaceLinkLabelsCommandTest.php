<?php

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Shopee\ShopeeStockApiService;
use App\Services\TikTokShop\TikTokShopItemSearchService;
use Illuminate\Support\Facades\Schema;
use Mockery\MockInterface;

beforeEach(function () {
    if (! Schema::hasTable('item_marketplace_links')
        || ! Schema::hasColumn('item_marketplace_links', 'marketplace_seller_sku')) {
        $this->markTestSkipped('item_marketplace_links listing label columns not migrated');
    }
});

it('skips links that already have both marketplace sku and name', function () {
    $item = Item::factory()->create(['code' => 'SKIP-FULL']);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 1001,
        'shopee_model_id' => 2001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'marketplace_seller_sku' => 'ALREADY-SKU',
        'marketplace_product_name' => 'Already Named',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->never();
        $mock->shouldReceive('listingLabelsForPairs')->never();
    });

    $this->artisan('omnichannel:backfill-item-marketplace-link-labels', [
        '--item-id' => (string) $item->id,
    ])->assertSuccessful();
});

it('backfills missing shopee labels from api', function () {
    $item = Item::factory()->create(['code' => 'SHOPEE-BF-1']);

    $link = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 91001,
        'shopee_model_id' => 92001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'marketplace_seller_sku' => null,
        'marketplace_product_name' => null,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('listingLabelsForPairs')
            ->once()
            ->with([['item_id' => 91001, 'model_id' => 92001]])
            ->andReturn([
                '91001:92001' => [
                    'marketplace_sku' => 'MP-SKU-91001',
                    'marketplace_name' => 'Shopee Product Title',
                ],
            ]);
    });

    $this->artisan('omnichannel:backfill-item-marketplace-link-labels', [
        '--item-id' => (string) $item->id,
    ])->assertSuccessful();

    $link->refresh();
    expect($link->marketplace_seller_sku)->toBe('MP-SKU-91001')
        ->and($link->marketplace_product_name)->toBe('Shopee Product Title');
});

it('respects start-from-id and skips lower eligible link ids', function () {
    $itemLow = Item::factory()->create(['code' => 'START-LOW']);
    $itemHigh = Item::factory()->create(['code' => 'START-HIGH']);

    $linkLow = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 81001,
        'shopee_model_id' => 82001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $itemLow->id,
        'marketplace_seller_sku' => null,
        'marketplace_product_name' => null,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $linkHigh = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 81002,
        'shopee_model_id' => 82002,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $itemHigh->id,
        'marketplace_seller_sku' => null,
        'marketplace_product_name' => null,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    expect((int) $linkHigh->id)->toBeGreaterThan((int) $linkLow->id);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('listingLabelsForPairs')
            ->once()
            ->with([['item_id' => 81002, 'model_id' => 82002]])
            ->andReturn([
                '81002:82002' => [
                    'marketplace_sku' => 'HIGH-SKU',
                    'marketplace_name' => 'High Link Title',
                ],
            ]);
    });

    $this->artisan('omnichannel:backfill-item-marketplace-link-labels', [
        '--start-from-id' => (string) $linkHigh->id,
    ])->assertSuccessful();

    $linkLow->refresh();
    $linkHigh->refresh();

    expect($linkLow->marketplace_seller_sku)->toBeNull()
        ->and($linkLow->marketplace_product_name)->toBeNull()
        ->and($linkHigh->marketplace_seller_sku)->toBe('HIGH-SKU')
        ->and($linkHigh->marketplace_product_name)->toBe('High Link Title');
});

it('fills only missing tiktok field and respects dry-run', function () {
    $item = Item::factory()->create(['code' => 'TT-BF-1']);

    $link = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => '',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => 'PROD-BF-1',
        'tiktok_shop_sku_id' => 'SKU-BF-1',
        'item_id' => (int) $item->id,
        'marketplace_seller_sku' => 'KEPT-SKU',
        'marketplace_product_name' => null,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->mock(TikTokShopItemSearchService::class, function (MockInterface $mock) use ($item) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('searchForItem')
            ->twice()
            ->with(\Mockery::on(fn ($arg) => $arg->id === $item->id), 'TT-BF-1')
            ->andReturn([
                [
                    'product_id' => 'PROD-BF-1',
                    'sku_id' => 'SKU-BF-1',
                    'seller_sku' => 'OTHER-SKU',
                    'product_name' => 'TikTok Listing Name',
                ],
            ]);
    });

    $this->artisan('omnichannel:backfill-item-marketplace-link-labels', [
        '--item-id' => (string) $item->id,
        '--dry-run' => true,
    ])->assertSuccessful();

    $link->refresh();
    expect($link->marketplace_seller_sku)->toBe('KEPT-SKU')
        ->and($link->marketplace_product_name)->toBeNull();

    $this->artisan('omnichannel:backfill-item-marketplace-link-labels', [
        '--item-id' => (string) $item->id,
    ])->assertSuccessful();

    $link->refresh();
    expect($link->marketplace_seller_sku)->toBe('KEPT-SKU')
        ->and($link->marketplace_product_name)->toBe('TikTok Listing Name');
});