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
use function Pest\Laravel\post;

beforeEach(function () {
    config([
        'marketplace.post_return.channels' => ['shopee', 'tiktok', 'tokopedia'],
        'marketplace.post_return.max_age_days' => 30,
    ]);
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