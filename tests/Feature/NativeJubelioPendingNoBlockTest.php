<?php

use App\Models\Jubelioorder;
use App\Models\Transaction;
use App\Services\Marketplace\MarketplaceSellPostGuard;
use App\Services\Marketplace\OmnichannelJubelioCutoverGate;
use App\Services\Marketplace\OmnichannelPostSellBlockEvaluator;

it('pending native jubelio sell rows do not block jubelioQueueBlocksNative after cutover', function (string $invoice) {
    Jubelioorder::create([
        'jubelio_order_id' => 'no-block-'.md5($invoice),
        'source' => 2,
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $guard = app(MarketplaceSellPostGuard::class);

    expect(app(OmnichannelJubelioCutoverGate::class)->stopFeedingJubelioQueue())->toBeTrue()
        ->and(app(OmnichannelJubelioCutoverGate::class)->isNativeMarketplaceInvoice($invoice))->toBeTrue()
        ->and($guard->jubelioQueueBlocksNative($invoice))->toBeFalse()
        ->and($guard->jubelioQueueBlocksNativeMap([$invoice]))->toBe([$invoice => false]);
})->with([
    'shopee' => ['SP-CUTOVER-NO-BLOCK-1'],
    'tiktok' => ['TT-CUTOVER-NO-BLOCK-2'],
    'tokopedia' => ['TP-CUTOVER-NO-BLOCK-3'],
]);

it('pending non-native jubelio sell row still blocks native map', function () {
    $invoice = 'LEGACY-QUEUE-999';

    Jubelioorder::create([
        'jubelio_order_id' => 'legacy-pending-block',
        'source' => 2,
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $guard = app(MarketplaceSellPostGuard::class);

    expect($guard->jubelioQueueBlocksNative($invoice))->toBeTrue();
});

it('successful jubelio row with matching sell transaction still blocks', function () {
    $invoice = 'SP-DUP-SAFETY-1';
    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();
    $customer = \App\Models\Addrbook::factory()->customer()->create();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $invoice,
        'submit_type' => Transaction::SUBMIT_TYPE_JUBELIO,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    Jubelioorder::create([
        'jubelio_order_id' => 'dup-safety',
        'source' => 2,
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 2,
        'error_type' => \App\Services\Jubelio\JubelioOrderSyncStatus::SUCCESS,
        'error' => 'posted',
    ]);

    expect(app(MarketplaceSellPostGuard::class)->jubelioQueueBlocksNative($invoice))->toBeTrue();
});

it('deferred native jubelio row does not block post sell eligibility', function () {
    $warehouse = \App\Models\Addrbook::factory()->warehouse()->create();
    $orderRef = 'ELIG-DEFER-1';
    $invoice = 'SP-'.$orderRef;

    $channelOrder = createMarketplaceChannelOrder([
        'channel' => \App\Services\Marketplace\MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'SHIPPED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    Jubelioorder::create([
        'jubelio_order_id' => 'elig-defer',
        'source' => 2,
        'invoice' => $invoice,
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 2,
        'error_type' => \App\Services\Jubelio\JubelioOrderSyncStatus::ERROR_SKIPPED,
        'error' => \App\Services\Jubelio\JubelioOrderSyncStatus::MESSAGE_NATIVE_SELL_DEFERRED,
    ]);

    $evaluator = app(OmnichannelPostSellBlockEvaluator::class);
    $reason = $evaluator->primaryBlockReason($channelOrder->fresh(), $invoice);

    expect($reason)->not->toContain('Jubelio');
});