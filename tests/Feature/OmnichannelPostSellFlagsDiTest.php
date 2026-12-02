<?php

use App\Services\Marketplace\MarketplaceChannelOrderPostSellFlags;
use App\Services\Marketplace\OmnichannelPostSellStatsClassifier;
use Illuminate\Support\Facades\Artisan;

it('resolves post sell flags and classifier without circular dependency', function () {
    $flags = app(MarketplaceChannelOrderPostSellFlags::class);
    $classifier = app(OmnichannelPostSellStatsClassifier::class);

    expect($flags)->toBeInstanceOf(MarketplaceChannelOrderPostSellFlags::class)
        ->and($classifier)->toBeInstanceOf(OmnichannelPostSellStatsClassifier::class);
});

it('runs omnichannel backfill post sell flags command without stack overflow', function () {
    $exitCode = Artisan::call('omnichannel:backfill-post-sell-flags');

    expect($exitCode)->toBeIn([0, 1]);
});