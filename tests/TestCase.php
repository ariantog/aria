<?php

namespace Tests;

use App\Models\Jubelioorder;
use App\Services\Marketplace\MarketplaceWebhookShopWarehouseResolver;
use App\Support\ItemPricing;
use App\Support\ItemProductTitle;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;

abstract class TestCase extends BaseTestCase
{
    /**
     * Laravel 13 {@see PreventRequestForgery} treats Sec-Fetch-Site: same-origin as a valid origin.
     * Feature tests normally bypass CSRF via runningUnitTests(); use this for glue tests that disable
     * that bypass or exercise full browser-like headers.
     */
    protected function withSameOriginSite(): static
    {
        return $this->withHeader('Sec-Fetch-Site', 'same-origin');
    }

    protected function tearDown(): void
    {
        Jubelioorder::clearPayloadCache();
        ItemPricing::flushRequestCache();
        ItemProductTitle::flushRequestCache();

        // Paratest workers reuse one PHP process; resolver caches shop maps + in-memory platform labels.
        Cache::forget('omnichannel.webhook.warehouse_options');
        Cache::forget('omnichannel.webhook.shop_ref_warehouse_map');
        $this->app->forgetInstance(MarketplaceWebhookShopWarehouseResolver::class);

        parent::tearDown();
    }
}
