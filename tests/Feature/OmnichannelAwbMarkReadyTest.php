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
});

function omnichannelMarkReadyFixtures(): array
{
    $user = User::factory()->create();
    $user->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'WH Mark Ready']);

    Shopeesync::query()->create([
        'shop_id' => 90100,
        'warehouse_id' => $warehouse->id,
        'shopee_location_id' => 'LOC-MR',
        'shopee_warehouse_id' => 90100,
        'shopee_warehouse_name' => 'Shopee MR',
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MR-SHOPEE-1',
        'shop_ref' => '90100',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_printed_at' => now()->subHour(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    return [$user, $warehouse, $order];
}

it('marks shopee order ready via web post without barcode scan', function () {
    [$user, $warehouse, $order] = omnichannelMarkReadyFixtures();

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($ops->resolveOpsBucketCodeForOrder($order->fresh()))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => 'MR-SHOPEE-1']))
        ->assertSuccessful()
        ->assertSee('data-testid="omnichannel-order-mark-awb-ready"', false)
        ->assertSee('Lewati scan → Siap kirim', false);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.mark-awb-ready', ['channel' => 'shopee', 'orderRef' => 'MR-SHOPEE-1']))
        ->assertRedirect(route('omnichannel.shopee.show', 'MR-SHOPEE-1'))
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($order->awb_scanned_by)->toBe($user->id)
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.show', ['channel' => 'shopee', 'orderRef' => 'MR-SHOPEE-1']))
        ->assertSuccessful()
        ->assertDontSee('data-testid="omnichannel-order-mark-awb-ready"', false);
});

it('marks shopee order ready via mobile mark-ready endpoint', function () {
    [$user, $warehouse, $order] = omnichannelMarkReadyFixtures();

    $ops = app(MarketplaceChannelOrderOpsBucket::class);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan/mark-ready', [
        'warehouse_id' => $warehouse->id,
        'channel' => 'shopee',
        'order_ref' => 'MR-SHOPEE-1',
    ])
        ->assertOk()
        ->assertJsonPath('order.order_ref', 'MR-SHOPEE-1');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
});

it('rejects mobile mark-ready when order already scanned', function () {
    [$user, $warehouse, $order] = omnichannelMarkReadyFixtures();
    $order->update([
        'awb_scanned_at' => now(),
        'awb_scanned_by' => $user->id,
    ]);

    $this->actingAs($user, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan/mark-ready', [
        'warehouse_id' => $warehouse->id,
        'order_id' => $order->id,
    ])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Pesanan sudah discan.');
});

it('requires omnichannel-orders permission for mobile mark-ready', function () {
    [$user, $warehouse, $order] = omnichannelMarkReadyFixtures();
    $plainUser = User::factory()->create();

    $this->actingAs($plainUser, 'sanctum')->postJson('/api/mobile/v1/omnichannel/awb-scan/mark-ready', [
        'warehouse_id' => $warehouse->id,
        'order_id' => $order->id,
    ])
        ->assertForbidden();
});