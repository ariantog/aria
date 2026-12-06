<?php

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\User;
use App\Services\Marketplace\ItemMultiLinkedSkusReportService;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\PermissionGenerator;

beforeEach(function () {
    User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
});

it('lists items with multiple shopee marketplace link rows', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    $multi = Item::factory()->create(['code' => 'MULTI-LINK-2SHP']);
    $single = Item::factory()->create(['code' => 'SINGLE-LINK-SHP']);

    foreach ([
        ['item_id' => $multi->id, 'shopee_item_id' => 5001, 'shopee_model_id' => 6001, 'label' => 'main'],
        ['item_id' => $multi->id, 'shopee_item_id' => 5002, 'shopee_model_id' => 6002, 'label' => 'promo'],
    ] as $row) {
        ItemMarketplaceLink::query()->create([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'shop_ref' => '',
            'shopee_item_id' => $row['shopee_item_id'],
            'shopee_model_id' => $row['shopee_model_id'],
            'tiktok_shop_product_id' => '',
            'tiktok_shop_sku_id' => '',
            'item_id' => (int) $row['item_id'],
            'label' => $row['label'],
            'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
        ]);
    }

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 7001,
        'shopee_model_id' => 8001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $single->id,
        'label' => 'only',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.item-multi-links.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-item-multi-links-page"', false)
        ->assertSee('MULTI-LINK-2SHP', false)
        ->assertSee('5001/6001', false)
        ->assertSee('5002/6002', false)
        ->assertDontSee('SINGLE-LINK-SHP', false);
});

it('excludes single-link items via the report service default filter', function () {
    $alone = Item::factory()->create(['code' => 'ONLY-ONE-ROW']);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'shop_ref' => 'tokopedia-main',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
        'tiktok_shop_product_id' => 'prod-abc',
        'tiktok_shop_sku_id' => 'sku-xyz',
        'item_id' => (int) $alone->id,
        'label' => null,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $paginator = app(ItemMultiLinkedSkusReportService::class)->paginate([]);

    expect($paginator->total())->toBe(0);
});

it('forbids the page without omnichannel or marketplace link permissions', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.item-multi-links.index'))
        ->assertForbidden();
});