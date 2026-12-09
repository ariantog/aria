<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\ShopeeFlexiShop;
use App\Models\Transaction;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\ShopeeFlexiEscrowAutoPostBlock;
use App\Services\Marketplace\ShopeeFlexiEscrowSellBatchService;
use App\Services\Marketplace\ShopeeFlexiEscrowSellPoster;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'flexi_escrow_post_blocked_at')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_09_180000_add_flexi_escrow_post_blocked_at_to_marketplace_channel_orders.php',
        ]);
    }

    config(['marketplace.flexi.auto_post_escrow_sell' => true]);
});

it('blocks flexi escrow auto repost after marketplace SPMY sell is deleted', function () {
    $orderRef = 'DEL-REPOST-001';
    $invoice = 'SPMY-'.$orderRef;

    ShopeeFlexiShop::query()->create([
        'shop_id' => 7777,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '7777',
        'order_status' => 'COMPLETED',
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
        'expected_sell_invoice' => $invoice,
        'has_sell_invoice' => true,
        'posted_transaction_id' => 0,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $sell = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'invoice' => $invoice,
        'status' => Transaction::STATUS_COMPLETED,
    ]);

    $sell->delete();

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($order)->not->toBeNull()
        ->and($order->flexi_escrow_post_blocked_at)->not->toBeNull();

    $flags = app(MarketplaceChannelOrderPostSellFlags::class)->computeForOrder($order->fresh());
    expect($flags['has_sell_invoice'])->toBeFalse();

    $result = app(ShopeeFlexiEscrowSellPoster::class)->postIfEligible(7777, $orderRef);
    expect($result['posted'])->toBeFalse()
        ->and($result['skipped'])->toBeTrue()
        ->and($result['error'])->toBeNull()
        ->and($result['skip_reason'])->toBe(ShopeeFlexiEscrowAutoPostBlock::SKIP_REASON);

    $batchPoster = Mockery::mock(ShopeeFlexiEscrowSellPoster::class);
    $batchPoster->shouldReceive('enabled')->andReturn(true);
    $batchPoster->shouldNotReceive('postIfEligible');
    app()->instance(ShopeeFlexiEscrowSellPoster::class, $batchPoster);

    $summary = app(ShopeeFlexiEscrowSellBatchService::class)->run(7777);
    expect($summary['candidates'])->toBe(0)
        ->and($summary['processed'])->toBe(0);
});

it('batch still picks unblocked completed flexi orders for escrow posting', function () {
    $orderRef = 'FIRST-POST-001';

    ShopeeFlexiShop::query()->create([
        'shop_id' => 6666,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    createMarketplaceChannelOrder([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderRef,
        'shop_ref' => '6666',
        'order_status' => 'COMPLETED',
        'ops_bucket_code' => MarketplaceChannelOrderOpsBucket::BUCKET_COMPLETED,
        'has_sell_invoice' => false,
        'posted_transaction_id' => 0,
        'flexi_escrow_post_blocked_at' => null,
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    expect(app(ShopeeFlexiEscrowAutoPostBlock::class)->skipReason($orderRef))->toBeNull();

    $poster = Mockery::mock(ShopeeFlexiEscrowSellPoster::class);
    $poster->shouldReceive('enabled')->andReturn(true);
    $poster->shouldReceive('postIfEligible')
        ->once()
        ->with(6666, $orderRef)
        ->andReturn([
            'posted' => true,
            'skipped' => false,
            'transaction_id' => 99,
            'error' => null,
            'skip_reason' => null,
        ]);
    app()->instance(ShopeeFlexiEscrowSellPoster::class, $poster);

    $summary = app(ShopeeFlexiEscrowSellBatchService::class)->run(6666);
    expect($summary['candidates'])->toBe(1)
        ->and($summary['posted'])->toBe(1);
});