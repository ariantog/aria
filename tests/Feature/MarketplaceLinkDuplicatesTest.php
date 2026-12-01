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