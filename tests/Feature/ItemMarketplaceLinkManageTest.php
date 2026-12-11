<?php

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\User;
use App\Services\Marketplace\ItemMarketplaceLinkManageService;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelPostSellItemMatcher;
use App\Services\PermissionGenerator;

beforeEach(function () {
    User::factory()->create();
    app(PermissionGenerator::class)->generateForModule('Item');
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
});

it('allows two distinct shopee pairs on the same sku via manage service', function () {
    $item = Item::factory()->create([
        'code' => 'MULTI-SHP-A',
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
        'label' => 'main',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $manage = app(ItemMarketplaceLinkManageService::class);
    $second = $manage->createShopeeLink($item, 901002, 801002, 'promo');

    expect($second['ok'])->toBeTrue();

    $rows = ItemMarketplaceLink::query()
        ->where('item_id', (int) $item->id)
        ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
        ->orderBy('id')
        ->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[1]->label)->toBe('promo')
        ->and((int) $item->fresh()->shopee_item_id)->toBe(901001)
        ->and((int) $item->fresh()->shopee_model_id)->toBe(801001);

    $matcher = app(OmnichannelPostSellItemMatcher::class);
    $promoMatch = $matcher->match(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, [[
        'shopee_item_id' => 901002,
        'shopee_model_id' => 801002,
        'qty' => 1,
    ]]);

    expect($promoMatch['error'])->toBeNull()
        ->and($promoMatch['items'][0]['itemId'])->toBe((int) $item->id);
});

it('blocks adding a shopee pair already owned by another sku', function () {
    $owner = Item::factory()->create(['code' => 'OWNER-SHP']);
    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 771001,
        'shopee_model_id' => 661001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $owner->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $candidate = Item::factory()->create([
        'code' => 'CAND-SHP',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);

    $result = app(ItemMarketplaceLinkManageService::class)->createShopeeLink($candidate, 771001, 661001, 'promo');

    expect($result['ok'])->toBeFalse()
        ->and($result['message'] ?? '')->toContain('OWNER-SHP');
});

it('deletes the sole primary shopee link and clears item columns', function () {
    $item = Item::factory()->create([
        'code' => 'DEL-PRIMARY-ONLY',
        'shopee_item_id' => 601001,
        'shopee_model_id' => 501001,
    ]);

    $main = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 601001,
        'shopee_model_id' => 501001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $deleted = app(ItemMarketplaceLinkManageService::class)->deleteLink($item, (int) $main->id);

    expect($deleted['ok'])->toBeTrue()
        ->and(ItemMarketplaceLink::query()->where('item_id', (int) $item->id)->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)->exists())->toBeFalse()
        ->and($item->fresh()->shopee_item_id)->toBeNull()
        ->and($item->fresh()->shopee_model_id)->toBeNull();
});

it('deleting primary shopee link promotes the next row by id', function () {
    $item = Item::factory()->create([
        'code' => 'DEL-PRIMARY-PROMO',
        'shopee_item_id' => 701001,
        'shopee_model_id' => 601001,
    ]);

    $wrongPrimary = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 701001,
        'shopee_model_id' => 601001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);
    $correct = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 701002,
        'shopee_model_id' => 601002,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'label' => 'fixed',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $deleted = app(ItemMarketplaceLinkManageService::class)->deleteLink($item, (int) $wrongPrimary->id);

    expect($deleted['ok'])->toBeTrue()
        ->and(ItemMarketplaceLink::query()->whereKey($wrongPrimary->id)->exists())->toBeFalse()
        ->and(ItemMarketplaceLink::query()->whereKey($correct->id)->exists())->toBeTrue()
        ->and((int) $item->fresh()->shopee_item_id)->toBe(701002)
        ->and((int) $item->fresh()->shopee_model_id)->toBe(601002);
});

it('deletes one link row and keeps sibling rows on the sku', function () {
    $item = Item::factory()->create([
        'code' => 'DEL-ONE',
        'shopee_item_id' => 501001,
        'shopee_model_id' => 401001,
    ]);

    $main = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 501001,
        'shopee_model_id' => 401001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);
    $promo = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 501002,
        'shopee_model_id' => 401002,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'label' => 'promo',
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $manage = app(ItemMarketplaceLinkManageService::class);
    $deleted = $manage->deleteLink($item, (int) $promo->id);

    expect($deleted['ok'])->toBeTrue()
        ->and(ItemMarketplaceLink::query()->whereKey($promo->id)->exists())->toBeFalse()
        ->and(ItemMarketplaceLink::query()->whereKey($main->id)->exists())->toBeTrue()
        ->and((int) $item->fresh()->shopee_item_id)->toBe(501001);
});

it('stores and destroys shopee links through item show routes', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['items-edit', 'omnichannel-view', 'shopee-stock-view']);

    $item = Item::factory()->create([
        'code' => 'HTTP-MULTI',
        'shopee_item_id' => 33001,
        'shopee_model_id' => 44001,
    ]);

    ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 33001,
        'shopee_model_id' => 44001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->actingAs($user)
        ->post(route('items.marketplace-links.store', $item), [
            'channel' => 'shopee',
            'shopee_item_id' => 33002,
            'shopee_model_id' => 44002,
            'label' => 'campaign',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $promoRow = ItemMarketplaceLink::query()
        ->where('shopee_item_id', 33002)
        ->where('item_id', (int) $item->id)
        ->first();

    expect($promoRow)->not->toBeNull()
        ->and($promoRow->label)->toBe('campaign');

    $this->actingAs($user)
        ->get(route('items.show', $item))
        ->assertOk()
        ->assertSee('data-testid="item-marketplace-shopee-add-form"', false)
        ->assertSee('campaign', false)
        ->assertSee('33002/44002', false);

    $this->actingAs($user)
        ->post(route('items.marketplace-links.destroy', [$item, $promoRow->id]))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(ItemMarketplaceLink::query()->whereKey($promoRow->id)->exists())->toBeFalse();
});

it('shows delete for sole utama shopee link on shopee tab', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['items-edit', 'shopee-stock-view']);

    $item = Item::factory()->create([
        'shopee_item_id' => 88001,
        'shopee_model_id' => 99001,
    ]);

    $main = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 88001,
        'shopee_model_id' => 99001,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->actingAs($user)
        ->get(route('items.shopee', $item))
        ->assertOk()
        ->assertSee('data-testid="item-marketplace-shopee-link-delete-'.$main->id.'"', false);
});

it('destroys sole utama shopee link from shopee tab route', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['items-edit', 'shopee-stock-view']);

    $item = Item::factory()->create([
        'code' => 'HTTP-DEL-UTAMA',
        'shopee_item_id' => 44081,
        'shopee_model_id' => 55091,
    ]);

    $main = ItemMarketplaceLink::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'shop_ref' => '',
        'shopee_item_id' => 44081,
        'shopee_model_id' => 55091,
        'tiktok_shop_product_id' => '',
        'tiktok_shop_sku_id' => '',
        'item_id' => (int) $item->id,
        'link_type' => ItemMarketplaceLink::LINK_TYPE_SIMPLE,
    ]);

    $this->actingAs($user)
        ->post(route('items.marketplace-links.destroy', [$item, $main->id]))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(ItemMarketplaceLink::query()->whereKey($main->id)->exists())->toBeFalse()
        ->and($item->fresh()->shopee_item_id)->toBeNull();
});

it('shows additional shopee listings panel on shopee tab when user can edit and view shopee', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['items-edit', 'shopee-stock-view']);

    $item = Item::factory()->create([
        'shopee_item_id' => 12001,
        'shopee_model_id' => 13001,
    ]);

    $this->actingAs($user)
        ->get(route('items.shopee', $item))
        ->assertOk()
        ->assertSee('data-testid="item-marketplace-shopee-extra-panel"', false)
        ->assertSee('data-testid="item-marketplace-shopee-add-form"', false)
        ->assertSee('Tambah link Shopee', false);
});