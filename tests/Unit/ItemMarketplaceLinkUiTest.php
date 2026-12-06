<?php

use App\Models\ItemMarketplaceLink;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Support\ItemMarketplaceLinkUi;

it('filters shopee rows to item and model ids like tiktok requires both ids', function () {
    $links = collect([
        new ItemMarketplaceLink([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'shopee_item_id' => 10,
            'shopee_model_id' => 20,
        ]),
        new ItemMarketplaceLink([
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'shopee_item_id' => 11,
            'shopee_model_id' => 0,
        ]),
    ]);

    expect(ItemMarketplaceLinkUi::shopeeRows($links))->toHaveCount(1);
});