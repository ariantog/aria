<?php

use App\Models\Jubelioorder;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceChannelOrderAwbPrint;
use App\Models\Omnichannel;
use App\Models\Setting;
use App\Models\User;
use App\Services\PermissionGenerator;
use App\Services\Marketplace\OmnichannelAwbPdfStorage;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\Support\ShopeeAwbPortraitPdf;
use Illuminate\Support\Facades\Http;
use setasign\Fpdi\PdfParser\StreamReader;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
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

function bulkAwbPdfPageCount(string $pdfBinary): int
{
    $reader = new ShopeeAwbPortraitPdf;

    return (int) $reader->setSourceFile(StreamReader::createByString($pdfBinary));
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
            '%PDF-1.4 fake-awb-binary',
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
            '%PDF-1.4 fake-awb-binary',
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
            '%PDF-1.4 fake-awb-binary',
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
            '%PDF-1.4 fake-awb-binary',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]));
}

function awbMarkDocumentReady(string $orderSn): void
{
    MarketplaceChannelOrder::query()
        ->where('channel', 'shopee')
        ->where('order_ref', $orderSn)
        ->update(['awb_document_ready_at' => now()]);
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
            '%PDF-1.4 ready-to-ship-existing',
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

it('rejects prepared download when shopee document status is failed', function () {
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

    Http::fake([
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
                        'status' => 'FAILED',
                        'fail_error' => 'logistics.shipping_document_should_print_first',
                    ],
                ],
            ],
        ]),
        'partner.shopeemobile.com/api/v2/logistics/create_shipping_document*' => Http::response([
            'error' => 'must_not_call',
        ], 500),
    ]);

    awbMarkDocumentReady($orderSn);

    $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSn, 'shop_ref' => '100'],
        ],
    ])
        ->assertRedirect()
        ->assertSessionHas('error');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/api/v2/logistics/create_shipping_document'));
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
            ]),
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => Http::response(
            '%PDF-1.4 batch-invalid-fallback',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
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
            '%PDF-1.4 probe-should-print-first',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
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

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    expect($response->streamedContent())->toStartWith('%PDF');
    expect($response->headers->get('content-disposition'))->toContain('.pdf');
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

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    $pdf = $response->streamedContent();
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
    }

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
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
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => function ($request) {
            $list = $request->data()['order_list'] ?? [];
            if (count($list) > 1) {
                return Http::response([
                    'error' => 'logistics.error',
                    'message' => 'Packages can not download together.',
                ], 200, ['Content-Type' => 'application/json']);
            }
            $sn = trim((string) ($list[0]['order_sn'] ?? 'single'));

            return Http::response(
                bulkAwbTestPdf('AWB-'.$sn),
                200,
                ['Content-Type' => 'application/pdf'],
            );
        },
    ]);

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSns[0], 'shop_ref' => '100'],
            ['channel' => 'shopee', 'order_ref' => $orderSns[1], 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    expect($response->streamedContent())->toContain('%PDF');

    foreach ($orderSns as $orderSn) {
        $channelOrder = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->first();
        expect($channelOrder)->not->toBeNull()
            ->and($channelOrder->awb_printed_at)->not->toBeNull();
    }

    $downloadRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/download_shipping_document'),
    );
    expect($downloadRequests->count())->toBeGreaterThan(1);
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
    }

    $orderSns = array_column($orders, 'order_ref');

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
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
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => function ($request) {
            $list = $request->data()['order_list'] ?? [];
            if (count($list) > 1) {
                return Http::response([
                    'error' => 'logistics.error',
                    'message' => 'Packages can not download together.',
                ], 200, ['Content-Type' => 'application/json']);
            }
            $sn = trim((string) ($list[0]['order_sn'] ?? 'single'));

            return Http::response(
                bulkAwbTestPdf('AWB-'.$sn),
                200,
                ['Content-Type' => 'application/pdf'],
            );
        },
    ]);

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => [
            ['channel' => 'shopee', 'order_ref' => $orderSns[0], 'shop_ref' => '100'],
            ['channel' => 'shopee', 'order_ref' => $orderSns[1], 'shop_ref' => '100'],
        ],
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    $pdf = $response->streamedContent();
    expect($pdf)->toStartWith('%PDF');
    expect(str_contains($pdf, '/Count 2'))->toBeTrue();

    $downloadRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/download_shipping_document'),
    );
    expect($downloadRequests->count())->toBeGreaterThanOrEqual(2);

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

    fakeShopeeAwbHttpForOrder($goodOrder);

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

it('bulk unduh re-fetches per order when same-courier stored awbs are duplicated single-page copies', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')
        || ! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('awb_stored_path and shipping_agent columns required');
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

    $storage = app(OmnichannelAwbPdfStorage::class);
    $wrongDuplicate = bulkAwbTestPdf('AWB-2612297F3VVW96');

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
        $storage->store('shopee', $orderSn, $wrongDuplicate);
    }

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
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
        'partner.shopeemobile.com/api/v2/logistics/download_shipping_document*' => function ($request) {
            $list = $request->data()['order_list'] ?? [];
            $sn = trim((string) ($list[0]['order_sn'] ?? ''));

            return Http::response(
                bulkAwbTestPdf('AWB-'.$sn),
                200,
                ['Content-Type' => 'application/pdf'],
            );
        },
    ]);

    $rows = array_map(
        fn (string $sn) => ['channel' => 'shopee', 'order_ref' => $sn, 'shop_ref' => '100'],
        $orderSns,
    );

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => $rows,
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    $pdf = $response->streamedContent();
    expect($pdf)->toStartWith('%PDF')
        ->and(str_contains($pdf, '/Count 4'))->toBeTrue();

    $wrongFingerprint = md5($wrongDuplicate);
    $storedHashes = [];
    foreach ($orderSns as $orderSn) {
        $path = (string) MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->value('awb_stored_path');
        $binary = Storage::disk('local')->get($path);
        $fingerprint = md5($binary);
        expect($fingerprint)->not->toBe($wrongFingerprint);
        $storedHashes[] = $fingerprint;
    }
    expect(count(array_unique($storedHashes)))->toBe(4);

    $downloadRequests = collect(Http::recorded())->filter(
        fn ($pair) => str_contains($pair[0]->url(), '/api/v2/logistics/download_shipping_document'),
    );
    expect($downloadRequests->count())->toBeGreaterThanOrEqual(4);
});

it('bulk unduh merges eight same-courier spx instant orders into one multi-page pdf', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')
        || ! Schema::hasColumn('marketplace_channel_orders', 'shipping_agent')) {
        $this->markTestSkipped('awb_stored_path and shipping_agent columns required');
    }

    Storage::fake(OmnichannelAwbPdfStorage::DISK);

    $user = User::factory()->create(['id' => 66]);
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSns = [
        'SPX8-ORDER-001',
        'SPX8-ORDER-002',
        'SPX8-ORDER-003',
        'SPX8-ORDER-004',
        'SPX8-ORDER-005',
        'SPX8-ORDER-006',
        'SPX8-ORDER-007',
        'SPX8-ORDER-008',
    ];

    $storage = app(OmnichannelAwbPdfStorage::class);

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
        $storage->store('shopee', $orderSn, bulkAwbTestPdf('AWB-'.$orderSn));
    }

    Http::fake();

    $rows = array_map(
        fn (string $sn) => ['channel' => 'shopee', 'order_ref' => $sn, 'shop_ref' => '100'],
        $orderSns,
    );

    $response = $this->actingAs($user)->post(route('omnichannel.orders.shipping-documents'), [
        'rows' => $rows,
    ]);

    $response->assertOk()->assertHeader('content-type', 'application/pdf');
    expect($response->headers->get('content-type'))->not->toContain('zip');

    $pdf = $response->streamedContent();
    expect($pdf)->toStartWith('%PDF')
        ->and(bulkAwbPdfPageCount($pdf))->toBeGreaterThanOrEqual(8);

    Http::assertNothingSent();
});
