<?php

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\PermissionGenerator;

beforeEach(function () {
    User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Item');
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
});

it('shows every marketplace link row including legacy duplicate pairs', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['items-list', 'shopee-stock-view']);

    $item = Item::factory()->create([
        'shopee_item_id' => 901001,
        'shopee_model_id' => 801001,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 901001,
        'shopee_model_id' => 801001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => 'shop-ref-dup',
        'shopee_item_id' => 901001,
        'shopee_model_id' => 801001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 901002,
        'shopee_model_id' => 801002,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $html = $this->actingAs($user)
        ->get(route('items.show', $item))
        ->assertOk()
        ->getContent();

    expect(substr_count($html, 'data-testid="item-marketplace-shopee-link-row-'))->toBe(3);
});