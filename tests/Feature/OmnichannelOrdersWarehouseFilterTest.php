<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Shopeesync;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->user = User::factory()->create();
    expect($this->user->is_superadmin)->toBeTrue();
    Cache::forget('omnichannel.webhook.warehouse_options');
});

it('narrows orders view by mapped warehouse via shop_ref and aria_warehouse_id', function () {
    $warehouseA = Addrbook::factory()->warehouse()->create(['name' => 'Filter Gudang A']);
    $warehouseB = Addrbook::factory()->warehouse()->create(['name' => 'Filter Gudang B']);

    Shopeesync::factory()->create([
        'warehouse_id' => $warehouseA->id,
        'shop_id' => 88001,
    ]);
    Shopeesync::factory()->create([
        'warehouse_id' => $warehouseB->id,
        'shop_id' => 88002,
    ]);

    $orderedAt = now()->subDay();

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'WH-FILTER-A-SHOP',
        'shop_ref' => '88001',
        'order_status' => 'READY_TO_SHIP',
        'marketplace_ordered_at' => $orderedAt,
        'last_event_at' => $orderedAt,
        'first_received_at' => $orderedAt,
        'aria_warehouse_id' => 0,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'WH-FILTER-B-ARIA',
        'shop_ref' => 'unmapped-shop',
        'order_status' => 'READY_TO_SHIP',
        'marketplace_ordered_at' => $orderedAt,
        'last_event_at' => $orderedAt,
        'first_received_at' => $orderedAt,
        'aria_warehouse_id' => $warehouseB->id,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'WH-FILTER-OTHER',
        'shop_ref' => '88002',
        'order_status' => 'READY_TO_SHIP',
        'marketplace_ordered_at' => $orderedAt,
        'last_event_at' => $orderedAt,
        'first_received_at' => $orderedAt,
        'aria_warehouse_id' => 0,
    ]);

    $query = [
        'view' => 'orders',
        'channel' => 'shopee',
        'ops_bucket' => 'all',
        'warehouse_id' => $warehouseA->id,
        'date_from' => now()->subDays(7)->format('Y-m-d'),
        'date_to' => now()->format('Y-m-d'),
    ];

    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', $query))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-orders-warehouse-select"', false)
        ->assertSee('WH-FILTER-A-SHOP', false)
        ->assertDontSee('WH-FILTER-B-ARIA', false)
        ->assertDontSee('WH-FILTER-OTHER', false);

    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', array_merge($query, [
            'warehouse_id' => $warehouseB->id,
        ])))
        ->assertOk()
        ->assertSee('WH-FILTER-B-ARIA', false)
        ->assertSee('WH-FILTER-OTHER', false)
        ->assertDontSee('WH-FILTER-A-SHOP', false);
});

it('preserves warehouse_id on orders pagination links', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Paginate WH']);
    Shopeesync::factory()->create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 77001,
    ]);

    $orderedAt = now()->subDay();
    for ($i = 1; $i <= 11; $i++) {
        MarketplaceChannelOrder::query()->create([
            'channel' => 'shopee',
            'order_ref' => 'WH-PAGE-'.$i,
            'shop_ref' => '77001',
            'order_status' => 'READY_TO_SHIP',
            'marketplace_ordered_at' => $orderedAt,
            'last_event_at' => $orderedAt,
            'first_received_at' => $orderedAt,
        ]);
    }

    $this->actingAs($this->user)
        ->get(route('omnichannel.orders.index', [
            'view' => 'orders',
            'warehouse_id' => $warehouse->id,
            'per_page' => 10,
            'date_from' => now()->subDays(7)->format('Y-m-d'),
            'date_to' => now()->format('Y-m-d'),
        ]))
        ->assertOk()
        ->assertSee('warehouse_id='.$warehouse->id, false);
});