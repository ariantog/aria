<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\Omnichannel;
use App\Models\User;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
});

it('orders list exposes awb downloadable alpine helpers for mixed selection', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $now = now();

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'AWB-READY-MIX',
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'marketplace_ordered_at' => $now,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'awb_document_ready_at' => $now,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => 'AWB-HANDOFF-ONLY',
        'shop_ref' => 'cipher-1',
        'order_status' => 'AWAITING_COLLECTION',
        'marketplace_ordered_at' => $now,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'awb_document_ready_at' => $now,
        'awb_printed_at' => $now,
        'ready_to_ship_cleared_at' => null,
    ]);

    $this->actingAs($user)
        ->get(route('omnichannel.orders.index', ['view' => 'orders', 'ops_bucket' => 'all']))
        ->assertOk()
        ->assertSee('rowAwbDownloadable', false)
        ->assertSee('canSubmitAwbDownload', false)
        ->assertSee('awbDownloadableSelectedCount', false);
});
