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

function omnichannelMarkReadyFixtures(bool $withUnduh = false): array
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
        'awb_document_requested_at' => now()->subHours(2),
        'awb_document_ready_at' => now()->subHour(),
        'awb_printed_at' => $withUnduh ? now()->subHour() : null,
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

it('rejects mark-ready when minta awb not done', function () {
    [$user, $warehouse, $order] = omnichannelMarkReadyFixtures();
    $order->update([
        'awb_document_requested_at' => null,
        'awb_document_ready_at' => null,
        'awb_printed_at' => null,
    ]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.mark-awb-ready', ['channel' => 'shopee', 'orderRef' => 'MR-SHOPEE-1']))
        ->assertRedirect()
        ->assertSessionHas('error');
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

it('marks multiple shopee orders ready via bulk post from orders list', function () {
    [$user, $warehouse, $order] = omnichannelMarkReadyFixtures();

    $orderTwo = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'MR-SHOPEE-2',
        'shop_ref' => '90100',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => $warehouse->id,
        'awb_document_requested_at' => now()->subHour(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'order_ref' => 'MR-SHOPEE']))
        ->assertSuccessful()
        ->assertSee('data-testid="omnichannel-mark-awb-ready-button"', false)
        ->assertSee('Lewati scan → Siap kirim', false);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-mark-awb-ready'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => 'MR-SHOPEE-1', 'shop_ref' => '90100'],
                ['channel' => 'shopee', 'order_ref' => 'MR-SHOPEE-2', 'shop_ref' => '90100'],
                ['channel' => 'tiktok', 'order_ref' => 'TT-SKIP-1', 'shop_ref' => 'cipher'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($order->fresh()->awb_scanned_at)->not->toBeNull()
        ->and($orderTwo->fresh()->awb_scanned_at)->not->toBeNull();
});

it('bulk mark-ready reports error when no row qualifies', function () {
    [$user, $warehouse, $order] = omnichannelMarkReadyFixtures();
    $order->update(['awb_scanned_at' => now(), 'awb_scanned_by' => $user->id]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.bulk-mark-awb-ready'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => 'MR-SHOPEE-1', 'shop_ref' => '90100'],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHas('error');
});

it('moves to ready to ship after lewati scan without unduh awb', function () {
    [$user, $warehouse, $order] = omnichannelMarkReadyFixtures(withUnduh: false);

    $ops = app(MarketplaceChannelOrderOpsBucket::class);
    expect($order->awb_printed_at)->toBeNull();

    $this->actingAs($user)
        ->post(route('omnichannel.orders.mark-awb-ready', ['channel' => 'shopee', 'orderRef' => 'MR-SHOPEE-1']))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->awb_scanned_at)->not->toBeNull()
        ->and($order->awb_printed_at)->toBeNull()
        ->and($ops->resolveOpsBucketCodeForOrder($order))
        ->toBe(MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP);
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