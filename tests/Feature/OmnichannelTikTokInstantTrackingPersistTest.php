<?php

use App\Models\MarketplaceChannelOrder;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelMarketplaceOrderTrackingPersist;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;
use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    if (! Schema::hasColumn('marketplace_channel_orders', 'tracking_number')) {
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_11_24_220000_add_awb_document_ready_columns_to_marketplace_channel_orders.php',
        ]);
    }
});

it('prefers courier tracking over pickup code on tiktok shipping document json', function (): void {
    $persist = app(OmnichannelMarketplaceOrderTrackingPersist::class);

    expect($persist->trackingFromTikTokPackageShippingDocument([
        'data' => [
            'tracking_number' => 'JT123456789',
            'pick_up_code' => 'OE7127',
        ],
    ]))->toBe('JT123456789');
});

it('falls back to pickup code when tiktok instant label has no tracking number', function (): void {
    $persist = app(OmnichannelMarketplaceOrderTrackingPersist::class);

    expect($persist->trackingFromTikTokPackageShippingDocument([
        'data' => [
            'pick_up_code' => 'OE7127',
            'doc_url' => 'https://label.test/doc.pdf',
        ],
    ]))->toBe('OE7127')
        ->and($persist->trackingFromTikTokOrderDetail([
            'code' => 0,
            'data' => ['orders' => [[
                'id' => '587723887523432361',
                'pick_up_code' => 'OE7127',
                'delivery_option' => 'Instant delivery',
            ]]],
        ], '587723887523432361'))->toBe('OE7127');
});

it('persists tokopedia instant pickup code during tiktok minta awb prepare', function (): void {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.shop_cipher' => 'cipher-instant-test',
        'tiktok_shop.api_base_url' => 'https://open-api.tiktokglobalshop.com',
        'tiktok_shop.order_api_version' => '202507',
        'tiktok_shop.fulfillment_api_version' => '202309',
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => TikTokShopOAuthService::OAUTH_SETTING_SLUG],
        [
            'group' => 'tiktok_shop',
            'name' => 'TikTok Shop OAuth',
            'value' => [
                'access_token' => 'live-access-token',
                'refresh_token' => 'refresh-token',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );

    $orderId = '587723887523432361';
    $packageId = 'PKG-INSTANT-TOKO';
    $shopCipher = 'cipher-instant-test';

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_TIKTOK,
        'order_ref' => $orderId,
        'shop_ref' => $shopCipher,
        'commerce_platform' => 'TOKOPEDIA',
        'order_status' => 'AWAITING_COLLECTION',
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
    ]);

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/') && str_contains($url, '/orders')) {
            return Http::response([
                'code' => 0,
                'data' => ['orders' => [[
                    'id' => $orderId,
                    'order_status' => 'AWAITING_COLLECTION',
                    'packages' => [['id' => $packageId]],
                ]]],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'doc_url' => 'https://label.tiktok.test/'.$packageId.'.pdf',
                    'pick_up_code' => 'OE7127',
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/ship')) {
            return Http::response(['code' => 0, 'data' => []]);
        }

        if (str_contains($url, 'label.tiktok.test')) {
            return Http::response('%PDF-1.4 instant-label', 200, ['Content-Type' => 'application/pdf']);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });

    app(TikTokShopShippingDocumentService::class)->prepareShippingDocumentsForShop($shopCipher, [$orderId]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderId)->first();

    expect($order)->not->toBeNull()
        ->and($order->tracking_number)->toBe('OE7127');
});