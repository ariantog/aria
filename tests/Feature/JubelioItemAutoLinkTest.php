<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\JubelioItemLinkAttempt;
use App\Models\Jubeliosync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Jubelio\JubelioItemAutoLinkService;
use App\Services\JubelioService;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Permission::findOrCreate('jubelio-view', 'web');
    User::factory()->create();
});

function seedAutoLinkStock(Item $item, Addrbook $warehouse, float $qty = 5): void
{
    WarehouseItem::create([
        'item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => Addrbook::class,
        'quantity' => $qty,
    ]);
}

function seedJubelioMappedWarehouse(): Addrbook
{
    $warehouse = Addrbook::factory()->warehouse()->create();

    Jubeliosync::create([
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'Store',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'warehouse_id' => $warehouse->id,
        'customer_id' => 1,
        'bin_id' => 0,
    ]);

    return $warehouse;
}

it('auto-links when jubelio returns one exact item_code match', function () {
    $warehouse = seedJubelioMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'AUTO-LINK-SKU-01',
        'jubelio_item_id' => null,
        'created_at' => now()->subDays(3),
    ]);

    seedAutoLinkStock($item, $warehouse);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldReceive('get')
            ->once()
            ->with(JubelioItemAutoLinkService::TO_STOCK_URL, ['q' => 'AUTO-LINK-SKU-01'])
            ->andReturn(new \Illuminate\Http\Client\Response(
                new \GuzzleHttp\Psr7\Response(200, [], json_encode([
                    'data' => [
                        ['item_id' => 88001, 'item_code' => 'AUTO-LINK-SKU-01', 'item_name' => 'Test'],
                        ['item_id' => 88002, 'item_code' => 'OTHER', 'item_name' => 'Other'],
                    ],
                ])),
            ));
    });

    $service = app(JubelioItemAutoLinkService::class);
    $result = $service->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(JubelioItemLinkAttempt::OUTCOME_LINKED)
        ->and($item->fresh()->jubelio_item_id)->toBe(88001);
});

it('tries legacy_code first for items inside the rolling id window', function () {
    $warehouse = seedJubelioMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'NEW-CODE-01',
        'legacy_code' => 'OLD-LEGACY-01',
        'jubelio_item_id' => null,
    ]);

    seedAutoLinkStock($item, $warehouse);

    expect($item->id)->toBeGreaterThanOrEqual(app(JubelioItemAutoLinkService::class)->rollingWindowMinItemId());

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldReceive('get')
            ->once()
            ->with(JubelioItemAutoLinkService::TO_STOCK_URL, ['q' => 'OLD-LEGACY-01'])
            ->andReturn(new \Illuminate\Http\Client\Response(
                new \GuzzleHttp\Psr7\Response(200, [], json_encode([
                    'data' => [
                        ['item_id' => 88010, 'item_code' => 'OLD-LEGACY-01', 'item_name' => 'Legacy'],
                    ],
                ])),
            ));
    });

    app(JubelioItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($item->fresh()->jubelio_item_id)->toBe(88010);
});

it('records ambiguous when multiple exact matches exist', function () {
    $warehouse = seedJubelioMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'DUP-SKU',
        'jubelio_item_id' => null,
        'created_at' => now()->subDays(2),
    ]);

    seedAutoLinkStock($item, $warehouse);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldReceive('get')->once()->andReturn(new \Illuminate\Http\Client\Response(
            new \GuzzleHttp\Psr7\Response(200, [], json_encode([
                'data' => [
                    ['item_id' => 1, 'item_code' => 'DUP-SKU'],
                    ['item_id' => 2, 'item_code' => 'DUP-SKU'],
                ],
            ])),
        ));
    });

    $result = app(JubelioItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(JubelioItemLinkAttempt::OUTCOME_AMBIGUOUS)
        ->and($item->fresh()->jubelio_item_id)->toBeNull();
});

it('skips discover and preserves jubelio_item_id when already linked', function () {
    $warehouse = seedJubelioMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'JUBELIO-LINKED-SKU',
        'jubelio_item_id' => 77001,
        'created_at' => now()->subDays(2),
    ]);

    seedAutoLinkStock($item, $warehouse);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldNotReceive('get');
    });

    $result = app(JubelioItemAutoLinkService::class)->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(JubelioItemLinkAttempt::OUTCOME_SKIPPED)
        ->and($result['message'])->toBe('Already linked')
        ->and($item->fresh()->jubelio_item_id)->toBe(77001);
});

it('does not pick already-linked skus in jubelio processBatch when another sku is unlinked', function () {
    $warehouse = seedJubelioMappedWarehouse();

    $linked = Item::factory()->create([
        'code' => 'JUB-BATCH-LINKED',
        'jubelio_item_id' => 88088,
        'created_at' => now()->subDays(2),
    ]);
    seedAutoLinkStock($linked, $warehouse);

    $unlinked = Item::factory()->create([
        'code' => 'JUB-BATCH-NEW',
        'jubelio_item_id' => null,
        'created_at' => now()->subDays(2),
    ]);
    seedAutoLinkStock($unlinked, $warehouse);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldReceive('get')
            ->once()
            ->with(JubelioItemAutoLinkService::TO_STOCK_URL, ['q' => 'JUB-BATCH-NEW'])
            ->andReturn(new \Illuminate\Http\Client\Response(
                new \GuzzleHttp\Psr7\Response(200, [], json_encode([
                    'data' => [
                        ['item_id' => 88100, 'item_code' => 'JUB-BATCH-NEW', 'item_name' => 'New'],
                    ],
                ])),
            ));
    });

    app(JubelioItemAutoLinkService::class)->processBatch(5);

    expect($linked->fresh()->jubelio_item_id)->toBe(88088)
        ->and($unlinked->fresh()->jubelio_item_id)->toBe(88100);
});

it('renders auto link dashboard for jubelio viewers', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('jubelio-view');

    $this->actingAs($user)
        ->get(route('jubelio.auto-link.index'))
        ->assertSuccessful()
        ->assertSee('Jubelio Auto Link');
});

it('excludes item ids below max id minus rolling window size', function () {
    $warehouse = seedJubelioMappedWarehouse();
    $group = \App\Models\ItemGroup::factory()->create();

    $high = Item::factory()->create([
        'group_id' => $group->id,
        'code' => 'HIGH-ID-ANCHOR',
        'jubelio_item_id' => 999,
    ]);
    \Illuminate\Support\Facades\DB::table('items')->where('id', $high->id)->update(['id' => 102383]);

    $low = Item::factory()->create([
        'group_id' => $group->id,
        'code' => 'LOW-ID-SKU',
        'jubelio_item_id' => null,
        'created_at' => now()->subDays(60),
    ]);
    \Illuminate\Support\Facades\DB::table('items')->where('id', $low->id)->update(['id' => 52765]);

    seedAutoLinkStock(Item::query()->findOrFail(52765), $warehouse);

    $service = app(JubelioItemAutoLinkService::class);

    expect($service->rollingWindowMinItemId())->toBe(102383 - JubelioItemAutoLinkService::ROLLING_WINDOW_SIZE + 1)
        ->and($service->itemIsEligible(Item::query()->find(52765)))->toBeFalse();

    $result = $service->discoverForItem(Item::query()->find(52765));

    expect($result['outcome'])->toBe(JubelioItemLinkAttempt::OUTCOME_SKIPPED);
});

it('waits retry spacing hours before another jubelio search for the same sku', function () {
    $warehouse = seedJubelioMappedWarehouse();

    $item = Item::factory()->create([
        'code' => 'SPACING-SKU',
        'jubelio_item_id' => null,
    ]);

    seedAutoLinkStock($item, $warehouse);

    $this->mock(JubelioService::class, function (MockInterface $mock) {
        $mock->shouldReceive('get')->once()->andReturn(new \Illuminate\Http\Client\Response(
            new \GuzzleHttp\Psr7\Response(200, [], json_encode(['data' => []])),
        ));
    });

    $service = app(JubelioItemAutoLinkService::class);
    $service->discoverForItem($item->fresh());

    $result = $service->discoverForItem($item->fresh());

    expect($result['outcome'])->toBe(JubelioItemLinkAttempt::OUTCOME_SKIPPED)
        ->and($result['message'])->toBe('Retry spacing');
});

it('keeps new sku in scope by created_at even when id is below numeric window', function () {
    $warehouse = seedJubelioMappedWarehouse();
    $group = \App\Models\ItemGroup::factory()->create();

    Item::factory()->create([
        'group_id' => $group->id,
        'code' => 'HIGH-ID-ANCHOR-2',
        'jubelio_item_id' => 999,
    ]);
    $anchorId = (int) \App\Models\Item::query()->max('id');
    \Illuminate\Support\Facades\DB::table('items')->where('id', $anchorId)->update(['id' => 102383]);

    $recentLow = Item::factory()->create([
        'group_id' => $group->id,
        'code' => 'NEW-BELOW-WINDOW',
        'jubelio_item_id' => null,
        'created_at' => now()->subDays(3),
    ]);
    \Illuminate\Support\Facades\DB::table('items')->where('id', $recentLow->id)->update(['id' => 52765]);

    seedAutoLinkStock(Item::query()->findOrFail(52765), $warehouse);

    $service = app(JubelioItemAutoLinkService::class);

    expect($service->itemIsEligible(\App\Models\Item::query()->find(52765)))->toBeTrue();
});

it('picks higher item id before lower id in the rolling window', function () {
    $warehouse = seedJubelioMappedWarehouse();
    $service = app(JubelioItemAutoLinkService::class);

    $older = Item::factory()->create([
        'code' => 'OLD-LOW-ID',
        'jubelio_item_id' => null,
    ]);
    seedAutoLinkStock($older, $warehouse);

    $newer = Item::factory()->create([
        'code' => 'NEW-HIGH-ID',
        'jubelio_item_id' => null,
    ]);
    seedAutoLinkStock($newer, $warehouse);

    expect($newer->id)->toBeGreaterThan($older->id);

    $picked = $service->pickNextItem();

    expect($picked)->not->toBeNull()
        ->and($picked->id)->toBe($newer->id);
});

it('filters auto failed items on item links sku view', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('jubelio-view');

    $failed = Item::factory()->create([
        'code' => 'FAIL-AUTO-LINK',
        'jubelio_item_id' => null,
    ]);

    for ($i = 0; $i < JubelioItemAutoLinkService::MAX_ATTEMPTS; $i++) {
        JubelioItemLinkAttempt::query()->create([
            'item_id' => $failed->id,
            'outcome' => JubelioItemLinkAttempt::OUTCOME_NO_MATCH,
            'search_q' => 'FAIL-AUTO-LINK',
            'candidates_count' => 0,
        ]);
    }

    $ok = Item::factory()->create([
        'code' => 'OK-AUTO-LINK',
        'jubelio_item_id' => null,
    ]);

    JubelioItemLinkAttempt::query()->create([
        'item_id' => $ok->id,
        'outcome' => JubelioItemLinkAttempt::OUTCOME_NO_MATCH,
        'search_q' => 'OK-AUTO-LINK',
        'candidates_count' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('jubelio.item-links.index', ['view' => 'items', 'link' => 'auto_failed', 'q' => 'AUTO-LINK']))
        ->assertSuccessful()
        ->assertSee('FAIL-AUTO-LINK', false)
        ->assertDontSee('OK-AUTO-LINK', false);
});
