<?php

use App\Models\Addrbook;
use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Marketplace\OmnichannelOrderSellPostListState;
use App\Services\Marketplace\OmnichannelPostSellBlockEvaluator;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Mockery\MockInterface;

it('appends shipped gate hint on blocked sell list state', function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.channels' => ['shopee'],
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261203UH3RU99V',
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'aria_warehouse_id' => 1,
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $state = app(OmnichannelOrderSellPostListState::class)->resolve($order);

    expect($state['state'])->toBe(OmnichannelOrderSellPostListState::STATE_BLOCKED)
        ->and($state['reject_reason'])->toBe(
            OmnichannelPostSellEligibility::REJECT_SHIPPED_GATE.' Scan AWB, klik Sudah diserahkan kurir, atau tunggu status dikirim dari marketplace.'
        );
});

it('shows jubelio queue when jubelio row exists without aria sell', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261201QEA61CCW',
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    Jubelioorder::create([
        'jubelio_order_id' => 'awb-precreate',
        'source' => 4,
        'invoice' => 'SP-261201QEA61CCW',
        'type' => 'SELL',
        'order_status' => 'PROCESSED',
        'status' => 0,
    ]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', '261201QEA61CCW')->firstOrFail();
    $invoice = 'SP-261201QEA61CCW';
    $state = app(OmnichannelOrderSellPostListState::class)->resolve($order, null, [], [$invoice => true]);

    expect($state['state'])->toBe(OmnichannelOrderSellPostListState::STATE_JUBELIO_QUEUE)
        ->and($state['posted_transaction_id'])->toBeNull()
        ->and($state['invoice'])->toBe('SP-261201QEA61CCW');
});

it('shows linked when sell exists on canonical invoice without posted_transaction_id backfill', function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.channels' => ['tiktok'],
    ]);

    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => '587448129058866288',
        'shop_ref' => '7495540735365777507',
        'order_status' => 'AWAITING_COLLECTION',
        'aria_warehouse_id' => 1,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $invoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_MANUAL,
    ]);

    $state = app(OmnichannelOrderSellPostListState::class)->resolve($order);

    expect($state['state'])->toBe(OmnichannelOrderSellPostListState::STATE_LINKED)
        ->and($state['posted_transaction_id'])->toBe($txn->id)
        ->and($state['reject_reason'])->toBeNull();
});

it('shows linked when jubelio suffixed TT sell exists without prefetch', function () {
    $orderRef = '586928090015303551';
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => 'shop-1',
        'order_status' => 'IN_TRANSIT',
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $suffixInvoice = 'TT-'.$orderRef.'-32327';
    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $suffixInvoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);

    $state = app(OmnichannelOrderSellPostListState::class)->resolve($order);

    expect($state['state'])->toBe(OmnichannelOrderSellPostListState::STATE_LINKED)
        ->and($state['posted_transaction_id'])->toBe($txn->id)
        ->and($state['invoice'])->toBe($suffixInvoice)
        ->and($state['reject_reason'])->toBeNull();
});

it('shows linked with transaction id when sell exists but channel row not backfilled', function () {
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '261201LINKED',
        'shop_ref' => '100',
        'order_status' => 'SHIPPED',
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    $invoice = app(\App\Services\Marketplace\OmnichannelPostSellEligibility::class)->resolveInvoice($order);
    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
    ]);

    $state = app(OmnichannelOrderSellPostListState::class)->resolve($order, null, [$invoice => $txn]);

    expect($state['state'])->toBe(OmnichannelOrderSellPostListState::STATE_LINKED)
        ->and($state['posted_transaction_id'])->toBe($txn->id)
        ->and($state['invoice'])->toBe($invoice);
});

it('never asks TikTok for the list: without stored lines it shows what the background check decided', function (array $stored, string $state, ?string $reason) {
    config([
        'marketplace.post_sell.enabled' => true,
        'marketplace.post_sell.channels' => ['tiktok'],
        'marketplace.post_sell.fetch_tiktok_lines_on_post' => true,
    ]);
    $warehouse = Addrbook::factory()->warehouse()->create();
    $customer = Addrbook::factory()->customer()->create();
    seedNativeShopCustomerMapping('tiktok', '100', (int) $warehouse->id, (int) $customer->id);
    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('getOrderDetail')->andReturnNull();
    });
    $order = createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => '588000000000000001',
        'shop_ref' => '100',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'ready_to_ship_cleared_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);
    $order->forceFill($stored)->saveQuietly();

    $this->mock(TikTokShopOpenApiService::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('getOrderDetail');
    });
    $result = app(OmnichannelOrderSellPostListState::class)->resolve($order->fresh());

    expect($result['state'])->toBe($state)->and($result['reject_reason'])->toBe($reason);
})->with([
    'ready to post' => [['post_sell_kpi_eligible' => true, 'post_sell_block_reason' => null], 'eligible', null],
    'blocked' => [['post_sell_kpi_eligible' => false, 'post_sell_block_reason' => 'Stok tidak cukup: A'], 'blocked', 'Stok tidak cukup: A'],
    'not checked yet' => [['post_sell_kpi_eligible' => false, 'post_sell_block_reason' => null], 'blocked', OmnichannelPostSellBlockEvaluator::REJECT_NO_LINES],
]);
