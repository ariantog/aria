<?php

use App\Models\Addrbook;
use App\Models\Omnichannel;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderWarehouseRelocation;
use App\Services\Marketplace\OmnichannelOrderDetailReader;
use App\Services\PermissionGenerator;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::firstOrCreate(['name' => Omnichannel::getPermissions()['orders'], 'guard_name' => 'web']);
});

it('includes warehouse relocation timeline in order detail payload', function () {
    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'RELOC-DETAIL-1',
        'shop_ref' => '76610113',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'warehouse_relocation_log' => [
            [
                'at' => now()->subHour()->toAtomString(),
                'prev_aria_warehouse_id' => $wtc->id,
                'aria_warehouse_id' => $citos->id,
                'prev_platform_location_id' => 'ID00UUL4Z',
                'platform_location_id' => 'ID00XPBYZ',
                'before_json' => [
                    'aria_warehouse_id' => $wtc->id,
                    'platform_location_id' => 'ID00UUL4Z',
                ],
                'after_json' => [
                    'aria_warehouse_id' => $citos->id,
                    'platform_location_id' => 'ID00XPBYZ',
                    'shopee' => ['product_location_ids' => ['ID00XPBYZ']],
                ],
            ],
        ],
    ]);

    $detail = app(OmnichannelOrderDetailReader::class)->build('shopee', 'RELOC-DETAIL-1');
    $relocation = $detail['warehouse_relocation'] ?? null;

    expect($relocation)->toBeArray()
        ->and($relocation['entries'] ?? null)->toHaveCount(1)
        ->and($relocation['entries'][0]['from_aria_name'] ?? null)->toBe('Online - WTC')
        ->and($relocation['entries'][0]['to_aria_name'] ?? null)->toBe('Store - CITOS')
        ->and($relocation['entries'][0]['pickup_proof_changed'] ?? false)->toBeTrue()
        ->and($relocation['entries'][0]['has_proof_json'] ?? false)->toBeTrue();
});

it('renders relocation timeline for omnichannel orders and hides raw json from non-superadmin', function () {
    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'RELOC-BLADE-1',
        'shop_ref' => '101',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'warehouse_relocation_log' => [
            [
                'at' => now()->toAtomString(),
                'prev_aria_warehouse_id' => $wtc->id,
                'aria_warehouse_id' => $citos->id,
                'prev_platform_location_id' => 'ID00UUL4Z',
                'platform_location_id' => 'ID00XPBYZ',
                'before_json' => ['platform_location_id' => 'ID00UUL4Z'],
                'after_json' => ['platform_location_id' => 'ID00XPBYZ'],
            ],
        ],
    ]);

    User::factory()->create(['id' => 1, 'username' => 'superadmin-reloc']);

    $opsUser = User::factory()->create(['username' => 'ops-reloc']);
    $opsUser->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $opsHtml = $this->actingAs($opsUser)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => 'RELOC-BLADE-1']))
        ->assertOk()
        ->getContent();

    expect($opsHtml)->toContain('data-testid="omnichannel-order-warehouse-relocation-timeline"')
        ->and($opsHtml)->toContain('Online - WTC')
        ->and($opsHtml)->not->toContain('data-testid="omnichannel-order-warehouse-relocation-proof-json"');

    $adminHtml = $this->actingAs(User::query()->findOrFail(1))
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => 'RELOC-BLADE-1']))
        ->assertOk()
        ->getContent();

    expect($adminHtml)->toContain('data-testid="omnichannel-order-warehouse-relocation-proof-json"')
        ->and($adminHtml)->toContain('Sebelum (before_json)');
});

it('strips proof json keys via relocation helper and purge command dry-run', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'RELOC-PURGE-1',
        'shop_ref' => '102',
        'order_status' => 'SHIPPED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'warehouse_relocation_log' => [
            [
                'at' => now()->toAtomString(),
                'prev_aria_warehouse_id' => 1,
                'aria_warehouse_id' => 2,
                'before_json' => ['aria_warehouse_id' => 1],
                'after_json' => ['aria_warehouse_id' => 2],
            ],
        ],
    ]);

    $service = app(MarketplaceChannelOrderWarehouseRelocation::class);
    $stripped = $service->stripProofJsonFromLog(is_array($order->warehouse_relocation_log) ? $order->warehouse_relocation_log : []);

    expect($stripped[0])->not->toHaveKey('before_json')
        ->and($stripped[0])->not->toHaveKey('after_json')
        ->and($stripped[0]['aria_warehouse_id'] ?? null)->toBe(2);

    $this->artisan('omnichannel:purge-warehouse-relocation-json', ['--order' => 'RELOC-PURGE-1'])
        ->assertSuccessful();

    $order->refresh();
    expect($order->warehouse_relocation_log[0] ?? [])->toHaveKey('before_json');
});
