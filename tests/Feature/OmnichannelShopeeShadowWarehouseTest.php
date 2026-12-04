<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Omnichannel;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'platform_location_id')) {
        $this->markTestSkipped('Run migration 2026_11_24_140000_add_warehouse_persist_columns_to_marketplace_channel_orders');
    }

    Permission::findOrCreate(Omnichannel::getPermissions()['view'], 'web');
});

it('shows shadow ringkasan warehouse from channel order persisted keys not raw item_list', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['view']);

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'Online - WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'Store - CITOS']);
    $shopRef = '76610113';
    $orderRef = '261203UH3RU99V';

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00UUL4Z',
        'platform_warehouse_name' => 'Online - WTC',
        'warehouse_id' => $wtc->id,
    ]);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => $shopRef,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'ID00XPBYZ',
        'platform_warehouse_name' => 'Store - CITOS',
        'warehouse_id' => $citos->id,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => $shopRef,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'platform_location_id' => 'ID00UUL4Z',
        'aria_warehouse_id' => $wtc->id,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => (int) $shopRef,
        'external_order_sn' => $orderRef,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_NATIVE_ONLY,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => ['line_count' => 1, 'lines' => [['sku' => 'SKU1', 'qty' => 1, 'amount' => 1]]],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'item_list' => [
                            ['product_location_id' => ['ID00XPBYZ']],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => now(),
        'updated_at' => now(),
    ]);

    $html = $this->actingAs($user)
        ->get(route('omnichannel.shopee.show', $orderRef))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-shadow-warehouse"', false)
        ->getContent();

    expect($html)->toContain('Online - WTC')
        ->and($html)->not->toContain('Store - CITOS');
});