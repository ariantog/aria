<?php

use App\Models\Item;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Models\Addrbook;
use App\Services\Marketplace\MarketplaceLinkDuplicateReportService;
use App\Services\PermissionGenerator;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    app(PermissionGenerator::class)->generateForModule('ShopeeStock');
    app(PermissionGenerator::class)->generateForModule('Item');
});

it('lists duplicate jubelio link groups on the omnichannel page', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    $sharedJubelio = 99001;
    $a = Item::factory()->create(['code' => 'DUP-JUB-A', 'jubelio_item_id' => $sharedJubelio]);
    $b = Item::factory()->create(['code' => 'DUP-JUB-B', 'jubelio_item_id' => $sharedJubelio]);
    Item::factory()->create(['code' => 'UNIQUE-JUB', 'jubelio_item_id' => 99002]);

    $warehouse = Addrbook::factory()->warehouse()->create();
    foreach ([$a, $b] as $item) {
        WarehouseItem::create([
            'warehouse_id' => $warehouse->id,
            'item_id' => $item->id,
            'warehouse_type' => Addrbook::TYPE_WAREHOUSE,
            'quantity' => 2,
        ]);
    }

    $this->actingAs($user)
        ->get(route('omnichannel.item-link-duplicates.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-item-link-duplicates-page"', false)
        ->assertSee('DUP-JUB-A', false)
        ->assertSee('DUP-JUB-B', false)
        ->assertSee((string) $sharedJubelio, false)
        ->assertDontSee('UNIQUE-JUB', false);
});

it('exposes duplicate groups via the artisan report command', function () {
    $shared = 88088;
    Item::factory()->create(['code' => 'CLI-DUP-1', 'jubelio_item_id' => $shared]);
    Item::factory()->create(['code' => 'CLI-DUP-2', 'jubelio_item_id' => $shared]);

    $this->artisan('omnichannel:report-marketplace-link-duplicates')
        ->assertSuccessful()
        ->expectsOutputToContain('CLI-DUP-1')
        ->expectsOutputToContain('CLI-DUP-2');
});

it('service returns empty groups when no duplicates exist', function () {
    Item::factory()->create(['jubelio_item_id' => 1]);
    Item::factory()->create(['jubelio_item_id' => 2]);

    $grouped = app(MarketplaceLinkDuplicateReportService::class)->groupedDuplicates();

    expect($grouped['jubelio'])->toBe([]);
});

it('clearing shopee link on one duplicate removes the duplicate group', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['omnichannel-view', 'items-edit']);

    $shopeeItemId = 12345678;
    $shopeeModelId = 987654;
    $keep = Item::factory()->create([
        'code' => 'DUP-SHOPEE-KEEP',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);
    $clear = Item::factory()->create([
        'code' => 'DUP-SHOPEE-CLEAR',
        'shopee_item_id' => $shopeeItemId,
        'shopee_model_id' => $shopeeModelId,
    ]);

    $before = app(MarketplaceLinkDuplicateReportService::class)->groupedDuplicates();
    expect($before['shopee'])->not->toBe([]);

    $this->actingAs($user)
        ->post(route('items.marketplace-link.clear', $clear), ['channel' => 'shopee'])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($clear->fresh()->shopee_item_id)->toBeNull()
        ->and($clear->fresh()->shopee_model_id)->toBeNull()
        ->and((int) $keep->fresh()->shopee_item_id)->toBe($shopeeItemId);

    $after = app(MarketplaceLinkDuplicateReportService::class)->groupedDuplicates();
    expect($after['shopee'])->toBe([]);
});

it('forbids clearing marketplace link without items-edit permission', function () {
    User::factory()->create(); // consumes id 1 (superadmin bypass)
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-view');

    $item = Item::factory()->create([
        'code' => 'NO-EDIT-CLEAR',
        'shopee_item_id' => 111,
        'shopee_model_id' => 222,
    ]);

    $this->actingAs($user)
        ->post(route('items.marketplace-link.clear', $item), ['channel' => 'shopee'])
        ->assertForbidden();

    expect((int) $item->fresh()->shopee_item_id)->toBe(111);
});