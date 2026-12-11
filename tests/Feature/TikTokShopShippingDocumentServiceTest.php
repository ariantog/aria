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

it('uses integrated fallback pdf when downloaded label lacks item table', function (): void {
    $orderId = '5790888777666';
    $packageId = 'PKG-PICKLIST';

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
                            'line_items' => [
                                [
                                    'seller_sku' => 'SKU-FROM-API',
                                    'quantity' => 1,
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            return Http::response([
                'code' => 0,
                'data' => ['doc_url' => 'https://label.tiktok.test/'.$packageId.'.pdf'],
            ]);
        }

        if (str_contains($url, 'label.tiktok.test')) {
            $label = new ShopeeAwbPortraitPdf('P', 'mm');
            $label->AddPage('P', [105, 148]);
            $label->SetFont('Helvetica', '', 12);
            $label->Cell(30, 8, 'SHIPPING');

            return Http::response($label->Output('S'), 200, ['Content-Type' => 'application/pdf']);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected'], 400);
    });

    $service = app(TikTokShopShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop('test-shop-cipher', [$orderId], assumeDocumentsPrepared: true);

    expect(tiktokAwbPdfPageCount($pdfs[0]))->toBe(1)
        ->and(str_contains($pdfs[0], 'Seller SKU'))->toBeTrue()
        ->and(str_contains($pdfs[0], 'SKU-FROM-API'))->toBeTrue()
        ->and(str_contains($pdfs[0], 'Product Name'))->toBeTrue();
});

it('builds integrated fallback when carrier pdf lacks product names', function (): void {
    $orderId = '587559814349752251';
    $packageId = 'PKG-JNT-CARRIER';

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderId, $packageId) {
        $url = (string) $request->url();

        if (str_contains($url, '/order/202507/orders')) {
            return Http::response([
                'code' => 0,
                'data' => [
                    'orders' => [
                        [
                            'id' => $orderId,
                            'commerce_platform' => 'TOKOPEDIA',
                            'shipping_provider_name' => 'J&T Express Hemat',
                            'packages' => [['id' => $packageId]],
                            'line_items' => [
                                [
                                    'seller_sku' => '',
                                    'quantity' => 1,
                                    'product_name' => 'CoreNation Lifting Belt',
                                    'sku_name' => 'PINK, M',
                                    'product_id' => '7490000111',
                                    'sku_id' => '7491000222',
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
        }

        if (str_contains($url, '/packages/'.$packageId.'/shipping_documents')) {
            return Http::response([
                'code' => 0,
                'data' => ['doc_url' => 'https://label.tiktok.test/'.$packageId.'.pdf'],
            ]);
        }

        if (str_contains($url, 'label.tiktok.test')) {
            $label = new ShopeeAwbPortraitPdf('P', 'mm');
            $label->AddPage('P', [105, 148]);
            $label->SetFont('Helvetica', '', 12);
            $label->Cell(30, 8, 'J&T');
            $label->Ln(8);
            $label->Cell(80, 8, 'Jumlah / Barang : PINK, M');

            return Http::response($label->Output('S'), 200, ['Content-Type' => 'application/pdf']);
        }

        return Http::response(['code' => 999, 'message' => 'unexpected'], 400);
    });

    config([
        'tiktok_shop.awb_fallback_integrated_label' => true,
        'tiktok_shop.awb_append_pick_list' => false,
    ]);

    $service = app(TikTokShopShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop('test-shop-cipher', [$orderId], assumeDocumentsPrepared: true);

    expect(tiktokAwbPdfPageCount($pdfs[0]))->toBe(1)
        ->and(str_contains($pdfs[0], 'CoreNation Lifting Belt'))->toBeTrue()
        ->and(str_contains($pdfs[0], 'Seller SKU'))->toBeTrue();
});