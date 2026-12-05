<?php

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Services\Marketplace\MarketplaceItemLinkClearService;
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;
use App\Services\Marketplace\MarketplaceWebhookRecorder;

it('clears shopee ids to null', function () {
    $item = Item::factory()->create([
        'shopee_item_id' => 42,
        'shopee_model_id' => 7,
    ]);

    $result = app(MarketplaceItemLinkClearService::class)->clear($item, 'shopee');

    expect($result['ok'])->toBeTrue()
        ->and($item->fresh()->shopee_item_id)->toBeNull()
        ->and($item->fresh()->shopee_model_id)->toBeNull()
        ->and(MarketplaceUnlinkedItemsService::isShopeeUnlinked($item->fresh()))->toBeTrue();
});

it('clears all shopee link rows when channel clear runs', function () {
    $item = Item::factory()->create([
        'shopee_item_id' => 42,
        'shopee_model_id' => 7,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 42,
        'shopee_model_id' => 7,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 99,
        'shopee_model_id' => 88,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    app(MarketplaceItemLinkClearService::class)->clear($item, 'shopee');

    expect(ItemMarketplaceLink::query()->where('item_id', (int) $item->id)->count())->toBe(0);
});

it('clears tiktok ids to null', function () {
    $item = Item::factory()->create([
        'tiktok_shop_product_id' => 'prod-1',
        'tiktok_shop_sku_id' => 'sku-1',
    ]);

    $result = app(MarketplaceItemLinkClearService::class)->clear($item, 'tiktok');

    expect($result['ok'])->toBeTrue()
        ->and($item->fresh()->tiktok_shop_product_id)->toBeNull()
        ->and($item->fresh()->tiktok_shop_sku_id)->toBeNull()
        ->and(MarketplaceUnlinkedItemsService::isTikTokUnlinked($item->fresh()))->toBeTrue();
});

it('clears jubelio id to null', function () {
    $item = Item::factory()->create(['jubelio_item_id' => 99999]);

    $result = app(MarketplaceItemLinkClearService::class)->clear($item, 'jubelio');

    expect($result['ok'])->toBeTrue()
        ->and($item->fresh()->jubelio_item_id)->toBeNull();
});