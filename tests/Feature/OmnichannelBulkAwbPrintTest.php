<?php

use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceChannelOrderAwbPrint;
use App\Models\Omnichannel;
use App\Models\Setting;
use App\Models\User;
use App\Services\Marketplace\OmnichannelAwbPdfMerger;
use App\Services\Marketplace\OmnichannelAwbPdfStorage;
use App\Services\Marketplace\OmnichannelBulkAwbPdfDownloader;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeShippingDocumentService;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use App\Services\TikTokShop\TikTokShopShippingDocumentService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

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

function awbShippingDocumentParameterHttpResponse(string $orderSn = '', string $suggest = 'THERMAL_AIR_WAYBILL'): array
{
    $list = $orderSn !== ''
        ? [[
            'order_sn' => $orderSn,
            'suggest_shipping_document_type' => $suggest,
            'selectable_shipping_document_type_list' => [
                'NORMAL_AIR_WAYBILL',
                'THERMAL_AIR_WAYBILL',
            ],
        ]]
        : [];

    return [
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => $list],
        ]),
    ];
}

function bulkAwbTestPdf(string $label): string
{
    $pdf = new ShopeeAwbPortraitPdf('P', 'mm');
    $pdf->AddPage('P', [105, 148]);
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell(80, 8, $label);

    return $pdf->Output('S');
}

function unduhResponsePdfBinary(\Illuminate\Testing\TestResponse $response): string
{
    $contentType = (string) $response->headers->get('content-type');
    if (str_contains($contentType, 'zip')) {
        $zipBinary = $response->streamedContent();
        $tmp = tempnam(sys_get_temp_dir(), 'pest-awb-zip');
        file_put_contents($tmp, $zipBinary);
        $zip = new ZipArchive;
        expect($zip->open($tmp))->toBeTrue()
            ->and($zip->numFiles)->toBe(1);
        $pdf = (string) $zip->getFromIndex(0);
        $zip->close();
        @unlink($tmp);

        return $pdf;
    }

    return $response->streamedContent();
}

function seedStoredAwbPdf(string $storageChannel, string $orderRef, ?string $pdf = null): void
{
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        return;
    }

    $label = $storageChannel === 'tiktok' ? 'TT-'.$orderRef : 'AWB-'.$orderRef;
    app(OmnichannelAwbPdfStorage::class)->store(
        $storageChannel,
        $orderRef,
        $pdf ?? bulkAwbTestPdf($label),
    );
}

function awbOrderDetailResponse(string $orderSn, string $orderStatus = 'PROCESSED', string $tracking = 'SPXAWB123'): array
{
    return [
        'error' => '',
        'response' => [
            'order_list' => [
                [
                    'order_sn' => $orderSn,
                    'order_status' => $orderStatus,
                    'tracking_number' => $tracking,
                    'package_list' => [],
                ],
            ],
        ],
    ];
}

it('skips unsupported marketplace rows when printing awb', function () {
    $user = User::factory()->create(['id' => 48]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'lazada', 'order_ref' => 'LZ-001', 'shop_ref' => '1'],
            ['channel' => 'blibli', 'order_ref' => 'BL-002', 'shop_ref' => '2'],
        ],
    ]);

    $response->assertRedirect();
    $response->assertSessionHas('error');
    Http::assertNothingSent();
});

it('requests then downloads tiktok awb pdf in mock driver', function () {
    config(['tiktok_shop.driver' => 'mock', 'tiktok_shop.shop_cipher' => 'MOCK_TTS_SHOP_CIPHER']);

    $user = User::factory()->create(['id' => 49]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderId = 'AWB-TT-001';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderId,
        'shop_ref' => 'MOCK_TTS_SHOP_CIPHER',
        'order_status' => 'AWAITING_SHIPMENT',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'https://mock.tiktok.local/*' => Http::response('%PDF-1.4 mock-tiktok-label', 200, ['Content-Type' => 'application/pdf']),
    ]);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'tiktok', 'order_ref' => $orderId, 'shop_ref' => 'MOCK_TTS_SHOP_CIPHER'],
        ],
    ])->assertRedirect()->assertSessionHas('success');

    $channelOrder = MarketplaceChannelOrder::query()->where('order_ref', $orderId)->first();
    expect($channelOrder->awb_document_ready_at)->not->toBeNull();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'tiktok', 'order_ref' => $orderId, 'shop_ref' => 'MOCK_TTS_SHOP_CIPHER'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    expect($response->streamedContent())->toContain('%PDF');

    $channelOrder->refresh();
    expect($channelOrder->order_status)->toBe('AWAITING_COLLECTION')
        ->and((int) $channelOrder->awb_printed_by)->toBe((int) $user->id)
        ->and($channelOrder->awb_printed_at)->not->toBeNull();
});

it('requests then downloads shopee awb pdf for selected orders', function () {
    $user = User::factory()->create(['id' => 42]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-TEST-001';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake(array_merge(awbShippingDocumentParameterHttpResponse($orderSn), [
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response(
            awbOrderDetailResponse($orderSn),
        ),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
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
            bulkAwbTestPdf('AWB-'.$orderSn),
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]));

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertRedirect()->assertSessionHas('success');

    $channelOrder = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
    expect($channelOrder->awb_document_ready_at)->not->toBeNull();
    if (Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        $channelOrder->refresh();
        expect($channelOrder->awb_stored_path)->not->toBeNull()
            ->and($channelOrder->awb_stored_at)->not->toBeNull();
        expect(\Illuminate\Support\Facades\Storage::disk('local')->exists((string) $channelOrder->awb_stored_path))->toBeTrue();
    }

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk()
        ->assertSessionMissing('error');
    $response->assertHeader('content-type', 'application/pdf');
    expect($response->streamedContent())->toContain('%PDF');

    expect(MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->value('order_status'))
        ->toBe('READY_TO_SHIP');

    $channelOrder->refresh();
    expect($channelOrder)->not->toBeNull()
        ->and((int) $channelOrder->awb_printed_by)->toBe((int) $user->id)
        ->and($channelOrder->awb_printed_at)->not->toBeNull();

    expect(Jubelioorder::query()->where('invoice', 'SP-'.$orderSn)->exists())->toBeFalse();
});

it('does not precreate jubelio queue on awb print', function () {
    $user = User::factory()->create(['id' => 42]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-STOP-GATE-001';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake(array_merge(awbShippingDocumentParameterHttpResponse($orderSn), [
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response(
            awbOrderDetailResponse($orderSn),
        ),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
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
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            bulkAwbTestPdf('AWB-'.$orderSn),
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]));

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertRedirect();

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertOk();

    expect(Jubelioorder::query()->where('invoice', 'SP-'.$orderSn)->exists())->toBeFalse();
});

it('does not precreate jubelio queue on awb when native post sells enabled', function () {
    config(['marketplace.post_sell.enabled' => true]);

    $user = User::factory()->create(['id' => 42]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-NATIVE-GATE-001';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake(array_merge(awbShippingDocumentParameterHttpResponse($orderSn), [
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response(
            awbOrderDetailResponse($orderSn),
        ),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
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
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            bulkAwbTestPdf('AWB-'.$orderSn),
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]));

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertRedirect();

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertOk();

    expect(Jubelioorder::query()->where('invoice', 'SP-'.$orderSn)->exists())->toBeFalse();
});

it('shows awb toolbar on current orders view', function () {
    $admin = User::factory()->create();

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => 'UI-AWB-SN',
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'marketplace_ordered_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'awb_printed_by' => $admin->id,
        'awb_printed_at' => now(),
    ]);

    $response = $this->actingAs($admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']));

    $response->assertOk()
        ->assertSee('data-testid="omnichannel-awb-toolbar"', false)
        ->assertSee('Minta AWB', false)
        ->assertSee('Unduh AWB', false)
        ->assertSee('data-testid="omnichannel-awb-row-', false)
        ->assertSee($admin->username, false)
        ->assertSee('x-data="omnichannelOrdersPage(', false)
        ->assertSee('omnichannelOrdersPage', false);

    $html = $response->getContent();
    $pageMarker = 'data-testid="omnichannel-orders-page"';
    $markerPos = strpos($html, $pageMarker);
    expect($markerPos)->not->toBeFalse();
    $pageDivHead = substr($html, $markerPos, 400);
    expect($pageDivHead)->not->toContain('revokeObjectURL')
        ->and($pageDivHead)->not->toContain('submitAwbDownload')
        ->and($pageDivHead)->not->toContain('redirect: \'manual\'');
});

it('does not overwrite jubelio scanner user when awb print touches queue row', function () {
    $printer = User::factory()->create(['id' => 43]);
    $scanner = User::factory()->create(['id' => 44]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $printer->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-SCANNER-LOCK';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Jubelioorder::query()->create([
        'jubelio_order_id' => 'shopee-push:'.$orderSn,
        'source' => Jubelioorder::SOURCE_SHOPEE_PUSH,
        'invoice' => 'SP-'.$orderSn,
        'type' => 'SELL',
        'order_status' => 'READY_TO_SHIP',
        'run_count' => 0,
        'user_id' => $scanner->id,
        'status' => 0,
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response(
            awbOrderDetailResponse($orderSn),
        ),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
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
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 fake',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    awbMarkDocumentReady($orderSn);

    $this->actingAs($printer)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertOk();

    $queue = Jubelioorder::query()->where('invoice', 'SP-'.$orderSn)->first();
    expect($queue)->not->toBeNull()
        ->and((int) $queue->user_id)->toBe((int) $scanner->id);

    $channelOrder = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
    expect((int) $channelOrder->awb_printed_by)->toBe((int) $printer->id);
});

function fakeShopeeAwbHttpForOrder(string $orderSn): void
{
    Http::fake(array_merge(awbShippingDocumentParameterHttpResponse($orderSn), [
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response(
            awbOrderDetailResponse($orderSn),
        ),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPXAWB123'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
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
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            bulkAwbTestPdf('AWB-'.$orderSn),
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]));
}

function awbMarkDocumentReady(string $orderSn, bool $seedStoredPdf = true): void
{
    MarketplaceChannelOrder::query()
        ->where('channel', 'shopee')
        ->where('order_ref', $orderSn)
        ->update(['awb_document_ready_at' => now()]);

    if ($seedStoredPdf) {
        seedStoredAwbPdf('shopee', $orderSn);
    }
}

it('blocks second awb print without reprint permission', function () {
    $user = User::factory()->create(['id' => 45]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-ONCE-ONLY';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'awb_printed_by' => $user->id,
        'awb_printed_at' => now()->subHour(),
    ]);

    MarketplaceChannelOrderAwbPrint::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'user_id' => $user->id,
        'printed_at' => now()->subHour(),
        'is_reprint' => false,
    ]);

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertRedirect();
    $response->assertSessionHas('error');
    expect(session('error'))->toContain('AWB sudah pernah dicetak');
    Http::assertNothingSent();
    expect(MarketplaceChannelOrderAwbPrint::query()->where('order_ref', $orderSn)->count())->toBe(1);
});

it('allows awb reprint with reprint permission and records audit rows', function () {
    $user = User::factory()->create(['id' => 46]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    Permission::findOrCreate(Omnichannel::getPermissions()['awb-reprint'], 'web');
    $user->givePermissionTo([
        Omnichannel::getPermissions()['orders'],
        Omnichannel::getPermissions()['awb-reprint'],
    ]);

    $orderSn = 'AWB-REPRINT-OK';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'awb_printed_by' => $user->id,
        'awb_printed_at' => now()->subDay(),
    ]);

    MarketplaceChannelOrderAwbPrint::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'user_id' => $user->id,
        'printed_at' => now()->subDay(),
        'is_reprint' => false,
    ]);

    fakeShopeeAwbHttpForOrder($orderSn);
    awbMarkDocumentReady($orderSn);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertOk();

    $prints = MarketplaceChannelOrderAwbPrint::query()
        ->where('order_ref', $orderSn)
        ->orderBy('id')
        ->get();

    expect($prints)->toHaveCount(2)
        ->and((bool) $prints[1]->is_reprint)->toBeTrue();
});

it('allows superadmin to reprint awb without explicit permission', function () {
    $admin = User::factory()->create(['id' => 1, 'username' => 'superadmin']);

    $orderSn = 'AWB-SUPER-REPRINT';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'awb_printed_by' => 2,
        'awb_printed_at' => now()->subHours(2),
    ]);

    fakeShopeeAwbHttpForOrder($orderSn);
    awbMarkDocumentReady($orderSn);

    $this->actingAs($admin)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertOk();

    expect(MarketplaceChannelOrderAwbPrint::query()->where('order_ref', $orderSn)->count())->toBe(1);
});

it('registers omnichannel awb reprint permission via generator', function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');

    expect(Permission::query()->where('name', Omnichannel::getPermissions()['awb-reprint'])->exists())
        ->toBeTrue();
});

it('appends awb audit row on first successful print', function () {
    $user = User::factory()->create(['id' => 47]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-AUDIT-FIRST';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    fakeShopeeAwbHttpForOrder($orderSn);
    awbMarkDocumentReady($orderSn);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertOk();

    $audit = MarketplaceChannelOrderAwbPrint::query()->where('order_ref', $orderSn)->first();
    expect($audit)->not->toBeNull()
        ->and((int) $audit->user_id)->toBe((int) $user->id)
        ->and((bool) $audit->is_reprint)->toBeFalse();
});

it('downloads awb for ready_to_ship order when shipping document is already ready', function () {
    $user = User::factory()->create(['id' => 49]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = '2611245VU2MSJP';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake(array_merge(awbShippingDocumentParameterHttpResponse($orderSn), [
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response(
            awbOrderDetailResponse($orderSn, 'READY_TO_SHIP', 'SPXID2611245'),
        ),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'status' => 'READY'],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            bulkAwbTestPdf('AWB-'.$orderSn),
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]));

    awbMarkDocumentReady($orderSn);

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk();
    expect($response->streamedContent())->toContain('%PDF');

    Http::assertNotSent(function ($request) {
        return str_contains($request->url(), '/api/v2/logistics/create_shipping_document');
    });
});

it('rejects unduh when offline awb storage is missing despite ready flag', function () {
    $user = User::factory()->create(['id' => 50]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-BATCH-FAIL';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake();

    awbMarkDocumentReady($orderSn, seedStoredPdf: false);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])
        ->assertRedirect()
        ->assertSessionHas('error');

    expect(session('error'))->toContain($orderSn)->toContain('Minta AWB');
    Http::assertNothingSent();
});

it('completes awb when create returns tracking_number_invalid but label task becomes ready', function () {
    $user = User::factory()->create(['id' => 50]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-BATCH-FAIL';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake(array_merge(awbShippingDocumentParameterHttpResponse($orderSn), [
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response(
            awbOrderDetailResponse($orderSn, 'READY_TO_SHIP', 'SPXFAIL001'),
        ),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPXFAIL001'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::sequence()
            ->push([
                'error' => 'common.batch_api_all_failed',
                'message' => 'Failed, please check result_list for more details.',
                'request_id' => 'req-batch-fail-99',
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
                'request_id' => 'req-batch-fail-99',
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
                'request_id' => 'req-batch-fail-99',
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
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        [
                            'order_sn' => $orderSn,
                            'status' => 'FAILED',
                            'fail_error' => 'logistics.shipping_document_should_print_first',
                            'fail_message' => 'create shipping document first',
                        ],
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
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ])
            ->whenEmpty(Http::response([
                'error' => '',
                'response' => ['result_list' => [['order_sn' => $orderSn, 'status' => 'READY']]],
            ])),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 batch-invalid-fallback',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
        // Never reach the real host from a test.
        'partner.shopeemobile.com/*' => Http::response(['error' => 'error_auth', 'message' => 'Invalid access_token'], 403),
    ]));

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertRedirect()->assertSessionHas('success');

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk();
    expect($response->streamedContent())->toContain('%PDF');
});

it('continues awb flow when create returns duplicate package error', function () {
    $user = User::factory()->create(['id' => 51]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-DUP-CREATE';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake(array_merge(awbShippingDocumentParameterHttpResponse($orderSn), [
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
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => 'must_not_call',
        ], 500),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 dup-recovered',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]));

    awbMarkDocumentReady($orderSn);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertOk();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/v2/logistics/create_shipping_document'));
});

it('continues awb flow when probe returns should_print_first as top-level error', function () {
    $user = User::factory()->create(['id' => 52]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = '2611245VU2MSJP';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    Http::fake([
        'partner.shopeemobile.com/api/v2/order/get_order_detail*' => Http::response(
            awbOrderDetailResponse($orderSn, 'READY_TO_SHIP', 'SPXID2611245'),
        ),
        'partner.shopeemobile.com/api/v2/logistics/get_tracking_number*' => Http::response([
            'error' => '',
            'response' => ['tracking_number' => 'SPXID2611245'],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
            ->push([
                'error' => 'logistics.shipping_document_should_print_first',
                'message' => 'The package should print first. Detail: these orders: '.$orderSn.' should print',
                'request_id' => 'e3e3e7f361006cda1f5527c2afbec000',
            ])
            ->push([
                'error' => '',
                'response' => [
                    'result_list' => [
                        ['order_sn' => $orderSn, 'status' => 'READY'],
                    ],
                ],
            ])
            ->whenEmpty(Http::response([
                'error' => '',
                'response' => ['result_list' => [['order_sn' => $orderSn, 'status' => 'READY']]],
            ])),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 probe-should-print-first',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
        // Never reach the real host from a test.
        'partner.shopeemobile.com/*' => Http::response(['error' => 'error_auth', 'message' => 'Invalid access_token'], 403),
    ]);

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertRedirect()->assertSessionHas('success');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/api/v2/logistics/create_shipping_document');
    });
});

it('calls ship_order before create for processed orders without tracking', function () {
    $user = User::factory()->create(['id' => 53]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-SHIP-FIRST';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'PROCESSED',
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
                        'order_status' => 'PROCESSED',
                        'tracking_number' => '',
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
            'response' => ['tracking_number' => 'SPX-SHIP-FIRST'],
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
            ])
            ->whenEmpty(Http::response([
                'error' => '',
                'response' => ['result_list' => [['order_sn' => $orderSn, 'status' => 'READY']]],
            ])),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => '',
            'response' => [
                'result_list' => [
                    ['order_sn' => $orderSn, 'fail_error' => ''],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 ship-first-flow',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])->assertRedirect()->assertSessionHas('success');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/api/v2/logistics/ship_order');
    });
});

it('bulk unduh xhr returns one application pdf for multi-select stored offline', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        $this->markTestSkipped('awb_stored_path column required');
    }

    Storage::fake(OmnichannelAwbPdfStorage::DISK);

    $user = User::factory()->create(['id' => 65]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSns = ['XHR-BULK-001', 'XHR-BULK-002'];
    $storage = app(OmnichannelAwbPdfStorage::class);

    foreach ($orderSns as $orderSn) {
        MarketplaceChannelOrder::query()->create([
            'channel' => 'shopee',
            'order_ref' => $orderSn,
            'shop_ref' => '100',
            'order_status' => 'READY_TO_SHIP',
            'last_event_at' => now(),
            'first_received_at' => now(),
            'awb_document_ready_at' => now(),
        ]);
        $storage->store('shopee', $orderSn, bulkAwbTestPdf('AWB-'.$orderSn));
    }

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSns[0], 'shop_ref' => '100'],
            ['channel' => 'shopee', 'order_ref' => $orderSns[1], 'shop_ref' => '100'],
        ],
    ], [
        'X-Requested-With' => 'XMLHttpRequest',
        'Accept' => 'application/pdf, application/zip',
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    expect(unduhResponsePdfBinary($response))->toStartWith('%PDF');
    expect($response->headers->get('content-disposition'))->toContain('.zip');
});

it('bulk unduh returns all same-courier orders when awb pdfs are already stored offline', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        $this->markTestSkipped('awb_stored_path column required');
    }

    Storage::fake(OmnichannelAwbPdfStorage::DISK);

    $user = User::factory()->create(['id' => 63]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSns = ['STORED-BULK-001', 'STORED-BULK-002'];
    $storage = app(OmnichannelAwbPdfStorage::class);

    foreach ($orderSns as $orderSn) {
        MarketplaceChannelOrder::query()->create([
            'channel' => 'shopee',
            'order_ref' => $orderSn,
            'shop_ref' => '100',
            'order_status' => 'READY_TO_SHIP',
            'last_event_at' => now(),
            'first_received_at' => now(),
            'awb_document_ready_at' => now(),
        ]);
        $storage->store('shopee', $orderSn, bulkAwbTestPdf('AWB-'.$orderSn));
    }

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSns[0], 'shop_ref' => '100'],
            ['channel' => 'shopee', 'order_ref' => $orderSns[1], 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    $pdf = unduhResponsePdfBinary($response);
    expect($pdf)->toStartWith('%PDF')
        ->and(str_contains($pdf, '/Count 2'))->toBeTrue();

    Http::assertNothingSent();

    foreach ($orderSns as $orderSn) {
        expect(MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->value('awb_printed_at'))->not->toBeNull();
    }
});

it('downloads awb for two shopee orders selected in one post', function () {
    $user = User::factory()->create(['id' => 60]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSns = ['BULK-DL-001', 'BULK-DL-002'];
    foreach ($orderSns as $orderSn) {
        MarketplaceChannelOrder::query()->create([
            'channel' => 'shopee',
            'order_ref' => $orderSn,
            'shop_ref' => '100',
            'order_status' => 'READY_TO_SHIP',
            'last_event_at' => now(),
            'first_received_at' => now(),
            'awb_document_ready_at' => now(),
        ]);
        seedStoredAwbPdf('shopee', $orderSn);
    }

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSns[0], 'shop_ref' => '100'],
            ['channel' => 'shopee', 'order_ref' => $orderSns[1], 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    expect(unduhResponsePdfBinary($response))->toContain('%PDF');
    Http::assertNothingSent();

    foreach ($orderSns as $orderSn) {
        $channelOrder = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
        expect($channelOrder)->not->toBeNull()
            ->and($channelOrder->awb_printed_at)->not->toBeNull();
    }

});

it('downloads merged shopee awb pdf for mixed courier bulk selection when documents are ready', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('shipping_agent column required');
    }

    $user = User::factory()->create(['id' => 62]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orders = [
        ['order_ref' => 'MIX-KURIR-JNE', 'shipping_agent' => 'JNE'],
        ['order_ref' => 'MIX-KURIR-ANT', 'shipping_agent' => 'Anteraja'],
    ];

    foreach ($orders as $row) {
        MarketplaceChannelOrder::query()->create([
            'channel' => 'shopee',
            'order_ref' => $row['order_ref'],
            'shop_ref' => '100',
            'order_status' => 'READY_TO_SHIP',
            'shipping_agent' => $row['shipping_agent'],
            'last_event_at' => now(),
            'first_received_at' => now(),
            'awb_document_ready_at' => now(),
        ]);
        seedStoredAwbPdf('shopee', $row['order_ref']);
    }

    $orderSns = array_column($orders, 'order_ref');

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSns[0], 'shop_ref' => '100'],
            ['channel' => 'shopee', 'order_ref' => $orderSns[1], 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    $pdf = unduhResponsePdfBinary($response);
    expect($pdf)->toStartWith('%PDF');
    expect(str_contains($pdf, '/Count 2'))->toBeTrue();

    Http::assertNothingSent();

    foreach ($orderSns as $orderSn) {
        $channelOrder = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
        expect($channelOrder)->not->toBeNull()
            ->and($channelOrder->awb_printed_at)->not->toBeNull();
        if (Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
            expect($channelOrder->awb_stored_path)->not->toBeNull()
                ->and($channelOrder->awb_stored_at)->not->toBeNull();
        }
    }
});

it('skips unmapped shopee shop rows but still downloads valid bulk selection', function () {
    $user = User::factory()->create(['id' => 61]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $goodOrder = 'BULK-DL-GOOD';
    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $goodOrder,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'awb_document_ready_at' => now(),
    ]);

    awbMarkDocumentReady($goodOrder);

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => 'BULK-DL-BAD-SHOP', 'shop_ref' => 'not-a-real-shop'],
            ['channel' => 'shopee', 'order_ref' => $goodOrder, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    $response->assertSessionHas('warning');
    expect(MarketplaceChannelOrder::query()->where('order_ref', $goodOrder)->value('awb_printed_at'))->not->toBeNull();
});

it('forbids awb download without omnichannel orders permission', function () {
    $user = User::factory()->create(['id' => 88]);

    $this->actingAs($user)
        ->post(route('omnichannel.orders.shipping-documents'), [
            'rows' => [
                ['channel' => 'shopee', 'order_ref' => 'X', 'shop_ref' => '100'],
            ],
        ])
        ->assertForbidden();
});

it('bulk unduh merges four stored spx awb pdfs offline into one file in zip', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        $this->markTestSkipped('awb_stored_path column required');
    }

    Storage::fake(OmnichannelAwbPdfStorage::DISK);

    $user = User::factory()->create(['id' => 64]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSns = [
        '26123089TCMAYD',
        '2612307SNSNYR9',
        '2612307S9863DY',
        '2612297FCEJYAQ',
    ];

    foreach ($orderSns as $orderSn) {
        MarketplaceChannelOrder::query()->create([
            'channel' => 'shopee',
            'order_ref' => $orderSn,
            'shop_ref' => '100',
            'order_status' => 'READY_TO_SHIP',
            'shipping_agent' => 'SPX Instant',
            'last_event_at' => now(),
            'first_received_at' => now(),
            'awb_document_ready_at' => now(),
        ]);
        seedStoredAwbPdf('shopee', $orderSn);
    }

    Http::fake();

    $rows = array_map(
        fn (string $sn) => ['channel' => 'shopee', 'order_ref' => $sn, 'shop_ref' => '100'],
        $orderSns,
    );

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => $rows,
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    $pdf = unduhResponsePdfBinary($response);
    expect($pdf)->toStartWith('%PDF')
        ->and(str_contains($pdf, '/Count 4'))->toBeTrue();

    Http::assertNothingSent();
});

it('bulk unduh merges shopee and tiktok stored pdfs in selection order', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        $this->markTestSkipped('awb_stored_path column required');
    }

    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    config(['tiktok_shop.driver' => 'mock', 'tiktok_shop.shop_cipher' => 'MOCK_TTS_SHOP_CIPHER']);

    $user = User::factory()->create(['id' => 67]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $shopeeSn = 'CROSS-MERGE-SHOPEE';
    $tiktokId = 'CROSS-MERGE-TT';

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $shopeeSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'awb_document_ready_at' => now(),
    ]);
    MarketplaceChannelOrder::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $tiktokId,
        'shop_ref' => 'MOCK_TTS_SHOP_CIPHER',
        'order_status' => 'AWAITING_COLLECTION',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'awb_document_ready_at' => now(),
    ]);

    seedStoredAwbPdf('shopee', $shopeeSn);
    seedStoredAwbPdf('tiktok', $tiktokId);

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $shopeeSn, 'shop_ref' => '100'],
            ['channel' => 'tiktok', 'order_ref' => $tiktokId, 'shop_ref' => 'MOCK_TTS_SHOP_CIPHER'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    expect(str_contains(unduhResponsePdfBinary($response), '/Count 2'))->toBeTrue();
    Http::assertNothingSent();
});

it('bulk unduh redirects when stored awb missing for an order', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        $this->markTestSkipped('awb_stored_path column required');
    }

    Storage::fake(OmnichannelAwbPdfStorage::DISK);

    $user = User::factory()->create(['id' => 68]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $readySn = 'MISSING-STORE-READY';
    $missingSn = 'MISSING-STORE-NOFILE';

    foreach ([$readySn, $missingSn] as $orderSn) {
        MarketplaceChannelOrder::query()->create([
            'channel' => 'shopee',
            'order_ref' => $orderSn,
            'shop_ref' => '100',
            'order_status' => 'READY_TO_SHIP',
            'last_event_at' => now(),
            'first_received_at' => now(),
            'awb_document_ready_at' => now(),
        ]);
    }

    seedStoredAwbPdf('shopee', $readySn);

    Http::fake();

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $readySn, 'shop_ref' => '100'],
            ['channel' => 'shopee', 'order_ref' => $missingSn, 'shop_ref' => '100'],
        ],
    ]);

    $response->assertRedirect()->assertSessionHas('error');
    expect(session('error'))->toContain($missingSn)->toContain('Minta AWB')->not->toContain($readySn);

    $ready = MarketplaceChannelOrder::query()->where('order_ref', $readySn)->first();
    $missing = MarketplaceChannelOrder::query()->where('order_ref', $missingSn)->first();
    expect($ready->error_status)->toBeNull()
        ->and($ready->awb_printed_at)->toBeNull()
        ->and($missing->error_status)->toBe('awb_failed')
        ->and($missing->awb_printed_at)->toBeNull();
});

/**
 * @param  list<array{0: string, 1: string, 2?: bool}>  $orders  channel, order_ref, awb ready
 * @return list<array{channel: string, order_ref: string, shop_ref: string}>
 */
function unduhOrders(array $orders): array
{
    config(['tiktok_shop.driver' => 'mock', 'tiktok_shop.shop_cipher' => 'MOCK_TTS_SHOP_CIPHER']);

    $rows = [];
    foreach ($orders as $order) {
        [$channel, $orderRef] = $order;
        $shopRef = $channel === 'shopee' ? '100' : 'MOCK_TTS_SHOP_CIPHER';
        MarketplaceChannelOrder::query()->create([
            'channel' => $channel,
            'order_ref' => $orderRef,
            'shop_ref' => $shopRef,
            'order_status' => $channel === 'shopee' ? 'READY_TO_SHIP' : 'AWAITING_COLLECTION',
            'last_event_at' => now(),
            'first_received_at' => now(),
            'awb_document_ready_at' => ($order[2] ?? true) ? now() : null,
        ]);
        $rows[] = ['channel' => $channel, 'order_ref' => $orderRef, 'shop_ref' => $shopRef];
    }

    return $rows;
}

function unduhUser(): User
{
    $user = User::factory()->create();
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    return $user;
}

/**
 * @return list<string>
 */
function unduhPageTexts(string $pdf): array
{
    return array_map(
        static fn ($page) => trim($page->getText()),
        (new Smalot\PdfParser\Parser)->parseContent($pdf)->getPages(),
    );
}

it('bulk unduh gives eight shopee orders as eight distinct pages in selection order', function () {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    Http::fake();

    $refs = ['SHP-5', 'SHP-2', 'SHP-8', 'SHP-1', 'SHP-7', 'SHP-3', 'SHP-6', 'SHP-4'];
    $rows = unduhOrders(array_map(fn (string $ref) => ['shopee', $ref], $refs));
    foreach ($refs as $ref) {
        seedStoredAwbPdf('shopee', $ref);
    }

    $response = $this->actingAs(unduhUser())->post(route('omnichannel.orders.shipping-documents'), ['rows' => $rows]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    expect(unduhPageTexts(unduhResponsePdfBinary($response)))
        ->toBe(array_map(fn (string $ref) => 'AWB-'.$ref, $refs));
    Http::assertNothingSent();
});

it('bulk unduh interleaves tiktok and shopee labels in selection order', function () {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    Http::fake();

    $rows = unduhOrders([['tiktok', '580001'], ['shopee', 'SHP-A'], ['tiktok', '580002']]);
    seedStoredAwbPdf('tiktok', '580001', file_get_contents(base_path('tests/Fixtures/awb/compressed-xref.pdf')));
    seedStoredAwbPdf('shopee', 'SHP-A');
    seedStoredAwbPdf('tiktok', '580002');

    $response = $this->actingAs(unduhUser())->post(route('omnichannel.orders.shipping-documents'), ['rows' => $rows]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    expect(unduhPageTexts(unduhResponsePdfBinary($response)))->toBe(['TT-SAMPLE', 'AWB-SHP-A', 'TT-580002']);
    Http::assertNothingSent();
});

it('bulk unduh stops and names a selected order that never had minta awb', function () {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    Http::fake();

    $rows = unduhOrders([['shopee', 'SHP-OK'], ['tiktok', '580009', false]]);
    seedStoredAwbPdf('shopee', 'SHP-OK');

    $this->actingAs(unduhUser())->post(route('omnichannel.orders.shipping-documents'), ['rows' => $rows])
        ->assertRedirect()->assertSessionHas('error');

    expect(session('error'))->toContain('580009')->not->toContain('SHP-OK')
        ->and(MarketplaceChannelOrder::query()->whereNotNull('awb_printed_at')->count())->toBe(0);
});

it('bulk unduh keeps an unmergeable label as a separate pdf in the same zip', function () {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    Http::fake();

    $rows = unduhOrders([['shopee', 'SHP-1'], ['tiktok', '580010'], ['shopee', 'SHP-2']]);
    $encrypted = file_get_contents(base_path('tests/Fixtures/awb/encrypted.pdf'));
    seedStoredAwbPdf('shopee', 'SHP-1');
    seedStoredAwbPdf('tiktok', '580010', $encrypted);
    seedStoredAwbPdf('shopee', 'SHP-2');

    $response = $this->actingAs(unduhUser())->post(route('omnichannel.orders.shipping-documents'), ['rows' => $rows]);

    $response->assertOk()->assertHeader('content-type', 'application/zip')->assertSessionHas('warning');
    expect(session('warning'))->toContain('580010');

    $tmp = tempnam(sys_get_temp_dir(), 'pest-awb-zip');
    file_put_contents($tmp, $response->streamedContent());
    $zip = new ZipArchive;
    $zip->open($tmp);
    expect($zip->numFiles)->toBe(2)
        ->and(unduhPageTexts((string) $zip->getFromIndex(0)))->toBe(['AWB-SHP-1', 'AWB-SHP-2'])
        ->and($zip->getFromName('terpisah-580010.pdf'))->toBe($encrypted);
    $zip->close();
    @unlink($tmp);
});

it('bulk unduh still delivers every label when the pdf library is missing on the server', function () {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    Http::fake();
    app()->bind(OmnichannelAwbPdfMerger::class, fn () => new class extends OmnichannelAwbPdfMerger
    {
        protected function pdfLibraryInstalled(): bool
        {
            return false;
        }
    });

    $rows = unduhOrders([['shopee', 'SHP-1'], ['tiktok', '580011']]);
    seedStoredAwbPdf('shopee', 'SHP-1');
    seedStoredAwbPdf('tiktok', '580011');

    $response = $this->actingAs(unduhUser())->post(route('omnichannel.orders.shipping-documents'), ['rows' => $rows]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    expect(session('warning'))->toContain('composer install')->toContain('SHP-1, 580011');

    $tmp = tempnam(sys_get_temp_dir(), 'pest-awb-zip');
    file_put_contents($tmp, $response->streamedContent());
    $zip = new ZipArchive;
    $zip->open($tmp);
    expect($zip->numFiles)->toBe(2)
        ->and(unduhPageTexts((string) $zip->getFromName('terpisah-SHP-1.pdf')))->toBe(['AWB-SHP-1'])
        ->and(unduhPageTexts((string) $zip->getFromName('terpisah-580011.pdf')))->toBe(['TT-580011']);
    $zip->close();
    @unlink($tmp);
});

it('minta awb stores one label per order so a partial unduh prints only the selected orders', function (string $channel) {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    Http::fake();

    $refs = ['70001', '70002', '70003'];
    $rows = unduhOrders(array_map(fn (string $ref) => [$channel, $ref], $refs));

    // Like the real services: several orders in one call come back as one merged PDF.
    $download = function ($shop, array $orderRefs): array {
        $pdf = new ShopeeAwbPortraitPdf('P', 'mm');
        foreach ($orderRefs as $ref) {
            $pdf->AddPage('P', [105, 148]);
            $pdf->SetFont('Helvetica', '', 10);
            $pdf->Cell(80, 8, 'LABEL-'.$ref);
        }

        return [$pdf->Output('S')];
    };

    $downloader = app(OmnichannelBulkAwbPdfDownloader::class);
    if ($channel === 'shopee') {
        $service = Mockery::mock(ShopeeShippingDocumentService::class);
        $service->shouldReceive('downloadPdfBatchesForShop')->andReturnUsing($download);
        $downloader->prefetchShopeeStorageAfterPrepare($service, 100, $refs);
    } else {
        $service = Mockery::mock(TikTokShopShippingDocumentService::class);
        $service->shouldReceive('downloadPdfBatchesForShop')->andReturnUsing($download);
        $downloader->prefetchTikTokStorageAfterPrepare($service, 'MOCK_TTS_SHOP_CIPHER', $refs);
    }

    $response = $this->actingAs(unduhUser())->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [$rows[2], $rows[0]],
    ]);

    $response->assertOk();
    expect(unduhPageTexts(unduhResponsePdfBinary($response)))->toBe(['LABEL-70003', 'LABEL-70001']);
})->with(['shopee', 'tiktok']);

it('minta awb keeps storing the other labels when one order fails', function () {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    unduhOrders([['tiktok', '70011'], ['tiktok', '70012'], ['tiktok', '70013']]);

    $service = Mockery::mock(TikTokShopShippingDocumentService::class);
    $service->shouldReceive('downloadPdfBatchesForShop')->andReturnUsing(
        fn ($shop, array $refs) => $refs === ['70012']
            ? throw new RuntimeException('label not ready')
            : [bulkAwbTestPdf('LABEL-'.$refs[0])],
    );
    app(OmnichannelBulkAwbPdfDownloader::class)
        ->prefetchTikTokStorageAfterPrepare($service, 'MOCK_TTS_SHOP_CIPHER', ['70011', '70012', '70013']);

    $storage = app(OmnichannelAwbPdfStorage::class);
    expect($storage->readStoredIfPresent('tiktok', '70011'))->not->toBeNull()
        ->and($storage->readStoredIfPresent('tiktok', '70012'))->toBeNull()
        ->and($storage->readStoredIfPresent('tiktok', '70013'))->not->toBeNull();
});

/**
 * Marketplace doubles for Minta: every shop resolves to itself and each order has its own label.
 *
 * @param  list<string>  $failingRefs
 */
function fakeMintaMarketplaces(array $failingRefs = []): void
{
    $download = fn ($shop, array $refs) => in_array($refs[0], $failingRefs, true)
        ? throw new RuntimeException('label not ready')
        : [bulkAwbTestPdf('LABEL-'.implode('+', $refs))];

    $shopee = Mockery::mock(ShopeeShippingDocumentService::class);
    $shopee->shouldReceive('resolveShopId')->andReturnUsing(fn ($ref) => (int) $ref);
    $shopee->shouldReceive('prepareShippingDocumentsForShop');
    $shopee->shouldReceive('downloadPdfBatchesForShop')->andReturnUsing($download);
    app()->instance(ShopeeShippingDocumentService::class, $shopee);

    $tiktok = Mockery::mock(TikTokShopShippingDocumentService::class);
    $tiktok->shouldReceive('resolveShopCipher')->andReturnUsing(fn ($ref) => $ref);
    $tiktok->shouldReceive('prepareShippingDocumentsForShop');
    $tiktok->shouldReceive('downloadPdfBatchesForShop')->andReturnUsing($download);
    app()->instance(TikTokShopShippingDocumentService::class, $tiktok);
}

/**
 * @return list<array{channel: string, order_ref: string, shop_ref: string}>
 */
function mixedMarketplaceRows(): array
{
    $rows = [];
    foreach ([
        ['tiktok', '90001', 'CIPHER-TOKO', 'TOKOPEDIA'],
        ['shopee', 'SHP-90', '100', null],
        ['tiktok', '90002', 'CIPHER-TTS', 'TIKTOK_SHOP'],
        ['shopee', 'SHP-91', '200', null],
        ['tiktok', '90003', 'CIPHER-TOKO', 'TOKOPEDIA'],
    ] as [$channel, $ref, $shop, $platform]) {
        MarketplaceChannelOrder::query()->create([
            'channel' => $channel,
            'order_ref' => $ref,
            'shop_ref' => $shop,
            'commerce_platform' => $platform,
            'order_status' => $channel === 'shopee' ? 'READY_TO_SHIP' : 'AWAITING_COLLECTION',
            'last_event_at' => now(),
            'first_received_at' => now(),
        ]);
        $rows[] = ['channel' => $channel, 'order_ref' => $ref, 'shop_ref' => $shop];
    }

    return $rows;
}

it('minta then unduh works for shopee, tiktok shop and tokopedia orders from several shops', function (string $tokopediaChannel) {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    Http::fake();
    fakeMintaMarketplaces();
    $user = unduhUser();
    $rows = mixedMarketplaceRows();
    $rows[0]['channel'] = $rows[4]['channel'] = $tokopediaChannel;

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents.request'), ['rows' => $rows])
        ->assertRedirect()->assertSessionHas('success')->assertSessionMissing('error');
    expect(MarketplaceChannelOrder::query()->whereNotNull('awb_stored_path')->count())->toBe(5);

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), ['rows' => $rows]);

    $response->assertOk()->assertHeader('content-type', 'application/zip');
    expect(unduhPageTexts(unduhResponsePdfBinary($response)))
        ->toBe(['LABEL-90001', 'LABEL-SHP-90', 'LABEL-90002', 'LABEL-SHP-91', 'LABEL-90003']);
})->with(['tiktok', 'tokopedia']);

it('minta names the orders whose label could not be stored', function () {
    Storage::fake(OmnichannelAwbPdfStorage::DISK);
    Http::fake();
    fakeMintaMarketplaces(['90003']);

    $this->actingAs(unduhUser())
        ->post(route('omnichannel.orders.shipping-documents.request'), ['rows' => mixedMarketplaceRows()])
        ->assertRedirect()->assertSessionHas('success')->assertSessionHas('error');

    expect(session('error'))->toContain('90003')->not->toContain('90001')
        ->and(session('success'))->toContain('2 order Shopee')->toContain('2 order TikTok/Tokopedia');
});
