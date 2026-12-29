<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceReturnWorkflow;
use App\Services\Marketplace\OmnichannelPostReturnEligibility;
use App\Services\Marketplace\TikTokPostShipReturnDetector;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    config([
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
        'marketplace.post_return.max_age_days' => 30,
    ]);
});

it('passes return gate when return_line_items live only under order_detail', function () {
    $orderRef = '586686735397061921';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'COMPLETED',
        'expected_sell_invoice' => 'TT-'.$orderRef.'-32327',
        'posted_transaction_id' => 1,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(4),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'idempotency_key' => 'tt-return-lines-in-order-detail',
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'COMPLETED',
                'order_detail' => [
                    'id' => $orderRef,
                    'order_status' => 'COMPLETED',
                    'line_items' => [[
                        'seller_sku' => 'SKU-LIVE',
                        'display_status' => 'COMPLETED',
                        'quantity' => 1,
                    ]],
                    'return_line_items' => [[
                        'seller_sku' => 'SKU-LIVE',
                        'return_quantity' => 1,
                        'display_status' => 'RETURNED',
                    ]],
                ],
            ],
        ],
    ]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    $eligibility = app(OmnichannelPostReturnEligibility::class);

    expect(app(TikTokPostShipReturnDetector::class)->orderHasPostShipReturnSignal($order))->toBeTrue()
        ->and($eligibility->passesReturnGate($order))->toBeTrue()
        ->and($workflow->passesReturnGateForVerify($order, false))->toBeTrue()
        ->and($workflow->requiresCompletedReturnVerifyConfirm($order))->toBeFalse();
});

it('passes return gate for COMPLETED tiktok order when order_detail has cancel_reason', function () {
    $orderRef = '587576896772736800';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'COMPLETED',
        'expected_sell_invoice' => 'TT-'.$orderRef.'-32327',
        'posted_transaction_id' => 1,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
        'marketplace_ordered_at' => now()->subDays(5),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'idempotency_key' => 'tt-completed-return-detail',
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'COMPLETED',
                'order_detail' => [
                    'id' => $orderRef,
                    'order_status' => 'COMPLETED',
                    'cancel_reason' => 'Buyer changed mind',
                    'line_items' => [[
                        'seller_sku' => 'SKU-1',
                        'display_status' => 'COMPLETED',
                        'quantity' => 1,
                    ]],
                ],
            ],
        ],
    ]);

    $detector = app(TikTokPostShipReturnDetector::class);
    $eligibility = app(OmnichannelPostReturnEligibility::class);

    expect($detector->orderHasPostShipReturnSignal($order))->toBeTrue()
        ->and($eligibility->passesReturnGate($order))->toBeTrue()
        ->and($eligibility->rejectReason($order))->toBe('Belum diverifikasi penerimaan fisik.');
});

it('passes return gate for COMPLETED tiktok when webhook history recorded CANCEL before COMPLETED', function () {
    $orderRef = '587576896772736801';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'order_status' => 'COMPLETED',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-cancel-hist',
        'order_status' => 'CANCEL',
        'received_at' => now()->subDay(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'CANCEL',
            ],
        ],
    ]);

    expect(app(TikTokPostShipReturnDetector::class)->orderHasPostShipReturnSignal($order))->toBeTrue()
        ->and(app(OmnichannelPostReturnEligibility::class)->passesReturnGate($order))->toBeTrue();
});

it('passes return gate when newest webhook detail is clean but older webhook has cancel_reason', function () {
    $orderRef = '587576896772736803';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'order_status' => 'COMPLETED',
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(2),
        'marketplace_ordered_at' => now()->subDays(3),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-older-cancel-detail',
        'order_status' => 'COMPLETED',
        'received_at' => now()->subDay(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'COMPLETED',
                'order_detail' => [
                    'id' => $orderRef,
                    'order_status' => 'COMPLETED',
                    'cancel_reason' => 'Fully refunded post delivery',
                    'line_items' => [[
                        'seller_sku' => 'SKU-OLD',
                        'display_status' => 'CANCELLED',
                        'quantity' => 1,
                    ]],
                ],
            ],
        ],
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-newer-clean-detail',
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'COMPLETED',
                'order_detail' => [
                    'id' => $orderRef,
                    'order_status' => 'COMPLETED',
                    'line_items' => [[
                        'seller_sku' => 'SKU-OLD',
                        'display_status' => 'COMPLETED',
                        'quantity' => 1,
                    ]],
                ],
            ],
        ],
    ]);

    expect(app(TikTokPostShipReturnDetector::class)->orderHasPostShipReturnSignal($order))->toBeTrue()
        ->and(app(OmnichannelPostReturnEligibility::class)->passesReturnGate($order))->toBeTrue();
});

it('passes return gate for IN_TRANSIT tiktok when webhook history recorded CANCEL', function () {
    $orderRef = '587717515020895291';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'IN_TRANSIT',
        'expected_sell_invoice' => 'TT-'.$orderRef.'-32327',
        'posted_transaction_id' => 1,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
        'marketplace_ordered_at' => now()->subDays(5),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-intransit-cancel-hist',
        'order_status' => 'CANCEL',
        'received_at' => now()->subHours(2),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'CANCEL',
            ],
        ],
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-intransit-latest',
        'order_status' => 'IN_TRANSIT',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'IN_TRANSIT',
            ],
        ],
    ]);

    $detector = app(TikTokPostShipReturnDetector::class);
    $eligibility = app(OmnichannelPostReturnEligibility::class);
    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);

    expect($detector->orderHasPostShipReturnSignal($order))->toBeTrue()
        ->and($eligibility->passesReturnGate($order))->toBeTrue()
        ->and($workflow->hasReturnSignal($order))->toBeTrue();
});

it('passes return gate for IN_TRANSIT tiktok when stored order_detail has cancel_reason', function () {
    $orderRef = '587717515020895292';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-intransit-detail-cancel',
        'order_status' => 'IN_TRANSIT',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'IN_TRANSIT',
                'order_detail' => [
                    'id' => $orderRef,
                    'order_status' => 'IN_TRANSIT',
                    'cancel_reason' => 'Buyer return in transit',
                    'line_items' => [[
                        'seller_sku' => 'SKU-R',
                        'display_status' => 'IN_TRANSIT',
                        'quantity' => 1,
                    ]],
                ],
            ],
        ],
    ]);

    expect(app(TikTokPostShipReturnDetector::class)->orderHasPostShipReturnSignal($order))->toBeTrue()
        ->and(app(OmnichannelPostReturnEligibility::class)->passesReturnGate($order))->toBeTrue();
});

it('does not pass return gate for IN_TRANSIT tiktok without cancel or refund detail', function () {
    $orderRef = '587717515020895293';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'order_status' => 'IN_TRANSIT',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-intransit-clean',
        'order_status' => 'IN_TRANSIT',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'IN_TRANSIT',
                'order_detail' => [
                    'id' => $orderRef,
                    'order_status' => 'IN_TRANSIT',
                    'line_items' => [[
                        'seller_sku' => 'SKU-OK',
                        'display_status' => 'IN_TRANSIT',
                        'quantity' => 1,
                    ]],
                ],
            ],
        ],
    ]);

    expect(app(TikTokPostShipReturnDetector::class)->orderHasPostShipReturnSignal($order))->toBeFalse()
        ->and(app(OmnichannelPostReturnEligibility::class)->passesReturnGate($order))->toBeFalse();
});

it('shows verify with ops checkbox on returns index for IN_TRANSIT tiktok without return signal on invoice search', function () {
    $user = User::factory()->create(['id' => 1]);
    $orderRef = '587717515020895294';
    $sellInvoice = 'TT-'.$orderRef.'-1';

    $sellTxn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'order_status' => 'IN_TRANSIT',
        'expected_sell_invoice' => $sellInvoice,
        'return_verified_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    MarketplaceChannelOrder::query()->whereKey($order->id)->update(['posted_transaction_id' => $sellTxn->id]);
    $order->refresh();

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-intransit-index-clean',
        'order_status' => 'IN_TRANSIT',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'IN_TRANSIT',
            ],
        ],
    ]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);

    expect($workflow->requiresCompletedReturnVerifyConfirm($order))->toBeTrue()
        ->and($workflow->passesReturnGateForVerify($order, false))->toBeFalse()
        ->and($workflow->passesReturnGateForVerify($order, true))->toBeTrue();

    actingAs($user)
        ->get(route('omnichannel.returns.index', ['invoice' => $orderRef]))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-returns-row-'.$order->id.'"', false)
        ->assertSee('data-testid="omnichannel-returns-verify-'.$order->id.'"', false)
        ->assertSee('data-testid="omnichannel-returns-confirm-completed-'.$order->id.'"', false)
        ->assertSee('IN_TRANSIT', false);

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionHas('error', 'Order belum memenuhi sinyal return marketplace.');

    expect($order->fresh()->return_verified_at)->toBeNull();

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order), ['confirm_completed_return' => '1'])
        ->assertRedirect()
        ->assertSessionMissing('error');

    expect($order->fresh()->return_verified_at)->not->toBeNull();
});

it('verify succeeds for IN_TRANSIT tiktok with cancel webhook history and linked sell', function () {
    $user = User::factory()->create(['id' => 1]);
    $orderRef = '587717515020895291';
    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'TT-'.$orderRef.'-32327',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => 'TT-'.$orderRef.'-32327',
        'posted_transaction_id' => $sell->id,
        'return_verified_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
        'marketplace_ordered_at' => now()->subDays(5),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-verify-intransit-cancel',
        'order_status' => 'CANCEL',
        'received_at' => now()->subHour(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'CANCEL',
            ],
        ],
    ]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    expect($workflow->hasReturnSignal($order))->toBeTrue();

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionMissing('error');

    expect($order->fresh()->return_verified_at)->not->toBeNull();
});

it('does not pass return gate for COMPLETED tiktok without cancel or refund detail', function () {
    $orderRef = '587576896772736802';

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'order_status' => 'COMPLETED',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-clean-completed',
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'COMPLETED',
                'order_detail' => [
                    'id' => $orderRef,
                    'order_status' => 'COMPLETED',
                    'line_items' => [[
                        'seller_sku' => 'SKU-OK',
                        'display_status' => 'COMPLETED',
                        'quantity' => 1,
                    ]],
                ],
            ],
        ],
    ]);

    expect(app(OmnichannelPostReturnEligibility::class)->passesReturnGate($order))->toBeFalse();
});

it('verify succeeds for COMPLETED tiktok post-ship return with linked sell', function () {
    $user = User::factory()->create(['id' => 1]);
    $orderRef = '587576896772736800';
    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'TT-'.$orderRef.'-32327',
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'commerce_platform' => 'TIKTOK_SHOP',
        'order_ref' => $orderRef,
        'shop_ref' => '7495540735365777507',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $warehouse->id,
        'expected_sell_invoice' => 'TT-'.$orderRef.'-32327',
        'posted_transaction_id' => $sell->id,
        'return_verified_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now()->subDays(3),
        'marketplace_ordered_at' => now()->subDays(5),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderRef,
        'idempotency_key' => 'tt-verify-completed',
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'order_status' => 'COMPLETED',
                'order_detail' => [
                    'id' => $orderRef,
                    'order_status' => 'COMPLETED',
                    'cancel_user' => 'BUYER',
                    'line_items' => [[
                        'seller_sku' => 'SKU-RET',
                        'display_status' => 'CANCELLED',
                        'quantity' => 1,
                    ]],
                ],
            ],
        ],
    ]);

    $workflow = app(OmnichannelMarketplaceReturnWorkflow::class);
    expect($workflow->hasReturnSignal($order))->toBeTrue();

    actingAs($user)
        ->post(route('omnichannel.returns.verify', $order))
        ->assertRedirect()
        ->assertSessionMissing('error');

    expect($order->fresh()->return_verified_at)->not->toBeNull();
});
