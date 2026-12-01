<?php

use App\Actions\Jubelio\ProcessJubelioOrder;
use App\Models\Jubelioorder;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioOrderSyncStatus;
use App\Services\Marketplace\OmnichannelJubelioCutoverGate;
use App\Services\Marketplace\ShopeeJubelioQueuePrecreator;

it('always stops feeding jubelio queue from omnichannel', function () {
    expect(app(OmnichannelJubelioCutoverGate::class)->stopFeedingJubelioQueue())->toBeTrue();
});

it('disables shopee precreate even when shopee precreate env is on', function () {
    config(['services.shopee_push.precreate_jubelio_queue' => true]);

    expect(app(ShopeeJubelioQueuePrecreator::class)->enabled())->toBeFalse();
});

it('detects native marketplace invoices', function () {
    $gate = app(OmnichannelJubelioCutoverGate::class);

    expect($gate->isNativeMarketplaceInvoice('SP-ORD-1'))->toBeTrue()
        ->and($gate->isNativeMarketplaceInvoice('TT-ORD-2'))->toBeTrue()
        ->and($gate->isNativeMarketplaceInvoice('INV-LEGACY'))->toBeFalse();
});

it('process jubelio order skips native sp push row without jubelio api or transaction', function () {
    $this->mock(\App\Services\JubelioService::class, function ($mock) {
        $mock->shouldNotReceive('fetchSalesOrder');
    });

    $order = Jubelioorder::create([
        'jubelio_order_id' => 'shopee-push:CUTOVER-1',
        'source' => Jubelioorder::SOURCE_SHOPEE_PUSH,
        'invoice' => 'SP-CUTOVER-1',
        'type' => 'SELL',
        'order_status' => 'SHIPPED',
        'status' => 0,
    ]);

    $result = app(ProcessJubelioOrder::class)->execute($order);

    expect($result['success'])->toBeTrue()
        ->and($result['message'])->toContain('Native omnichannel')
        ->and(Transaction::where('invoice', 'SP-CUTOVER-1')->count())->toBe(0);

    $order->refresh();
    expect($order->status)->toBe(2)
        ->and($order->error_type)->toBe(JubelioOrderSyncStatus::SUCCESS);
});