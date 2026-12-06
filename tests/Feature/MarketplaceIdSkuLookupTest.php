<?php

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\PermissionGenerator;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    app(PermissionGenerator::class)->generateForModule('TikTokShop');
});

it('forbids marketplace id sku lookup without permission', function () {
    User::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.marketplace-id-sku-lookup.index'))
        ->assertForbidden();
});

it('finds aria sku by shopee item id in link table', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    $item = Item::factory()->create([
        'code' => 'LOOKUP-SHP-01',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 91001,
        'shopee_model_id' => 92001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.marketplace-id-sku-lookup.index', ['q' => '91001']))
        ->assertOk()
        ->assertSee('LOOKUP-SHP-01', false)
        ->assertSee('91001/92001', false)
        ->assertSee('data-testid="omnichannel-marketplace-id-sku-lookup-item-link"', false);
});

it('finds aria sku by shopee item and model pair', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('shopee-stock-sync');

    $item = Item::factory()->create([
        'code' => 'LOOKUP-SHP-PAIR',
        'shopee_item_id' => 93001,
        'shopee_model_id' => 94001,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.marketplace-id-sku-lookup.index', ['q' => '93001/94001']))
        ->assertOk()
        ->assertSee('LOOKUP-SHP-PAIR', false)
        ->assertSee('items (kolom legacy)', false);
});

it('finds aria sku by tiktok sku id in link table', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('tiktok-shop-item-link');

    $item = Item::factory()->create([
        'code' => 'LOOKUP-TTS-01',
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'shop-77',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => '1729001111',
        'tiktok_shop_sku_id' => '1729002222',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.marketplace-id-sku-lookup.index', ['q' => '1729002222']))
        ->assertOk()
        ->assertSee('LOOKUP-TTS-01', false)
        ->assertSee('1729001111/1729002222', false)
        ->assertSee('shop-77', false);
});

it('shows ambiguity hint when multiple aria skus match one shopee item id', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    $itemA = Item::factory()->create(['code' => 'DUP-A', 'shopee_item_id' => 0, 'shopee_model_id' => 0]);
    $itemB = Item::factory()->create(['code' => 'DUP-B', 'shopee_item_id' => 0, 'shopee_model_id' => 0]);

    foreach ([$itemA, $itemB] as $idx => $item) {
        ItemMarketplaceLink::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'shop_ref' => '',
            'shopee_item_id' => 95000,
            'shopee_model_id' => 96000 + $idx,
            'tiktok_shop_product_id' => '',
            'tiktok_shop_sku_id' => '',
            'item_id' => (int) $item->id,
            'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
        ]);
    }

    $this->actingAs($user)
        ->get(route('omnichannel.marketplace-id-sku-lookup.index', ['q' => '95000']))
        ->assertOk()
        ->assertSee('DUP-A', false)
        ->assertSee('DUP-B', false)
        ->assertSee('Beberapa SKU Aria berbeda cocok', false);
});