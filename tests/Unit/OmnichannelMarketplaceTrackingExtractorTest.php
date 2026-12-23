<?php

use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceTrackingExtractor;

it('extracts tiktok tracking from packages line items and webhook data', function () {
    $extractor = app(OmnichannelMarketplaceTrackingExtractor::class);

    $payload = [
        'data' => [
            'tracking_number' => 'TOP-LEVEL-1',
            'packages' => [
                ['tracking_number' => 'PKG-TRACK-1'],
            ],
            'line_items' => [
                ['tracking_number' => 'PKG-TRACK-1'],
                ['tracking_number' => 'LINE-TRACK-2'],
            ],
        ],
    ];

    expect($extractor->extractAll(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $payload))
        ->toBe(['TOP-LEVEL-1', 'PKG-TRACK-1', 'LINE-TRACK-2']);
});

it('extracts shopee tracking from webhook data and package list but not ofg package numbers', function () {
    $extractor = app(OmnichannelMarketplaceTrackingExtractor::class);

    $payload = [
        'data' => [
            'tracking_no' => 'SPX123456789',
            'package_list' => [
                ['package_number' => 'OFG1234567890', 'tracking_number' => 'JX987654321'],
            ],
        ],
    ];

    expect($extractor->extractAll(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $payload))
        ->toBe(['SPX123456789', 'JX987654321']);
});

it('collect merges persisted column with json payloads', function () {
    $extractor = app(OmnichannelMarketplaceTrackingExtractor::class);

    $numbers = $extractor->collect(
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'DB-RESI-1',
        [
            ['data' => ['tracking_number' => 'DB-RESI-1']],
        ],
    );

    expect($numbers)->toBe(['DB-RESI-1']);
});
