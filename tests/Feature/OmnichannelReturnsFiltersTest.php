<?php

use App\Models\Addrbook;
use App\Models\OmnichannelCourierMappingEntry;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelCourierMapping;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelReturnsListFilters;
use App\Services\PermissionGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    if (! User::query()->whereKey(User::SUPERADMIN_ID)->exists()) {
        User::factory()->create(['id' => User::SUPERADMIN_ID]);
    }

    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.max_age_days' => 30,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
});

function seedReturnsFilterDataset(): array
{
    $whA = Addrbook::factory()->warehouse()->create(['name' => 'Returns WH A']);
    $whB = Addrbook::factory()->warehouse()->create(['name' => 'Returns WH B']);
    $now = now()->subDays(3);

    $shopee = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RET-FILT-SHOPEE',
        'shop_ref' => 'shop-ret-a',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $whA->id,
        'shipping_agent' => 'JNE Reguler',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $tiktok = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => null,
        'order_ref' => 'RET-FILT-TT',
        'shop_ref' => 'shop-ret-b',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $whB->id,
        'shipping_agent' => 'JNT Reguler',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $tokopedia = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TOKOPEDIA',
        'order_ref' => 'RET-FILT-TP',
        'shop_ref' => 'shop-ret-tp',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $whA->id,
        'shipping_agent' => 'JNE Reguler',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);

    $old = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => 'RET-FILT-OLD',
        'shop_ref' => 'shop-ret-a',
        'order_status' => 'TO_RETURN',
        'aria_warehouse_id' => $whA->id,
        'shipping_agent' => 'SiCepat Ekonomis',
        'last_event_at' => now()->subDays(15),
        'first_received_at' => now()->subDays(15),
        'marketplace_ordered_at' => now()->subDays(15),
    ]);

    return compact('whA', 'whB', 'shopee', 'tiktok', 'tokopedia', 'old');
}

function defaultReturnsFilters(array $overrides = []): array
{
    return app(OmnichannelReturnsListFilters::class)->parseFilters(
        Request::create('/', 'GET', array_merge([
            'channel' => 'all',
            'status' => 'all',
        ], $overrides)),
    );
}

function returnListRefs(array $overrides = [], ?User $viewer = null): array
{
    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);

    return $workflow->listQuery(defaultReturnsFilters($overrides), $viewer)->pluck('order_ref')->all();
}

it('parses returns filters from query string', function () {
    $parsed = app(OmnichannelReturnsListFilters::class)->parseFilters(Request::create('/', 'GET', [
        'channel' => 'tokopedia',
        'invoice' => 'RT-SP-1',
        'order_ref' => 'ABC',
        'warehouse_id' => '12',
        'shipping_agent' => 'J&T Reguler',
        'shop_ref' => 'shop-1',
        'date_from' => '2026-01-01',
        'date_to' => '2026-01-31',
    ]));

    expect($parsed['channel'])->toBe('tokopedia')
        ->and($parsed['invoice'])->toBe('RT-SP-1')
        ->and($parsed['order_ref'])->toBe('ABC')
        ->and($parsed['warehouse_id'])->toBe(12)
        ->and($parsed['shipping_agent'])->toBe('J&T Reguler')
        ->and($parsed['shop_ref'])->toBe('shop-1');
});

it('filters returns by channel including tokopedia split', function () {
    seedReturnsFilterDataset();
    $user = User::query()->findOrFail(User::SUPERADMIN_ID);

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['channel' => 'shopee', 'status' => 'all']))
        ->assertOk()
        ->assertSee('RET-FILT-SHOPEE', false)
        ->assertDontSee('RET-FILT-TT', false)
        ->assertDontSee('RET-FILT-TP', false);

    expect(returnListRefs(['channel' => 'tiktok']))
        ->toContain('RET-FILT-TT')
        ->not->toContain('RET-FILT-TP', 'RET-FILT-SHOPEE');

    expect(returnListRefs(['channel' => 'tokopedia']))
        ->toBe(['RET-FILT-TP']);
});

it('filters returns by date range without hiding rows when dates empty', function () {
    seedReturnsFilterDataset();

    $allRefs = returnListRefs();

    expect($allRefs)->toContain('RET-FILT-OLD', 'RET-FILT-SHOPEE');

    $recentRefs = returnListRefs([
        'date_from' => now()->subDays(7)->toDateString(),
        'date_to' => now()->toDateString(),
    ]);

    expect($recentRefs)->toContain('RET-FILT-SHOPEE')
        ->and($recentRefs)->not->toContain('RET-FILT-OLD');
});

it('filters returns by warehouse and respects omnichannel warehouse ACL', function () {
    $data = seedReturnsFilterDataset();

    $scoped = User::factory()->create(['all_omnichannel_warehouses' => false]);
    $scoped->omnichannelWarehouses()->sync([$data['whA']->id]);

    expect(returnListRefs([], $scoped))
        ->toContain('RET-FILT-SHOPEE', 'RET-FILT-TP')
        ->not->toContain('RET-FILT-TT');

    $superadmin = User::query()->findOrFail(User::SUPERADMIN_ID);
    expect(returnListRefs(['warehouse_id' => $data['whB']->id], $superadmin))
        ->toEqual(['RET-FILT-TT']);
});

it('filters returns by kurir with alias expansion', function () {
    seedReturnsFilterDataset();

    if (Schema::hasTable('omnichannel_courier_mappings')) {
        OmnichannelCourierMappingEntry::query()->updateOrCreate(
            ['slug' => 'jnt_reguler_test'],
            [
                'label' => 'J&T Reguler',
                'aliases' => ['JNT Reguler'],
                'in_filter' => true,
                'sort_order' => 10,
            ],
        );
        app(OmnichannelCourierMapping::class)->bustCache();
    }

    $refs = returnListRefs(['shipping_agent' => 'J&T Reguler']);

    expect($refs)->toContain('RET-FILT-TT')
        ->and($refs)->not->toContain('RET-FILT-SHOPEE');
});

it('filters returns by order_ref search without workflow tab gate', function () {
    $data = seedReturnsFilterDataset();
    $user = User::query()->findOrFail(User::SUPERADMIN_ID);

    $data['shopee']->update(['return_verified_at' => now(), 'return_verified_by' => $user->id]);

    expect(returnListRefs(['status' => 'pending_verification']))->not->toContain('RET-FILT-SHOPEE');

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'pending_verification',
            'order_ref' => 'RET-FILT-SHOPEE',
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-row-'.$data['shopee']->id.'"', false);
});

it('preserves list filters on workflow tab links and reset clears them', function () {
    $user = User::query()->findOrFail(User::SUPERADMIN_ID);
    seedReturnsFilterDataset();
    $whA = Addrbook::query()->where('name', 'Returns WH A')->firstOrFail();

    $html = actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'channel' => 'shopee',
            'warehouse_id' => $whA->id,
            'shipping_agent' => 'JNE Reguler',
            'date_from' => now()->subDays(7)->toDateString(),
        ]))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('warehouse_id='.$whA->id)
        ->and($html)->toContain('shipping_agent=JNE')
        ->and($html)->toContain('date_from=');

    actingAs($user)
        ->get(route('omnichannel.returns.index'))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-filter-channel"', false);

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['channel' => 'shopee']))
        ->assertOk()
        ->assertSee('RET-FILT-SHOPEE', false);
});

it('returns tab counts respect the gudang filter', function () {
    $data = seedReturnsFilterDataset();
    $user = User::query()->findOrFail(User::SUPERADMIN_ID);

    $counts = app(OmnichannelMarketplaceReturnWorkflow::class)->statsCounts(
        defaultReturnsFilters(['warehouse_id' => $data['whB']->id]),
        $user,
    );
    expect($counts['pending_verification'])->toBe(1);

    // The open tab shows the total of its own list.
    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'all',
            'warehouse_id' => $data['whB']->id,
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-tab-count-pending_verification">1<', false)
        ->assertSee('data-testid="omnichannel-returns-tab-count-all">1<', false);
});
