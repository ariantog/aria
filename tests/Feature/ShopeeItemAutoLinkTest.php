<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ShopeeItemLinkAttempt;
use App\Models\Shopeesync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeItemAutoLinkService;
use App\Services\Shopee\ShopeeStockApiService;
use Mockery\MockInterface;

beforeEach(function () {
    config([
        'marketplace.item_auto_link.shopee' => true,
        'marketplace.item_auto_link.tiktok' => false,
    ]);

    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_03_100000_install_shopee_stock_tables.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_05_100000_install_shopee_item_link_auto_tables.php']);
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_05_140000_add_catalog_scan_offset_to_shopee_item_link_runners.php']);

    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    User::factory()->create();
});

function seedShopeeAutoLinkStock(Item $item, Addrbook $warehouse, float $qty = 5): void
{
    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => $qty,
    ]);
}

function seedShopeeMappedWarehouse(): Addrbook
{
    $warehouse = Addrbook::factory()->warehouse()->create();

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 1,
        'shopee_location_id' => 'IDZ',
        'shopee_warehouse_id' => 99,
        'shopee_warehouse_name' => 'Pickup',
    ]);

    return $warehouse;
}

it('auto-links when model_sku matches exactly once', function () {
    $warehouse = seedShopeeMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'AJD-CX90324-05-S',
        'shopee_item_id' => null,
        'created_at' => now()->subDays(2),
    ]);

    seedShopeeAutoLinkStock($item, $warehouse);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('listingLabelsForPairs')->andReturn([]);
        $mock->shouldReceive('itemNameSearchQueries')->andReturn(['AJD-CX90324-05-S']);
        $mock->shouldReceive('findExactModelSkuOnCatalogPage')->andReturn([
            'matches' => [],
            'api_calls' => 1,
            'next_offset' => 100,
        ]);
        $mock->shouldReceive('discoverCandidatesForSku')
            ->once()
            ->with('AJD-CX90324-05-S', 50)
            ->andReturn([
                ['item_id' => 5001, 'item_sku' => 'CX90324-05', 'item_name' => 'Shirt'],
            ]);
        $mock->shouldReceive('modelsByItemIds')
            ->once()
            ->with([5001])
            ->andReturn([
                5001 => [
                    ['model_id' => 9001, 'model_sku' => 'AJD-CX90324-05-S'],
                    ['model_id' => 9002, 'model_sku' => 'AJD-CX90324-05-M'],
                ],
            ]);
    });

    $result = app(ShopeeItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(ShopeeItemLinkAttempt::OUTCOME_LINKED)
        ->and($item->fresh()->shopee_item_id)->toBe(5001)
        ->and($item->fresh()->shopee_model_id)->toBe(9001);
});

it('marks ambiguous when two models share the same sku', function () {
    $warehouse = seedShopeeMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'DUPE-SKU-01',
        'shopee_item_id' => null,
    ]);

    seedShopeeAutoLinkStock($item, $warehouse);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('itemNameSearchQueries')->andReturn(['DUPE-SKU-01']);
        $mock->shouldReceive('findExactModelSkuOnCatalogPage')->andReturn([
            'matches' => [],
            'api_calls' => 1,
            'next_offset' => null,
        ]);
        $mock->shouldReceive('discoverCandidatesForSku')->andReturn([
            ['item_id' => 6001, 'item_sku' => 'DUPE-SKU-01'],
        ]);
        $mock->shouldReceive('modelsByItemIds')
            ->with([6001])
            ->andReturn([
                6001 => [
                    ['model_id' => 1, 'model_sku' => 'DUPE-SKU-01'],
                    ['model_id' => 2, 'model_sku' => 'DUPE-SKU-01'],
                ],
            ]);
    });

    $result = app(ShopeeItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(ShopeeItemLinkAttempt::OUTCOME_AMBIGUOUS)
        ->and($item->fresh()->shopee_item_id)->toBeNull();
});

it('does not link parent sku when aria sku is a specific variation', function () {
    $warehouse = seedShopeeMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'KNEESUPPORT-21-NAVY-S',
        'shopee_item_id' => null,
    ]);

    seedShopeeAutoLinkStock($item, $warehouse);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('listingLabelsForPairs')->andReturn([]);
        $mock->shouldReceive('itemNameSearchQueries')->andReturn(['KNEESUPPORT-21-NAVY-S']);
        $mock->shouldReceive('findExactModelSkuOnCatalogPage')->andReturn([
            'matches' => [],
            'api_calls' => 1,
            'next_offset' => 50,
        ]);
        $mock->shouldReceive('discoverCandidatesForSku')->andReturn([
            ['item_id' => 40623293040, 'item_sku' => 'KNEESUPPORT-21', 'item_name' => 'Knee Support'],
        ]);
        $mock->shouldReceive('modelsByItemIds')
            ->with([40623293040])
            ->andReturn([
                40623293040 => [
                    ['model_id' => 1, 'model_sku' => 'KNEESUPPORT-21-NAVY-S'],
                    ['model_id' => 2, 'model_sku' => 'KNEESUPPORT-21-RED-S'],
                ],
            ]);
    });

    $result = app(ShopeeItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(ShopeeItemLinkAttempt::OUTCOME_LINKED)
        ->and($item->fresh()->shopee_item_id)->toBe(40623293040)
        ->and($item->fresh()->shopee_model_id)->toBe(1);
});

it('skips discover and preserves shopee ids when item and model are already linked', function () {
    $warehouse = seedShopeeMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'ALREADY-LINKED-SKU',
        'shopee_item_id' => 7001,
        'shopee_model_id' => 8001,
    ]);

    seedShopeeAutoLinkStock($item, $warehouse);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('findExactModelSkuOnCatalogPage');
        $mock->shouldNotReceive('discoverCandidatesForSku');
        $mock->shouldNotReceive('modelsByItemIds');
    });

    $result = app(ShopeeItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(ShopeeItemLinkAttempt::OUTCOME_SKIPPED)
        ->and($result['message'])->toBe('Already linked')
        ->and($item->fresh()->shopee_item_id)->toBe(7001)
        ->and($item->fresh()->shopee_model_id)->toBe(8001);
});

it('skips discover and preserves partial shopee_model_id when item id is still empty', function () {
    $warehouse = seedShopeeMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'PARTIAL-MODEL-ONLY',
        'shopee_item_id' => null,
        'shopee_model_id' => 8100,
    ]);

    seedShopeeAutoLinkStock($item, $warehouse);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('findExactModelSkuOnCatalogPage');
        $mock->shouldNotReceive('discoverCandidatesForSku');
    });

    $result = app(ShopeeItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(ShopeeItemLinkAttempt::OUTCOME_SKIPPED)
        ->and($item->fresh()->shopee_item_id)->toBeNull()
        ->and($item->fresh()->shopee_model_id)->toBe(8100);
});

it('does not pick already-linked skus in processBatch when another sku is unlinked', function () {
    $warehouse = seedShopeeMappedWarehouse();

    $linked = Item::factory()->create([
        'code' => 'BATCH-LINKED',
        'shopee_item_id' => 9000,
        'shopee_model_id' => 9001,
    ]);
    seedShopeeAutoLinkStock($linked, $warehouse);

    $unlinked = Item::factory()->create([
        'code' => 'BATCH-UNLINKED-S',
        'shopee_item_id' => null,
        'shopee_model_id' => null,
    ]);
    seedShopeeAutoLinkStock($unlinked, $warehouse);

    $this->mock(ShopeeStockApiService::class, function (MockInterface $mock) {
        $mock->shouldReceive('isReady')->andReturn(true);
        $mock->shouldReceive('listingLabelsForPairs')->andReturn([]);
        $mock->shouldReceive('itemNameSearchQueries')->andReturn(['BATCH-UNLINKED-S']);
        $mock->shouldReceive('findExactModelSkuOnCatalogPage')->andReturn([
            'matches' => [],
            'api_calls' => 1,
            'next_offset' => null,
        ]);
        $mock->shouldReceive('discoverCandidatesForSku')
            ->once()
            ->with('BATCH-UNLINKED-S', 50)
            ->andReturn([
                ['item_id' => 9100, 'item_sku' => 'BATCH-UNLINKED', 'item_name' => 'Batch'],
            ]);
        $mock->shouldReceive('modelsByItemIds')
            ->once()
            ->with([9100])
            ->andReturn([
                9100 => [
                    ['model_id' => 9101, 'model_sku' => 'BATCH-UNLINKED-S'],
                ],
            ]);
    });

    app(ShopeeItemAutoLinkService::class)->processBatch(5);

    $linked->refresh();
    $unlinked->refresh();

    expect($linked->shopee_item_id)->toBe(9000)
        ->and($linked->shopee_model_id)->toBe(9001)
        ->and($unlinked->shopee_item_id)->toBe(9100)
        ->and($unlinked->shopee_model_id)->toBe(9101);
});

it('skips processBatch when item auto-link is disabled in config', function () {
    config(['marketplace.item_auto_link.shopee' => false]);

    $result = app(ShopeeItemAutoLinkService::class)->processBatch(5);

    expect($result['processed'])->toBe(0)
        ->and($result['linked'])->toBe(0);
});

it('renders shopee auto link dashboard', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('shopee-stock-sync');

    $this->actingAs($user)
        ->get(route('shopee.auto-link.index'))
        ->assertSuccessful()
        ->assertSee('Shopee Auto Link', false)
        ->assertSee('data-testid="shopee-auto-link-dashboard"', false);
});

it('shows disabled banner on shopee auto link dashboard when config is off', function () {
    config(['marketplace.item_auto_link.shopee' => false]);

    $user = User::factory()->create();
    $user->givePermissionTo('shopee-stock-sync');

    $this->actingAs($user)
        ->get(route('shopee.auto-link.index'))
        ->assertSuccessful()
        ->assertSee('data-testid="shopee-auto-link-disabled-config"', false);
});

it('links to marketplace linked history from shopee auto link page', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('shopee-stock-sync');

    $this->actingAs($user)
        ->get(route('shopee.auto-link.index'))
        ->assertSuccessful()
        ->assertSee(route('omnichannel.auto-link-linked-history.index', ['channel' => 'shopee']), false)
        ->assertSee('data-testid="shopee-auto-link-view-linked-history"', false);
});
