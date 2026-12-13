<?php

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Setting;
use Illuminate\Support\Facades\Schema;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeShippingDocumentService;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use Illuminate\Support\Facades\Http;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * Build a valid single-page portrait A6 PDF for merge tests.
 */
function shopeeTestAwbPdf(string $label): string
{
    $pdf = new ShopeeAwbPortraitPdf('P', 'mm');
    $pdf->AddPage('P', [105, 148]);
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell(80, 8, $label);

    return $pdf->Output('S');
}

function shopeeTestPdfPageCount(string $binary): int
{
    $reader = new ShopeeAwbPortraitPdf;

    return $reader->setSourceFile(StreamReader::createByString($binary));
}

beforeEach(function () {
    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
        'services.shopee_admin.shipping_document_type' => 'NORMAL_AIR_WAYBILL',
        'services.shopee_admin.awb_tracking_wait_seconds' => 1,
        'services.shopee_admin.awb_document_poll_seconds' => 30,
    ]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 100,
                'access_token' => 'access-main',
                'refresh_token' => 'refresh-main',
                'expires_at' => now()->addHours(2)->toIso8601String(),
            ],
        ]
    );
});

it('treats probe should_print_first as pending and completes create download flow', function () {
    $orderSn = 'SVC-PROBE-FIRST';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-SVC-1',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPX-SVC-1'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 service-layer',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, [$orderSn]);

    expect($pdfs)->toHaveCount(1)
        ->and($pdfs[0])->toContain('%PDF');
});

it('retries arrange and create when poll returns should_print_first on ready to ship order', function () {
    $orderSn = '2611245VU2MSJP';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-2611245',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'info_needed' => [
                    'dropoff' => [],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response([
            'error' => '',
            'response' => [],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPX-2611245'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
                'request_id' => 'poll-retry-should-print',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 poll-retry-flow',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, [$orderSn]);

    expect($pdfs)->toHaveCount(1)
        ->and($pdfs[0])->toContain('%PDF');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/api/v2/logistics/ship_order');
    });
});

it('omits package_number on ship_order for unsplit orders with a single package_list row', function () {
    $orderSn = '2611245VU2MSJP';
    $packageNumber = 'OFG-i947sh1';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'PROCESSED',
                        'tracking_number' => '',
                        'package_list' => [
                            [
                                'package_number' => $packageNumber,
                                'tracking_number' => '',
                            ],
                        ],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => [
                'tracking_number' => 'SPX-UNSPLIT',
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'info_needed' => [
                    'dropoff' => [],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response([
            'error' => '',
            'response' => [],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 unsplit-ship',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, [$orderSn]);

    expect($pdfs)->toHaveCount(1);

    $shipRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/ship_order')
    );
    expect($shipRequests)->not->toBeEmpty();
    foreach ($shipRequests as [$request]) {
        $body = $request->data();
        expect($body)->not->toHaveKey('package_number');
    }

    $parameterRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/get_shipping_parameter')
    );
    expect($parameterRequests)->not->toBeEmpty();
    foreach ($parameterRequests as [$request]) {
        expect($request->url())->not->toContain('package_number');
    }
});

it('includes package_number on ship_order for split multi-package orders', function () {
    $orderSn = 'SPLIT-2PKG';
    $pkgA = 'PKG-SPLIT-A';
    $pkgB = 'PKG-SPLIT-B';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'PROCESSED',
                        'tracking_number' => '',
                        'package_list' => [
                            ['package_number' => $pkgA, 'tracking_number' => 'TRK-A'],
                            ['package_number' => $pkgB, 'tracking_number' => 'TRK-B'],
                        ],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'info_needed' => [
                    'dropoff' => [],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response([
            'error' => '',
            'response' => [],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'TRK-SPLIT'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'package_number' => $pkgA, 'status' => 'READY'],
                        ['order_sn' => $orderSn, 'package_number' => $pkgB, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'package_number' => $pkgA, 'fail_error' => ''],
                    ['order_sn' => $orderSn, 'package_number' => $pkgB, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 split-ship',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $service->downloadPdfBatchesForShop(100, [$orderSn]);

    $shipRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/ship_order')
    );
    expect($shipRequests)->not->toBeEmpty();
    foreach ($shipRequests as [$request]) {
        expect($request->data())->toHaveKey('package_number');
    }
});

it('omits tracking_number on create_shipping_document when get_tracking_number stays empty', function () {
    $orderSn = '2611245WYMT9ET';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-STALE-INVALID',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => ''],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 no-tracking-create',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, [$orderSn]);

    expect($pdfs)->toHaveCount(1);

    $createRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/create_shipping_document')
    );
    expect($createRequests)->not->toBeEmpty();
    foreach ($createRequests as [$request]) {
        $orderList = $request->data()['order_list'] ?? [];
        foreach ($orderList as $item) {
            expect($item)->not->toHaveKey('tracking_number');
        }
    }
});

it('retries create without tracking when Shopee returns tracking_number_invalid', function () {
    $orderSn = '2611245WYMT9ET';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-STALE-INVALID',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPX-STALE-INVALID'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::sequence()
            ->push([
                'error' => 'common.batch_api_all_failed',
                'message' => 'Failed, please check result_list for more details.',
                'response' => [
                    'result_list' => [
                        [
                            'order_sn' => $orderSn,
                            'fail_error' => 'logistics.tracking_number_invalid',
                            'fail_message' => 'The tracking number is invalid.',
                        ],
                    ],
                ],
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'fail_error' => ''],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 tracking-invalid-retry',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, [$orderSn]);

    expect($pdfs)->toHaveCount(1)->and($pdfs[0])->toContain('%PDF');

    $createRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/create_shipping_document')
    );
    expect($createRequests)->toHaveCount(2);
    $firstBody = $createRequests->first()[0]->data()['order_list'][0] ?? [];
    expect($firstBody)->toHaveKey('tracking_number');
    foreach ($createRequests->slice(1) as [$request]) {
        $orderList = $request->data()['order_list'] ?? [];
        foreach ($orderList as $item) {
            expect($item)->not->toHaveKey('tracking_number');
        }
    }
});

it('polls and downloads when create still returns tracking_number_invalid', function () {
    $orderSn = '2611245WYMT9ET';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-STALE-INVALID',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPX-STALE-INVALID'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first.',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::sequence()
            ->push([
                'error' => 'common.batch_api_all_failed',
                'message' => 'Failed, please check result_list for more details.',
                'response' => [
                    'result_list' => [
                        [
                            'order_sn' => $orderSn,
                            'fail_error' => 'logistics.tracking_number_invalid',
                            'fail_message' => 'The tracking number is invalid.',
                        ],
                    ],
                ],
            ])
            ->push([
                'error' => 'common.batch_api_all_failed',
                'message' => 'Failed, please check result_list for more details.',
                'response' => [
                    'result_list' => [
                        [
                            'order_sn' => $orderSn,
                            'fail_error' => 'logistics.tracking_number_invalid',
                            'fail_message' => 'The tracking number is invalid.',
                        ],
                    ],
                ],
            ])
            ->push([
                'error' => 'common.batch_api_all_failed',
                'message' => 'Failed, please check result_list for more details.',
                'response' => [
                    'result_list' => [
                        [
                            'order_sn' => $orderSn,
                            'fail_error' => 'logistics.tracking_number_invalid',
                            'fail_message' => 'The tracking number is invalid.',
                        ],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 poll-after-invalid',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, [$orderSn]);

    expect($pdfs)->toHaveCount(1)->and($pdfs[0])->toContain('%PDF');

    $createRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/create_shipping_document')
    );
    expect($createRequests)->toHaveCount(3);
});

it('waitForTrackingNumber polls until resi is returned', function () {
    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::sequence()
            ->push(['error' => '', 'response' => ['tracking_number' => '']])
            ->push(['error' => '', 'response' => ['tracking_number' => '004692022568']]),
    ]);

    config(['services.shopee_admin.awb_tracking_wait_seconds' => 5]);

    $service = app(ShopeeShippingDocumentService::class);
    $tracking = $service->waitForTrackingNumber(100, '2611245WYMT9ET');

    expect($tracking)->toBe('004692022568');
});

it('skips create when get_shipping_document_result already shows PROCESSING', function () {
    $orderSn = 'AWB-EXISTING-TASK';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-VALID-123',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'PROCESSING'],
                    ],
                ],
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 skip-create-processing',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, [$orderSn]);

    expect($pdfs)->toHaveCount(1)->and($pdfs[0])->toContain('%PDF');

    Http::assertNotSent(function ($request) {
        return str_contains($request->url(), '/api/v2/logistics/create_shipping_document');
    });
});

it('throws actionable message when create still fails after arrange hint', function () {
    $orderSn = 'SVC-SHIP-ERR';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-ERR',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPX-ERR'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => 'logistics.shipping_document_should_print_first',
            'message' => 'The package should print first.',
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => 'common.batch_api_all_failed',
            'message' => 'Failed, please check result_list for more details.',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderSn,
                        'fail_error' => 'logistics.package_should_ship',
                        'fail_message' => 'Please ship the order first before printing the shipping document.',
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'info_needed' => [
                    'dropoff' => [],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response([
            'error' => '',
            'response' => [],
        ]),
    ]);

    $service = app(ShopeeShippingDocumentService::class);

    try {
        $service->downloadPdfBatchesForShop(100, [$orderSn]);
        expect(false)->toBeTrue('Expected RuntimeException');
    } catch (\RuntimeException $e) {
        expect($e->getMessage())->toContain('ship the order first');
    }
});

it('sends thermal air waybill type from get_shipping_document_parameter on create', function () {
    $orderSn = 'SVC-THERMAL-TYPE';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderSn,
                        'suggest_shipping_document_type' => 'THERMAL_AIR_WAYBILL',
                        'selectable_shipping_document_type_list' => [
                            'NORMAL_AIR_WAYBILL',
                            'THERMAL_AIR_WAYBILL',
                        ],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-THERMAL',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'should print first',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 thermal',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    app(ShopeeShippingDocumentService::class)->downloadPdfBatchesForShop(100, [$orderSn]);

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), '/api/v2/logistics/create_shipping_document')) {
            return false;
        }
        $body = $request->data();
        $list = $body['order_list'] ?? [];

        return ($list[0]['shipping_document_type'] ?? '') === 'THERMAL_AIR_WAYBILL';
    });
});

it('splits incompatible Shopee download batches and merges PDFs', function () {
    $orderSns = [
        '261201QB6E33M5',
        '261201QB6E33M6',
        '261201QB6E33M7',
        '261201QB6E33M8',
    ];

    $orderDetailResponse = function ($request) use ($orderSns) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $sn = trim((string) ($query['order_sn_list'] ?? ''));
        if ($sn === '' || ! in_array($sn, $orderSns, true)) {
            return Http::response(['error' => 'error_not_found', 'message' => 'order not found'], 200);
        }

        return Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $sn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-'.$sn,
                        'package_list' => [],
                    ],
                ],
            ],
        ]);
    };

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => $orderDetailResponse,
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPX-MIXED'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => array_map(
                    fn (string $sn) => ['order_sn' => $sn, 'status' => 'READY'],
                    $orderSns,
                ),
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => array_map(
                    fn (string $sn) => ['order_sn' => $sn, 'fail_error' => ''],
                    $orderSns,
                ),
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => function ($request) {
            $list = $request->data()['order_list'] ?? [];
            if (count($list) > 1) {
                $other = trim((string) ($list[1]['order_sn'] ?? '?'));

                return Http::response([
                    'error' => 'logistics.error',
                    'message' => 'Packages can not download together. Detail: The first one can not download with '.$other,
                ], 200, ['Content-Type' => 'application/json']);
            }
            $sn = trim((string) ($list[0]['order_sn'] ?? 'single'));

            return Http::response(
                shopeeTestAwbPdf('AWB-'.$sn),
                200,
                ['Content-Type' => 'application/pdf'],
            );
        },
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, $orderSns, assumeDocumentsPrepared: true);

    expect($pdfs)->toHaveCount(1)
        ->and($pdfs[0])->toStartWith('%PDF')
        ->and(shopeeTestPdfPageCount($pdfs[0]))->toBe(count($orderSns));

    $downloadRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/download_shipping_document')
    );
    $batchSizes = $downloadRequests->map(
        fn ($pair) => count($pair[0]->data()['order_list'] ?? []),
    )->all();

    expect($downloadRequests->count())->toBeGreaterThan(1)
        ->and($batchSizes)->toContain(4)
        ->and(collect($batchSizes)->filter(fn (int $n) => $n === 1)->count())->toBe(4);
});

it('merges five split Shopee awb pdfs with correct page count', function () {
    $orderSns = [
        '261201QB6E33M1',
        '261201QB6E33M2',
        '261201QB6E33M3',
        '261201QB6E33M4',
        '261201QB6E33M5',
    ];

    $orderDetailResponse = function ($request) use ($orderSns) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $sn = trim((string) ($query['order_sn_list'] ?? ''));
        if ($sn === '' || ! in_array($sn, $orderSns, true)) {
            return Http::response(['error' => 'error_not_found', 'message' => 'order not found'], 200);
        }

        return Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $sn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-'.$sn,
                        'package_list' => [],
                    ],
                ],
            ],
        ]);
    };

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => $orderDetailResponse,
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => array_map(
                    fn (string $sn) => ['order_sn' => $sn, 'status' => 'READY'],
                    $orderSns,
                ),
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => function ($request) {
            $list = $request->data()['order_list'] ?? [];
            if (count($list) > 1) {
                $other = trim((string) ($list[1]['order_sn'] ?? '?'));

                return Http::response([
                    'error' => 'logistics.error',
                    'message' => 'Packages can not download together. Detail: The first one can not download with '.$other,
                ], 200, ['Content-Type' => 'application/json']);
            }
            $sn = trim((string) ($list[0]['order_sn'] ?? 'single'));

            return Http::response(
                shopeeTestAwbPdf('AWB-'.$sn),
                200,
                ['Content-Type' => 'application/pdf'],
            );
        },
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, $orderSns, assumeDocumentsPrepared: true);

    expect($pdfs)->toHaveCount(1)
        ->and(shopeeTestPdfPageCount($pdfs[0]))->toBe(5);
});

it('rethrows incompatible download error for a single order', function () {
    $orderSn = '261201QB6E33M5';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'tracking_number' => 'SPX-ONE',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'status' => 'READY'],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response([
            'error' => 'logistics.error',
            'message' => 'Packages can not download together. Detail: courier mismatch',
        ], 200, ['Content-Type' => 'application/json']),
    ]);

    $service = app(ShopeeShippingDocumentService::class);

    try {
        $service->downloadPdfBatchesForShop(100, [$orderSn], assumeDocumentsPrepared: true);
        expect(false)->toBeTrue('Expected RuntimeException');
    } catch (\RuntimeException $e) {
        expect(strtolower($e->getMessage()))->toContain('can not download together');
    }
});

it('skips arrange and create on prepared download when document status is ready', function () {
    $orderSn = 'PREPARED-SKIP-CREATE';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => 'unexpected',
        ], 500),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'status' => 'READY'],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => 'must_not_call',
        ], 500),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 prepared-skip-create',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $service = app(ShopeeShippingDocumentService::class);
    $pdfs = $service->downloadPdfBatchesForShop(100, [$orderSn], assumeDocumentsPrepared: true);

    expect($pdfs)->toHaveCount(1)
        ->and($pdfs[0])->toContain('%PDF');

    Http::assertNotSent(function ($request) {
        $url = $request->url();

        return str_contains($url, '/api/v2/order/get_order_detail')
            || str_contains($url, '/api/v2/logistics/create_shipping_document')
            || str_contains($url, '/api/v2/logistics/ship_order');
    });
});

it('does not recover with create on prepared download when should_print_first', function () {
    $orderSn = 'PREPARED-NO-RECOVER';

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => 'logistics.shipping_document_should_print_first',
            'message' => 'The package should print first.',
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => 'must_not_call',
        ], 500),
    ]);

    $service = app(ShopeeShippingDocumentService::class);

    expect(fn () => $service->downloadPdfBatchesForShop(100, [$orderSn], assumeDocumentsPrepared: true))
        ->toThrow(\RuntimeException::class, 'Minta AWB');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/v2/logistics/create_shipping_document'));
});

it('backfills marketplace shipping_agent when resolving AWB packages', function () {
    if (! \Illuminate\Support\Facades\Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('shipping_agent column required');
    }

    $orderSn = 'AWB-KURIR-BACKFILL';
    $shopId = 100;

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderSn,
        'shop_ref' => (string) $shopId,
        'order_status' => 'READY_TO_SHIP',
        'tracking_number' => '11004777015931',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'READY_TO_SHIP',
                        'shipping_carrier' => 'SPX Express',
                        'tracking_number' => '11004777015931',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => '11004777015931'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderSn,
                        'status' => 'READY',
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
    ]);

    app(ShopeeShippingDocumentService::class)->prepareShippingDocumentsForShop($shopId, [$orderSn]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
    expect($order)->not->toBeNull()
        ->and($order->shipping_agent)->toBe('SPX Express');
});

it('does not persist fulfilment warehouse during Minta AWB package resolve', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'platform_location_id')) {
        $this->markTestSkipped('platform_location_id column required');
    }

    $shopId = 100;
    $orderSn = 'AWB-NO-WH-PERSIST';
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Asal']);
    $otherWarehouse = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Lain']);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => (string) $shopId,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDZ',
        'platform_warehouse_name' => 'Asal',
        'warehouse_id' => $warehouse->id,
    ]);
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => (string) $shopId,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDA',
        'platform_warehouse_name' => 'Lain',
        'warehouse_id' => $otherWarehouse->id,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderSn,
        'shop_ref' => (string) $shopId,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => $warehouse->id,
        'platform_location_id' => 'IDZ',
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'J&T Express',
                        'item_list' => [
                            [
                                'product_location_id' => ['IDA'],
                                'model_sku' => 'SKU-MOVE',
                                'model_quantity_purchased' => 1,
                            ],
                        ],
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    [
                        'order_sn' => $orderSn,
                        'status' => 'READY',
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
    ]);

    app(ShopeeShippingDocumentService::class)->prepareShippingDocumentsForShop($shopId, [$orderSn]);

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
    expect($order)->not->toBeNull()
        ->and((int) $order->aria_warehouse_id)->toBe($warehouse->id)
        ->and($order->platform_location_id)->toBe('IDZ')
        ->and($order->warehouse_relocation_log)->toBeNull();
});

it('sends ship_order pickup address_id matching order fulfilment not address_list zero', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'platform_location_id')) {
        $this->markTestSkipped('platform_location_id column required');
    }

    $shopId = 100;
    $orderSn = 'AWB-PICKUP-WTC';
    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'WTC']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'CITOS']);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => (string) $shopId,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDW',
        'platform_warehouse_name' => 'WTC',
        'warehouse_id' => $wtc->id,
    ]);
    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => (string) $shopId,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDA',
        'platform_warehouse_name' => 'CITOS',
        'warehouse_id' => $citos->id,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderSn,
        'shop_ref' => (string) $shopId,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => $wtc->id,
        'platform_location_id' => 'IDW',
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_warehouse_filter_config*' => Http::response([
            'error' => '',
            'response' => [
                'warehouse_filters' => [
                    ['product_location_id' => 'IDW', 'address_id' => 5001],
                    ['product_location_id' => 'IDA', 'address_id' => 5002],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'SPX Express',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'info_needed' => [
                    'pickup' => ['address_id', 'pickup_time_id'],
                ],
                'pickup' => [
                    'address_list' => [
                        [
                            'address_id' => 5002,
                            'address' => 'CITOS pickup',
                            'time_slot_list' => [['pickup_time_id' => 'slot-citos']],
                        ],
                        [
                            'address_id' => 5001,
                            'address' => 'WTC pickup',
                            'time_slot_list' => [['pickup_time_id' => 'slot-wtc']],
                        ],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response([
            'error' => '',
            'response' => [],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'RESI-WTC'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'create shipping document first',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
    ]);

    app(ShopeeShippingDocumentService::class)->prepareShippingDocumentsForShop($shopId, [$orderSn]);

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), '/api/v2/logistics/ship_order')) {
            return false;
        }
        $body = $request->data();
        expect($body['pickup']['address_id'] ?? null)->toBe(5001);

        return true;
    });
});

it('sends ship_order pickup address_id from maintainer pickup_address_id on warehouse matrix', function () {
    if (! Schema::hasColumn('marketplace_warehouse_syncs', 'pickup_address_id')) {
        $this->artisan('migrate', ['--path' => 'database/migrations/2026_12_13_100000_install_shopee_pickup_address_mappings_table.php']);
    }

    $shopId = 100;
    $orderSn = 'AWB-PICKUP-EXPLICIT-MATRIX';
    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'WTC Matrix']);

    MarketplaceWarehouseSync::query()->create([
        'channel' => MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        'shop_ref' => (string) $shopId,
        'platform_warehouse_id' => '0',
        'platform_location_id' => 'IDW',
        'platform_warehouse_name' => 'WTC',
        'warehouse_id' => $wtc->id,
        'pickup_address_id' => 7777,
    ]);

    MarketplaceChannelOrder::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'order_ref' => $orderSn,
        'shop_ref' => (string) $shopId,
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'aria_warehouse_id' => $wtc->id,
        'platform_location_id' => 'IDW',
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderSn,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'SPX Express',
                        'package_list' => [],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_parameter*' => Http::response([
            'error' => '',
            'response' => [
                'info_needed' => [
                    'pickup' => ['address_id', 'pickup_time_id'],
                ],
                'pickup' => [
                    'address_list' => [
                        [
                            'address_id' => 5002,
                            'time_slot_list' => [['pickup_time_id' => 'slot-wrong']],
                        ],
                        [
                            'address_id' => 7777,
                            'time_slot_list' => [['pickup_time_id' => 'slot-matrix']],
                        ],
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/ship_order*' => Http::response([
            'error' => '',
            'response' => [],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'RESI-MATRIX'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'create shipping document first',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
    ]);

    app(ShopeeShippingDocumentService::class)->prepareShippingDocumentsForShop($shopId, [$orderSn]);

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), '/api/v2/logistics/ship_order')) {
            return false;
        }
        $body = $request->data();
        expect($body['pickup']['address_id'] ?? null)->toBe(7777)
            ->and($body['pickup']['pickup_time_id'] ?? null)->toBe('slot-matrix');

        return true;
    });
});
