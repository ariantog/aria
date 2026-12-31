<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\Setting;
use App\Services\Marketplace\OmnichannelAwbPdfStorage;
use App\Services\Marketplace\TikTokIntegratedAwbPdfBuilder;
use App\Services\TikTokShop\TikTokShopOAuthService;
use Illuminate\Support\Facades\Storage;

/** The barcode-less page Aria used to store in place of TikTok's label. */
function ariaDrawnTikTokPage(string $orderId): string
{
    return app(TikTokIntegratedAwbPdfBuilder::class)->build(
        ['order_id' => $orderId, 'pickup_code' => 'TG0000000001', 'courier_badge' => 'JNE', 'in_transit_label' => '31/12/2026 14:21'],
        [['product_name' => 'CoreNation Elbow Support', 'variant_sku' => 'GREEN ARMY', 'seller_sku' => 'ELBOW-02-GREEN', 'qty' => 2]],
    );
}

function storedTikTokAwbOrder(string $orderId, string $courier, string $pdf): MarketplaceChannelOrder
{
    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => 'test-shop-cipher',
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_agent' => $courier,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'awb_document_ready_at' => now(),
    ]);
    app(OmnichannelAwbPdfStorage::class)->store('tiktok', $orderId, $pdf);

    return MarketplaceChannelOrder::query()->where('order_ref', $orderId)->firstOrFail();
}

function storedTikTokAwb(string $orderId): ?string
{
    return app(OmnichannelAwbPdfStorage::class)->readStoredIfPresent('tiktok', $orderId);
}

beforeEach(function (): void {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);

    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.shop_cipher' => 'test-shop-cipher',
        'tiktok_shop.api_base_url' => 'https://open-api.tiktokglobalshop.com',
        'tiktok_shop.order_api_version' => '202507',
        'tiktok_shop.fulfillment_api_version' => '202309',
        'tiktok_shop.awb_download_poll_seconds' => 1,
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => TikTokShopOAuthService::OAUTH_SETTING_SLUG],
        ['group' => 'tiktok_shop', 'name' => 'TikTok Shop OAuth', 'value' => [
            'access_token' => 'live-access-token',
            'refresh_token' => 'refresh-token',
            'expires_at' => now()->addHours(2)->toIso8601String(),
        ]]
    );
});

it('recognises the page aria draws and not a tiktok label', function (): void {
    expect(TikTokIntegratedAwbPdfBuilder::isAriaDrawnPage(ariaDrawnTikTokPage('588200000000000000')))->toBeTrue()
        ->and(TikTokIntegratedAwbPdfBuilder::isAriaDrawnPage(tiktokOfficialLabelPdf(withItemTable: true)))->toBeFalse();
});

it('lists stored pages without a barcode and changes nothing on a dry run', function (): void {
    $drawn = ariaDrawnTikTokPage('588200000000000001');
    $official = tiktokOfficialLabelPdf(withItemTable: true);
    storedTikTokAwbOrder('588200000000000001', 'JNE Reguler', $drawn);
    storedTikTokAwbOrder('588200000000000002', 'JNE Reguler', $official);
    fakeTikTokLabelApi('588200000000000001', 'PKG-1', [], ['SHIPPING_LABEL_AND_PACKING_SLIP'], $official);

    $this->artisan('omnichannel:restore-tiktok-awb-labels')
        ->expectsOutputToContain('Dry run — 1 AWB tanpa barcode')
        ->assertSuccessful();

    expect(storedTikTokAwb('588200000000000001'))->toBe($drawn)
        ->and(storedTikTokAwb('588200000000000002'))->toBe($official);
});

it('replaces a stored page without a barcode with the tiktok label', function (): void {
    $official = tiktokOfficialLabelPdf(withItemTable: true);
    $order = storedTikTokAwbOrder('588200000000000003', 'JNE Reguler', ariaDrawnTikTokPage('588200000000000003'));
    $order->awb_printed_at = now()->subMinutes(10);
    $order->save();
    fakeTikTokLabelApi('588200000000000003', 'PKG-3', ['order_status' => 'AWAITING_COLLECTION', 'tracking_number' => 'TG0000000003'], ['SHIPPING_LABEL_AND_PACKING_SLIP'], $official);

    $this->artisan('omnichannel:restore-tiktok-awb-labels', ['--execute' => true])
        ->expectsOutputToContain('label asli dipulihkan: 1')
        ->assertSuccessful();

    expect(storedTikTokAwb('588200000000000003'))->toBe($official)
        ->and($order->fresh()->awb_printed_at)->not->toBeNull();
});

it('removes a stored page without a barcode when tiktok has no label yet', function (): void {
    storedTikTokAwbOrder('588200000000000004', 'JNE Reguler', ariaDrawnTikTokPage('588200000000000004'));
    fakeTikTokLabelApi('588200000000000004', 'PKG-4', [
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_provider_name' => 'JNE',
        'tracking_number' => 'TG0000000004',
    ], []);

    $this->artisan('omnichannel:restore-tiktok-awb-labels', ['--execute' => true])
        ->expectsOutputToContain('halaman tanpa barcode dihapus: 1')
        ->assertSuccessful();

    expect(storedTikTokAwb('588200000000000004'))->toBeNull();
});

it('leaves the aria page of an instant courier alone', function (): void {
    $drawn = ariaDrawnTikTokPage('588200000000000005');
    storedTikTokAwbOrder('588200000000000005', 'GoSend Instant', $drawn);

    $this->artisan('omnichannel:restore-tiktok-awb-labels', ['--execute' => true])
        ->expectsOutputToContain('kurir instant dilewati: 1')
        ->assertSuccessful();

    expect(storedTikTokAwb('588200000000000005'))->toBe($drawn);
});
