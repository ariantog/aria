<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\TikTokShopItemLinkAttempt;
use App\Models\TiktokShopSync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;
use App\Services\PermissionGenerator;
use App\Services\TikTokShop\TikTokShopItemAutoLinkService;
use App\Services\TikTokShop\TikTokShopItemSearchService;
use Mockery\MockInterface;

beforeEach(function () {
    config([
        'marketplace.item_auto_link.shopee' => false,
        'marketplace.item_auto_link.tiktok' => true,
    ]);

    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_24_120000_add_tiktok_shop_item_link_columns_to_items.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_22_160000_install_tiktok_shop_syncs_table.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_29_100000_install_tiktok_shop_item_link_auto_tables.php']);

    app(PermissionGenerator::class)->generateForModule('TikTokShop');
    User::factory()->create();
});

function seedTikTokAutoLinkStock(Item $item, Addrbook $warehouse, float $qty = 5): void
{
    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => $qty,
    ]);
}

function seedTikTokMappedWarehouse(): Addrbook
{
    $warehouse = Addrbook::factory()->warehouse()->create();

    TiktokShopSync::query()->create([
        'shop_ref' => 'shop-ref-auto-'.uniqid(),
        'shop_cipher' => 'MOCK_TTS_SHOP_CIPHER',
        'shop_name' => 'Mock shop',
        'warehouse_id' => $warehouse->id,
    ]);

    return $warehouse;
}

it('auto-links when seller_sku matches exactly once', function () {
    $warehouse = seedTikTokMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'MOCK-TTS-AUTO-01',
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
        'created_at' => now()->subDays(2),
    ]);

    seedTikTokAutoLinkStock($item, $warehouse);

    config(['tiktok_shop.driver' => 'mock', 'tiktok_shop.shop_cipher' => 'MOCK_TTS_SHOP_CIPHER']);

    $result = app(TikTokShopItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(TikTokShopItemLinkAttempt::OUTCOME_LINKED)
        ->and($item->fresh()->tiktok_shop_product_id)->not->toBeEmpty()
        ->and($item->fresh()->tiktok_shop_sku_id)->not->toBeEmpty();

    expect(TikTokShopItemLinkAttempt::query()->where('item_id', $item->id)->count())->toBe(1);
});

it('marks ambiguous when search returns two exact matches', function () {
    $warehouse = seedTikTokMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'DUPE-TTS-SKU',
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);

    seedTikTokAutoLinkStock($item, $warehouse);

    $this->mock(TikTokShopItemSearchService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('searchForItem')->andReturn([
            [
                'product_id' => 'prod-1',
                'sku_id' => 'sku-1',
                'product_name' => 'A',
                'seller_sku' => 'DUPE-TTS-SKU',
                'exact_match' => true,
            ],
            [
                'product_id' => 'prod-2',
                'sku_id' => 'sku-2',
                'product_name' => 'B',
                'seller_sku' => 'DUPE-TTS-SKU',
                'exact_match' => true,
            ],
        ]);
        $mock->shouldReceive('formatLastErrorForUser')->andReturn(null);
    });

    $result = app(TikTokShopItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(TikTokShopItemLinkAttempt::OUTCOME_AMBIGUOUS)
        ->and(MarketplaceUnlinkedItemsService::isTikTokUnlinked($item->fresh()))->toBeTrue();
});

it('renders tiktok auto link dashboard', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('tiktok-shop-item-link');

    $this->actingAs($user)
        ->get(route('tiktok-shop.auto-link.index'))
        ->assertSuccessful()
        ->assertSee('TikTok Shop Auto Link', false)
        ->assertSee('data-testid="tiktok-shop-auto-link-dashboard"', false);
});

it('links to marketplace linked history from tiktok auto link page', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('tiktok-shop-item-link');

    $this->actingAs($user)
        ->get(route('tiktok-shop.auto-link.index'))
        ->assertSuccessful()
        ->assertSee(route('omnichannel.auto-link-linked-history.index', ['channel' => 'tiktok']), false)
        ->assertSee('data-testid="tiktok-shop-auto-link-view-linked-history"', false);
});

it('processes batch via artisan command', function () {
    $warehouse = seedTikTokMappedWarehouse();
    $item = Item::factory()->create([
        'code' => 'MOCK-TTS-BATCH-01',
        'tiktok_shop_product_id' => null,
        'tiktok_shop_sku_id' => null,
    ]);
    seedTikTokAutoLinkStock($item, $warehouse);

    config(['tiktok_shop.driver' => 'mock', 'tiktok_shop.shop_cipher' => 'MOCK_TTS_SHOP_CIPHER']);

    $this->artisan('app:tiktok-shop-auto-link-items', ['--limit' => 5])
        ->assertSuccessful();

    expect($item->fresh()->tiktok_shop_product_id)->not->toBeEmpty();
});