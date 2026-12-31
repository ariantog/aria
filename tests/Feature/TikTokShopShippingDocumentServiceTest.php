<?php

use App\Models\Setting;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;
use Illuminate\Support\Facades\Http;
use setasign\Fpdi\PdfParser\StreamReader;

function tiktokAwbPdfPageCount(string $binary): int
{
    $reader = new ShopeeAwbPortraitPdf;

    return $reader->setSourceFile(StreamReader::createByString($binary));
}

it('defaults shipping document candidates to combined label and packing slip', function (): void {
    expect(config('tiktok_shop.shipping_document_type_candidates'))->toBe([
        'SHIPPING_LABEL_AND_PACKING_SLIP',
        'SHIPPING_LABEL',
    ]);
});

it('tries shipping label and packing slip document type before label only', function (): void {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.shipping_document_type_candidates' => [
            'SHIPPING_LABEL_AND_PACKING_SLIP',
            'SHIPPING_LABEL',
        ],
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

    $orderId = '5790001112222';
    $packageId = 'PKG-COMBINED-DOC';

    $documentRequests = [];
    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId, &$documentRequests) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => ['orders' => [['id' => $orderId, 'packages' => [['id' => $packageId]]]]],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            $documentRequests[] = $url;

            if (str_contains($url, 'document_type=SHIPPING_LABEL_AND_PACKING_SLIP')) {
                return Http::response(['code' => 0, 'data' => ['doc_url' => '']]);
            }

            if (str_contains($url, 'document_type=SHIPPING_LABEL')) {
                return Http::response([
                    'code' => 0,
                    'data' => ['doc_url' => 'https://label.tiktok.test/'.$packageId.'.pdf'],
                ]);
            }
        }

        if (str_contains($url, 'label.tiktok.test')) {
            return Http::response('%PDF-1.4 combined-fallback', 200, ['Content-Type' => 'application/pdf']);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });

    $service = app(TikTokShopShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop('test-shop-cipher', [$orderId], assumeDocumentsPrepared: true);

    expect($pdfs[0])->toContain('%PDF')
        ->and($documentRequests)->not->toBeEmpty()
        ->and($documentRequests[0])->toContain('document_type=SHIPPING_LABEL_AND_PACKING_SLIP');
});

beforeEach(function (): void {
    config([
        'tiktok_shop.driver' => 'live',
        'tiktok_shop.app_key' => 'test-app-key',
        'tiktok_shop.app_secret' => 'test-app-secret',
        'tiktok_shop.shop_cipher' => 'test-shop-cipher',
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
});

it('prepares label when arrange shipment fails but shipping document is available after poll', function (): void {
    $orderId = '587448129058866288';
    $packageId = 'PKG-AWAITING-COLLECTION';

    $shipAttempted = false;
    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId, &$shipAttempted) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderId,
                            'order_status' => 'AWAITING_COLLECTION',
                            'tracking_number' => 'JY2442768540',
                            'packages' => [
                                [
                                    'id' => $packageId,
                                    'tracking_number' => 'JY2442768540',
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/ship') && $request->method() === 'POST') {
            $shipAttempted = true;

            return Http::response([
                'code' => 1,
                'message' => 'Arrange shipment failed, If multiple retry have failed, please contact the platform for assistance',
            ], 400);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            if (! $shipAttempted) {
                return Http::response(['code' => 0, 'data' => ['doc_url' => '']]);
            }

            return Http::response([
                'code' => 0,
                'data' => [
                    'doc_url' => 'https://label.tiktok.test/'.$packageId.'.pdf',
                    'tracking_number' => 'JY2442768540',
                ],
            ]);
        }

        if (str_contains($url, 'label.tiktok.test')) {
            return Http::response('%PDF-1.4 arranged-already', 200, ['Content-Type' => 'application/pdf']);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });

    $service = app(TikTokShopShippingDocumentService::class);

    $service->prepareShippingDocumentsForShop('test-shop-cipher', [$orderId]);

    Http::assertSent(fn ($request) => str_contains((string) $request->url(), '/ship')
        && $request->method() === 'POST');
});

it('ships package on minta prepare when doc url exists but order is still awaiting shipment', function (): void {
    $orderId = '587723887523432361';
    $packageId = 'PKG-INSTANT-TOKO';

    $shipAttempted = false;
    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId, &$shipAttempted) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderId,
                            'order_status' => 'AWAITING_SHIPMENT',
                            'commerce_platform' => 'TOKOPEDIA',
                            'packages' => [['id' => $packageId]],
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/ship') && $request->method() === 'POST') {
            $shipAttempted = true;

            return Http::response(['code' => 0, 'message' => 'Success']);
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

        return Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });

    $service = app(TikTokShopShippingDocumentService::class);
    $service->prepareShippingDocumentsForShop('test-shop-cipher', [$orderId]);

    expect($shipAttempted)->toBeTrue();

    Http::assertSent(fn ($request) => str_contains((string) $request->url(), '/packages/'.$packageId.'/ship')
        && $request->method() === 'POST');
});

it('ships package then downloads shipping label pdf from doc_url', function (): void {
    $orderId = '5790123456789';
    $packageId = 'PKG-ABC-999';

    $shipAttempted = false;
    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId, &$shipAttempted) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderId,
                            'order_status' => 'AWAITING_SHIPMENT',
                            'packages' => [['id' => $packageId]],
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/ship') && $request->method() === 'POST') {
            $shipAttempted = true;

            return Http::response(['code' => 0, 'message' => 'Success']);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'doc_url' => 'https://label.tiktok.test/'.$packageId.'.pdf',
                    'tracking_number' => 'JX123',
                ],
            ]);
        }

        if (str_contains($url, 'label.tiktok.test')) {
            return Http::response('%PDF-1.4 tiktok-label', 200, ['Content-Type' => 'application/pdf']);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected '.$url], 400);
    });

    $service = app(TikTokShopShippingDocumentService::class);

    $service->prepareShippingDocumentsForShop('test-shop-cipher', [$orderId]);

    expect($shipAttempted)->toBeTrue();

    $pdfs = $service->downloadPdfBatchesForShop('test-shop-cipher', [$orderId], assumeDocumentsPrepared: true);

    expect($pdfs)->toHaveCount(1)
        ->and($pdfs[0])->toContain('%PDF');
});

it('does not ship package on prepared download when doc url already exists', function (): void {
    $orderId = '5790999999999';
    $packageId = 'PKG-PREPARED';

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderId,
                            'packages' => [['id' => $packageId]],
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/ship') && $request->method() === 'POST') {
            return Http::response(['code' => 1, 'message' => 'must_not_ship_on_download'], 400);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            return Http::response([
                'code' => 0,
                'data' => ['doc_url' => 'https://label.tiktok.test/'.$packageId.'.pdf'],
            ]);
        }

        if (str_contains($url, 'label.tiktok.test')) {
            return Http::response('%PDF-1.4 prepared-no-ship', 200, ['Content-Type' => 'application/pdf']);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected'], 400);
    });

    $service = app(TikTokShopShippingDocumentService::class);

    $pdfs = $service->downloadPdfBatchesForShop('test-shop-cipher', [$orderId], assumeDocumentsPrepared: true);

    expect($pdfs[0])->toContain('%PDF');

    Http::assertNotSent(fn ($request) => str_contains((string) $request->url(), '/ship')
        && $request->method() === 'POST');
});

it('returns the combined label and packing slip from tiktok untouched', function (): void {
    // Even a label Aria cannot read the item table from: TikTok's own document is never rebuilt.
    $official = tiktokOfficialLabelPdf(withItemTable: false);
    fakeTikTokLabelApi('588100000000000001', 'PKG-COMBINED', [], ['SHIPPING_LABEL_AND_PACKING_SLIP', 'SHIPPING_LABEL'], $official);

    $pdfs = app(TikTokShopShippingDocumentService::class)
        ->downloadPdfBatchesForShop('test-shop-cipher', ['588100000000000001'], assumeDocumentsPrepared: true);

    expect($pdfs[0])->toBe($official);
});

it('keeps a compressed label-only document that already lists the items', function (): void {
    $official = tiktokOfficialLabelPdf(withItemTable: true);
    expect(str_contains($official, 'Seller SKU'))->toBeFalse();
    fakeTikTokLabelApi('588100000000000002', 'PKG-LABEL-TABLE', [], ['SHIPPING_LABEL'], $official);

    $pdfs = app(TikTokShopShippingDocumentService::class)
        ->downloadPdfBatchesForShop('test-shop-cipher', ['588100000000000002'], assumeDocumentsPrepared: true);

    expect($pdfs[0])->toBe($official);
});

it('keeps the tiktok label and appends an item page when the label lacks the item table', function (): void {
    fakeTikTokLabelApi(
        '588100000000000003',
        'PKG-LABEL-ONLY',
        ['commerce_platform' => 'TOKOPEDIA', 'shipping_provider_name' => 'J&T Express Hemat'],
        ['SHIPPING_LABEL'],
        tiktokOfficialLabelPdf(withItemTable: false),
    );

    $pdfs = app(TikTokShopShippingDocumentService::class)
        ->downloadPdfBatchesForShop('test-shop-cipher', ['588100000000000003'], assumeDocumentsPrepared: true);
    $text = tiktokAwbPdfText($pdfs[0]);

    expect(tiktokAwbPdfPageCount($pdfs[0]))->toBe(2)
        ->and($text)->toContain('TIKTOK-OWN-LABEL JNE')
        ->and($text)->toContain('DAFTAR BARANG')
        ->and($text)->toContain('ELBOW-02-GREEN')
        ->and($text)->not->toContain('Kode Pengambilan');
});

it('returns the tiktok label alone when the item page cannot be appended to it', function (): void {
    // A label FPDI cannot re-read: the item page is given up, the label is not.
    $official = '%PDF-1.5 tiktok label that fpdi cannot parse';
    fakeTikTokLabelApi('588100000000000007', 'PKG-UNPARSEABLE', [], ['SHIPPING_LABEL'], $official);

    $pdfs = app(TikTokShopShippingDocumentService::class)
        ->downloadPdfBatchesForShop('test-shop-cipher', ['588100000000000007'], assumeDocumentsPrepared: true);

    expect($pdfs[0])->toBe($official);
});

it('never draws its own page for a regular courier whose tiktok label is not ready', function (): void {
    config([
        'tiktok_shop.awb_prepare_poll_seconds' => 1,
        'tiktok_shop.awb_download_poll_seconds' => 1,
    ]);
    $orderId = '588100000000000004';
    fakeTikTokLabelApi($orderId, 'PKG-LATE', [
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_provider_name' => 'JNE',
        'delivery_option_name' => 'Reguler',
        'tracking_number' => 'TG0000000004',
    ], []);

    $service = app(TikTokShopShippingDocumentService::class);

    expect(fn () => $service->prepareShippingDocumentsForShop('test-shop-cipher', [$orderId]))
        ->toThrow(\RuntimeException::class, "Label TikTok untuk order {$orderId} belum siap")
        ->and(fn () => $service->downloadPdfBatchesForShop('test-shop-cipher', [$orderId], assumeDocumentsPrepared: true))
        ->toThrow(\RuntimeException::class, "Label TikTok untuk order {$orderId} belum siap");
});

it('draws its own page only for an instant courier that never gets a tiktok label', function (): void {
    config(['tiktok_shop.awb_prepare_poll_seconds' => 30, 'tiktok_shop.awb_download_poll_seconds' => 30]);
    $orderId = '588100000000000005';
    fakeTikTokLabelApi($orderId, 'PKG-INSTANT', [
        'order_status' => 'AWAITING_SHIPMENT',
        'shipping_provider_name' => 'GoSend',
        'delivery_option_name' => 'Instant',
        'tracking_number' => 'GK-1-901983289',
    ], []);

    $service = app(TikTokShopShippingDocumentService::class);
    $started = microtime(true);
    $service->prepareShippingDocumentsForShop('test-shop-cipher', [$orderId]);
    $pdfs = $service->downloadPdfBatchesForShop('test-shop-cipher', [$orderId], assumeDocumentsPrepared: true);

    expect(microtime(true) - $started)->toBeLessThan(5.0)
        ->and(tiktokAwbPdfPageCount($pdfs[0]))->toBe(1)
        ->and($pdfs[0])->toContain('Kode Pengambilan')
        ->and($pdfs[0])->toContain('GK-1-901983289')
        ->and($pdfs[0])->toContain('ELBOW-02-GREEN');
});

it('uses the tiktok label for an instant courier when tiktok does publish one', function (): void {
    $official = tiktokOfficialLabelPdf(withItemTable: true);
    fakeTikTokLabelApi('588100000000000006', 'PKG-INSTANT-DOC', [
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_provider_name' => 'GrabExpress',
        'delivery_option_name' => 'Instant',
        'tracking_number' => 'IN-2-000000006',
    ], ['SHIPPING_LABEL_AND_PACKING_SLIP'], $official);

    $pdfs = app(TikTokShopShippingDocumentService::class)
        ->downloadPdfBatchesForShop('test-shop-cipher', ['588100000000000006'], assumeDocumentsPrepared: true);

    expect($pdfs[0])->toBe($official);
});
