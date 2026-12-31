<?php

use App\Models\User;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.max_age_days' => 30,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
});

function seedReturnPlatformStatusRow(string $orderRef, string $orderStatus): \App\Models\MarketplaceChannelOrder
{
    $now = now();

    return createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-platform-status',
        'order_status' => $orderStatus,
        // Handed to the courier: a cancelled order is on the Returns page only when its parcel left.
        'ready_to_ship_cleared_at' => $now,
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ]);
}

it('filters returns list by platform order_status partial match case-insensitively', function () {
    $user = User::factory()->create(['id' => 1]);

    seedReturnPlatformStatusRow('RET-PLAT-TO-RETURN', 'TO_RETURN');
    seedReturnPlatformStatusRow('RET-PLAT-CANCEL', 'CANCELLED');

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => 'all',
            'order_status' => 'to_ret',
        ]))
        ->assertOk()
        ->assertSee('RET-PLAT-TO-RETURN')
        ->assertDontSee('RET-PLAT-CANCEL');
});

it('applies platform order_status filter in return list query', function () {
    seedReturnPlatformStatusRow('RET-Q-TO-RETURN', 'TO_RETURN');
    seedReturnPlatformStatusRow('RET-Q-CANCEL', 'CANCELLED');

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    $refs = $workflow->listQuery([
        'channel' => 'all',
        'invoice' => '',
        'status' => 'all',
        'workflow_status' => ['mode' => 'legacy', 'status' => 'all', 'tokens' => []],
        'order_status' => 'cancel',
    ])->pluck('order_ref')->all();

    expect($refs)->toContain('RET-Q-CANCEL')
        ->and($refs)->not->toContain('RET-Q-TO-RETURN');
});
