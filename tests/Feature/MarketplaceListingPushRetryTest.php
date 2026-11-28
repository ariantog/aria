<?php

use App\Models\MarketplaceListingStockPush;
use App\Services\Marketplace\MarketplaceListingStockPusher;
use App\Services\Marketplace\MarketplaceListingPushAuditSummary;

it('summarizes latest failed shopee batch with error text', function () {
    $orderRef = 'RET-MANUAL-FAIL-'.uniqid();

    MarketplaceListingStockPush::query()->create([
        'item_id' => 1,
        'channel' => 'shopee',
        'shop_ref' => '9',
        'platform_location_id' => 'IDS',
        'trigger' => MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_SHOPEE,
        'idempotency_key' => 'idem-'.uniqid(),
        'order_ref' => $orderRef,
        'requested_qty' => 4,
        'outcome' => 'failed',
        'error_message' => 'SKU belum link Shopee item/model.',
    ]);

    $summary = app(MarketplaceListingPushAuditSummary::class)
        ->summarizeChannelBatch($orderRef, MarketplaceListingStockPusher::TRIGGER_RETURN_MANUAL_SHOPEE, 'shopee');

    expect($summary['status'])->toBe('failed')
        ->and($summary['error'])->toContain('Shopee');
});