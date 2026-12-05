<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Shopeesync;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\PermissionGenerator;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_scanned_at')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_05_180000_add_awb_scan_columns_to_marketplace_channel_orders.php',
        ]);
    }
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_document_requested_at')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_11_24_220000_add_awb_document_ready_columns_to_marketplace_channel_orders.php',
        ]);
    }
});

it('requires omnichannel-orders permission for awb scan options', function () {
    User::factory()->create();
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/mobile/v1/omnichannel/awb-scan/options')
        ->assertForbidden();
});

it('scans shopee order by tracking and moves ops bucket to ready to ship', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH Scan']);

    Shopeesync::query()->create([
        'shop_id' => 90001,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-SCAN',
        'shopee_warehouse_id' => 90001,
        'shopee_warehouse_name' => 'Shopee Test',
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '241205ABC123',
        'shop_ref' => '90001',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHours(2),
        'awb_printed_at' => now()->subHour(),
        'tracking_number' => 'SPX-SCAN-001',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order->fresh()))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['SPX-SCAN-001'],
    ]);

    $response->assertCreated()
        ->assertJsonCount(1, 'created')
        ->assertJsonPath('created.0.order_ref', '241205ABC123');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($order->awb_scanned_by)->toBe($user->id)
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('skips shopee scan when minta awb not done', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90002,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-2',
        'shopee_warehouse_id' => 90002,
        'shopee_warehouse_name' => 'Shopee Test 2',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'NO-AWB-PRINT',
        'shop_ref' => '90002',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['NO-AWB-PRINT'],
    ])
        ->assertOk()
        ->assertJsonCount(0, 'created')
        ->assertJsonCount(1, 'skipped')
        ->assertJsonPath('skipped.0.reason', 'Minta AWB dulu di Current orders.');
});

it('accepts tiktok scan for audit without awb printed', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90003,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-3',
        'shopee_warehouse_id' => 90003,
        'shopee_warehouse_name' => 'Shopee Map TikTok WH',
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => 'TT-AUDIT-1',
        'shop_ref' => 'cipher-1',
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['TT-AUDIT-1'],
    ])
        ->assertCreated()
        ->assertJsonCount(1, 'created');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull();

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('resolves order by order_ref barcode', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create();
    Shopeesync::query()->create([
        'shop_id' => 90004,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-4',
        'shopee_warehouse_id' => 90004,
        'shopee_warehouse_name' => 'Shopee Ref',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'ORDERSN-55',
        'shop_ref' => '90004',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHour(),
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan', [
        'warehouse_id' => $warehouse->id,
        'barcodes' => ['SP-ORDERSN-55'],
    ])
        ->assertCreated()
        ->assertJsonPath('created.0.order_ref', 'ORDERSN-55');
});

it('exposes scan_omnichannel_awb in mobile actions when omnichannel-orders is granted', function () {
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/mobile/v1/me');

    $response->assertSuccessful();
    expect($response->json('mobile_actions'))->toContain('scan_omnichannel_awb');
});