<?php

use App\Models\User;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelReturnWorkflowStatusFilter;
use Illuminate\Http\Request;
use function Pest\Laravel\actingAs;

beforeEach(function () {
    config([
        'marketplace.post_return.enabled' => true,
        'marketplace.post_return.max_age_days' => 30,
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
    ]);
});

function seedReturnWorkflowListRow(string $orderRef, array $extra = []): \App\Models\MarketplaceChannelOrder
{
    $now = now();

    return createMarketplaceChannelOrder(array_merge([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-multi',
        'order_status' => 'TO_RETURN',
        'last_event_at' => $now,
        'first_received_at' => $now,
        'marketplace_ordered_at' => $now,
    ], $extra));
}

it('returns union of rows for multi workflow status filter', function () {
    $user = User::factory()->create(['id' => 1]);

    seedReturnWorkflowListRow('RET-MULTI-PENDING');
    seedReturnWorkflowListRow('RET-MULTI-VERIFIED', [
        'return_verified_at' => now(),
        'return_verified_by' => $user->id,
    ]);
    seedReturnWorkflowListRow('RET-MULTI-POSTED', [
        'posted_return_transaction_id' => 12345,
    ]);

    $resolution = app(OmnichannelReturnWorkflowStatusFilter::class)->resolveFromRequest(Request::create('/', 'GET', [
        'status' => ['pending_verification', 'verified'],
    ]));

    expect($resolution['mode'])->toBe('union')
        ->and($resolution['tokens'])->toEqual(['pending_verification', 'verified']);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    $filters = [
        'channel' => 'all',
        'invoice' => '',
        'status' => $resolution['status'],
        'workflow_status' => $resolution,
        'workflow_status_tokens' => $resolution['tokens'],
    ];

    $refs = $workflow->listQuery($filters)->pluck('order_ref')->all();

    expect($refs)->toContain('RET-MULTI-PENDING', 'RET-MULTI-VERIFIED')
        ->and($refs)->not->toContain('RET-MULTI-POSTED');
});

it('lists all workflow statuses when legacy status tab is all', function () {
    $user = User::factory()->create(['id' => 1]);

    seedReturnWorkflowListRow('RET-ALL-PENDING');
    seedReturnWorkflowListRow('RET-ALL-VERIFIED', [
        'return_verified_at' => now(),
        'return_verified_by' => $user->id,
    ]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    $resolution = app(OmnichannelReturnWorkflowStatusFilter::class)->resolveFromRequest(Request::create('/', 'GET', [
        'status' => 'all',
    ]));

    $filters = [
        'channel' => 'all',
        'invoice' => '',
        'status' => $resolution['status'],
        'workflow_status' => $resolution,
    ];

    $refs = $workflow->listQuery($filters)->pluck('order_ref')->all();

    expect($refs)->toContain('RET-ALL-PENDING', 'RET-ALL-VERIFIED');
});

it('renders workflow status multi-select on returns page', function () {
    $user = User::factory()->create(['id' => 1]);
    seedReturnWorkflowListRow('RET-MULTI-UI');

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => ['pending_verification', 'verified'],
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-workflow-status-filter"', false)
        ->assertSee('data-testid="omnichannel-returns-workflow-status-pending_verification"', false)
        ->assertSee('RET-MULTI-UI', false);
});

it('preserves channel and dates when filtering with multi status via http', function () {
    $user = User::factory()->create(['id' => 1]);
    $now = now();
    $pending = seedReturnWorkflowListRow('RET-PRESERVE-OK', [
        'marketplace_ordered_at' => $now,
    ]);
    seedReturnWorkflowListRow('RET-PRESERVE-OTHER', [
        'channel' => 'tiktok',
        'order_status' => 'TO_RETURN',
    ]);

    actingAs($user)
        ->get(route('omnichannel.returns.index', [
            'status' => ['pending_verification'],
            'channel' => 'shopee',
            'date_from' => $now->copy()->subDay()->format('Y-m-d'),
            'date_to' => $now->copy()->addDay()->format('Y-m-d'),
        ]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-row-'.$pending->id.'"', false)
        ->assertSee('RET-PRESERVE-OK', false)
        ->assertDontSee('RET-PRESERVE-OTHER', false);
});