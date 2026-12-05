<?php

use App\Models\Item;
use App\Models\ShopeeItemLinkAttempt;
use App\Models\TikTokShopItemLinkAttempt;
use App\Models\User;
use App\Services\PermissionGenerator;

beforeEach(function () {
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_05_100000_install_shopee_item_link_auto_tables.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_29_100000_install_tiktok_shop_item_link_auto_tables.php']);

    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    app(PermissionGenerator::class)->generateForModule('TikTokShop');
    User::factory()->create();
});

it('shows unified linked history with channel when and clickable aria item', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['shopee-stock-sync', 'tiktok-shop-item-link']);

    $shopeeItem = Item::factory()->create([
        'code' => 'UNIFIED-SHOPEE-SKU',
        'shopee_item_id' => 111,
        'shopee_model_id' => 222,
    ]);

    ShopeeItemLinkAttempt::query()->create([
        'item_id' => $shopeeItem->id,
        'outcome' => ShopeeItemLinkAttempt::OUTCOME_LINKED,
        'search_q' => 'UNIFIED-SHOPEE-VARIATION',
        'matched_shopee_item_id' => 111,
        'matched_shopee_model_id' => 222,
        'candidates_count' => 1,
        'created_at' => now()->subHour(),
    ]);

    $tiktokItem = Item::factory()->create([
        'code' => 'UNIFIED-TTS-SKU',
        'tiktok_shop_product_id' => 'prod_unified',
        'tiktok_shop_sku_id' => 'sku_unified',
    ]);

    TikTokShopItemLinkAttempt::query()->create([
        'item_id' => $tiktokItem->id,
        'outcome' => TikTokShopItemLinkAttempt::OUTCOME_LINKED,
        'search_q' => 'UNIFIED-TTS-SKU',
        'matched_tiktok_product_id' => 'prod_unified',
        'matched_tiktok_sku_id' => 'sku_unified',
        'candidates_count' => 1,
        'created_at' => now(),
    ]);

    $shopeeShow = $shopeeItem->fresh()->showUrl();
    $tiktokShow = $tiktokItem->fresh()->showUrl();

    $this->actingAs($user)
        ->get(route('omnichannel.auto-link-linked-history.index'))
        ->assertSuccessful()
        ->assertSee('data-testid="omnichannel-auto-link-linked-history-page"', false)
        ->assertSee('TikTok Shop', false)
        ->assertSee('Shopee', false)
        ->assertSee('UNIFIED-TTS-SKU', false)
        ->assertSee('UNIFIED-SHOPEE-SKU', false)
        ->assertSee($tiktokShow, false)
        ->assertSee($shopeeShow, false)
        ->assertSee('111/222', false)
        ->assertSee('prod_unified/sku_unified', false)
        ->assertSee('Kode Variasi: UNIFIED-SHOPEE-VARIATION', false);
});

it('filters linked history to shopee channel only', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('shopee-stock-sync');

    $shopeeItem = Item::factory()->create(['code' => 'SHOPEE-ONLY-HIST']);
    ShopeeItemLinkAttempt::query()->create([
        'item_id' => $shopeeItem->id,
        'outcome' => ShopeeItemLinkAttempt::OUTCOME_LINKED,
        'search_q' => 'SHOPEE-ONLY-HIST',
        'matched_shopee_item_id' => 9,
        'matched_shopee_model_id' => 8,
        'candidates_count' => 1,
    ]);

    $tiktokItem = Item::factory()->create(['code' => 'TTS-ONLY-HIST']);
    TikTokShopItemLinkAttempt::query()->create([
        'item_id' => $tiktokItem->id,
        'outcome' => TikTokShopItemLinkAttempt::OUTCOME_LINKED,
        'search_q' => 'TTS-ONLY-HIST',
        'matched_tiktok_product_id' => 'p1',
        'matched_tiktok_sku_id' => 's1',
        'candidates_count' => 1,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.auto-link-linked-history.index', ['channel' => 'shopee']))
        ->assertSuccessful()
        ->assertSee('SHOPEE-ONLY-HIST', false)
        ->assertDontSee('TTS-ONLY-HIST', false);
});