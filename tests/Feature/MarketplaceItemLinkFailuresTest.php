<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ShopeeItemLinkAttempt;
use App\Models\Shopeesync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceItemLinkFailuresService;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeItemAutoLinkService;

beforeEach(function () {
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_10_05_100000_install_shopee_item_link_auto_tables.php']);
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
});

function seedFailuresShopeeWarehouse(): Addrbook
{
    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::factory()->create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 4242,
    ]);

    return $warehouse;
}

function seedShopeeFailedAttempts(Item $item, int $count, string $outcome = ShopeeItemLinkAttempt::OUTCOME_NO_MATCH): void
{
    for ($i = 0; $i < $count; $i++) {
        ShopeeItemLinkAttempt::query()->create([
            'item_id' => $item->id,
            'outcome' => $outcome,
            'search_q' => $item->code,
            'candidates_count' => 0,
        ]);
    }
}

it('lists shopee skus with max failed auto-link attempts', function () {
    $warehouse = seedFailuresShopeeWarehouse();

    $failed = Item::factory()->create([
        'code' => 'FAIL-SHOPEE-MAX',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);
    seedShopeeFailedAttempts($failed, ShopeeItemAutoLinkService::MAX_ATTEMPTS);

    $pending = Item::factory()->create([
        'code' => 'FAIL-SHOPEE-PENDING',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);
    seedShopeeFailedAttempts($pending, 3);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $failed->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 2,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $pending->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 2,
    ]);

    $page = app(MarketplaceItemLinkFailuresService::class)->paginate([
        'warehouse_id' => $warehouse->id,
        'channel' => 'shopee',
        'stock_only' => false,
    ], 50);

    $codes = collect($page->items())->pluck('code')->all();

    expect($codes)->toContain('FAIL-SHOPEE-MAX')
        ->and($codes)->not->toContain('FAIL-SHOPEE-PENDING');
});

it('renders failures page and resets attempts via existing route', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('shopee-stock-sync');

    $warehouse = seedFailuresShopeeWarehouse();

    $item = Item::factory()->create([
        'code' => 'FAIL-RESET-01',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);
    seedShopeeFailedAttempts($item, ShopeeItemAutoLinkService::MAX_ATTEMPTS);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
        'quantity' => 1,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.item-link-failures.index', [
            'channel' => 'shopee',
            'warehouse_id' => $warehouse->id,
            'q' => 'FAIL-RESET',
        ]))
        ->assertSuccessful()
        ->assertSee('data-testid="omnichannel-item-link-failures-table"', false)
        ->assertSee('FAIL-RESET-01', false);

    expect(ShopeeItemLinkAttempt::query()->where('item_id', $item->id)->count())
        ->toBe(ShopeeItemAutoLinkService::MAX_ATTEMPTS);

    $this->actingAs($user)
        ->from(route('omnichannel.item-link-failures.index', ['channel' => 'shopee']))
        ->post(route('shopee.auto-link.reset-item', $item))
        ->assertRedirect(route('omnichannel.item-link-failures.index', ['channel' => 'shopee']))
        ->assertSessionHas('success');

    expect(ShopeeItemLinkAttempt::query()->where('item_id', $item->id)->count())->toBe(0);
});