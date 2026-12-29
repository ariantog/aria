<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Marketplace\OmnichannelOrderDataExport;
use App\Services\PermissionGenerator;
use App\Support\OmnichannelChannelOrderDetailUrl;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();
});

it('denies monthly report without orders permission', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.monthly-report.index'))
        ->assertForbidden();
});

it('renders monthly report for current month by default', function () {
    $this->admin->givePermissionTo('omnichannel-orders');
    $monthStart = now()->startOfMonth()->toDateString();
    $monthEnd = now()->endOfMonth()->toDateString();

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index'))
        ->assertOk()
        ->assertSee('Monthly order report')
        ->assertSee('data-testid="omnichannel-monthly-report-page"', false)
        ->assertSee('value="'.$monthStart.'"', false)
        ->assertSee('value="'.$monthEnd.'"', false);
});

it('filters monthly report by date range and shows a linked line row', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $item = Item::factory()->create([
        'code' => 'GLOVE-01-LAVENDER-S',
        'shopee_item_id' => 8001,
        'shopee_model_id' => 8002,
    ]);

    $orderRef = '261201MONTHLY1';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '9101',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'J&T Express',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => '2026-12-05 14:30:00',
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9101,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'GLOVE-01-LAVENDER-S',
                    'qty' => 2,
                    'amount' => 218000,
                    'shopee_item_id' => 8001,
                    'shopee_model_id' => 8002,
                ],
            ],
            'line_count' => 1,
            'total_amount' => 218000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'total_amount' => 218000,
                        'buyer_username' => 'Buyer Monthly',
                        'recipient_address' => [
                            'name' => 'Buyer Monthly',
                            'phone' => '08111111111',
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $detailUrl = OmnichannelChannelOrderDetailUrl::pageUrl('shopee', $orderRef);
    expect($detailUrl)->not->toBeNull();

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]))
        ->assertOk()
        ->assertSee($orderRef)
        ->assertSee('GLOVE-01-LAVENDER-S')
        ->assertSee('J&T Express')
        ->assertSee('SHOPEE')
        ->assertSee('data-href="'.e($detailUrl).'"', false)
        ->assertSee('href="'.e($detailUrl).'"', false)
        ->assertDontSee('No linked line rows for this month and filter.');

    expect($item->code)->toBe('GLOVE-01-LAVENDER-S');
});

it('shows full kurir from shopee shadow when stored shipping_agent is normalized instant', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    Item::factory()->create([
        'code' => 'GLOVE-02-BLUE-M',
        'shopee_item_id' => 7101,
        'shopee_model_id' => 7102,
    ]);

    $orderRef = '261209MONTHLY02';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '9002',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'Instant',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => '2026-11-25 11:00:00',
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9002,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'GLOVE-02-BLUE-M',
                    'qty' => 1,
                    'amount' => 99000,
                    'shopee_item_id' => 7101,
                    'shopee_model_id' => 7102,
                ],
            ],
            'line_count' => 1,
            'total_amount' => 99000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'SPX Instant',
                        'total_amount' => 99000,
                        'item_list' => [
                            [
                                'model_sku' => 'GLOVE-02-BLUE-M',
                                'model_quantity_purchased' => 1,
                                'model_discounted_price' => 99000,
                                'item_id' => 7101,
                                'model_id' => 7102,
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', [
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
        ]))
        ->assertOk()
        ->assertSee($orderRef)
        ->assertSee('SPX Instant');

    $csv = $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.download', [
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
        ]))
        ->assertOk()
        ->streamedContent();

    $lines = preg_split("/\r\n|\n|\r/", trim($csv));
    $dataRow = null;
    foreach ($lines as $line) {
        if ($line === '' || str_starts_with($line, 'Tanggal,')) {
            continue;
        }
        $parsed = str_getcsv($line);
        if (($parsed[2] ?? '') === $orderRef) {
            $dataRow = $parsed;
            break;
        }
    }

    expect($dataRow)->not->toBeNull()
        ->and($dataRow[6])->toBe('SPX Instant');
});

it('downloads csv scoped to the selected warehouse filter', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouseA = Addrbook::factory()->warehouse()->create(['name' => 'Monthly Gudang A']);
    $warehouseB = Addrbook::factory()->warehouse()->create(['name' => 'Monthly Gudang B']);

    Shopeesync::factory()->create([
        'warehouse_id' => $warehouseA->id,
        'shop_id' => 89031,
    ]);
    Shopeesync::factory()->create([
        'warehouse_id' => $warehouseB->id,
        'shop_id' => 89032,
    ]);

    Item::factory()->create([
        'code' => 'MONTHLY-WH-SKU-A',
        'shopee_item_id' => 8601,
        'shopee_model_id' => 8602,
    ]);

    $refA = '261205MONTHWHA';
    $refB = '261205MONTHWHB';
    $orderedAt = '2026-12-05 12:00:00';

    foreach ([
        ['ref' => $refA, 'warehouse_id' => $warehouseA->id, 'shop_ref' => '89031', 'sku' => 'MONTHLY-WH-SKU-A'],
        ['ref' => $refB, 'warehouse_id' => $warehouseB->id, 'shop_ref' => '89032', 'sku' => 'MONTHLY-WH-SKU-B'],
    ] as $spec) {
        createMarketplaceChannelOrder([
            'channel' => 'shopee',
            'order_ref' => $spec['ref'],
            'shop_ref' => $spec['shop_ref'],
            'order_status' => 'PROCESSED',
            'aria_warehouse_id' => $spec['warehouse_id'],
            'last_event_at' => $orderedAt,
            'first_received_at' => $orderedAt,
            'marketplace_ordered_at' => $orderedAt,
        ]);

        MarketplaceOrderShadow::query()->create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $spec['ref'],
            'shop_id' => (int) $spec['shop_ref'],
            'channel_status' => 'PROCESSED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => $spec['sku'],
                        'qty' => 1,
                        'amount' => 99000,
                        'shopee_item_id' => $spec['sku'] === 'MONTHLY-WH-SKU-A' ? 8601 : 8603,
                        'shopee_model_id' => $spec['sku'] === 'MONTHLY-WH-SKU-A' ? 8602 : 8604,
                    ],
                ],
                'line_count' => 1,
                'total_amount' => 99000,
            ],
            'channel_payload' => [
                'response' => [
                    'order_list' => [
                        [
                            'order_sn' => $spec['ref'],
                            'order_status' => 'PROCESSED',
                            'total_amount' => 99000,
                            'item_list' => [
                                [
                                    'model_sku' => $spec['sku'],
                                    'model_quantity_purchased' => 1,
                                    'model_discounted_price' => 99000,
                                    'item_id' => $spec['sku'] === 'MONTHLY-WH-SKU-A' ? 8601 : 8603,
                                    'model_id' => $spec['sku'] === 'MONTHLY-WH-SKU-A' ? 8602 : 8604,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'last_event_at' => $orderedAt,
        ]);
    }

    $csv = $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.download', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'warehouse_id' => $warehouseA->id,
        ]))
        ->assertOk()
        ->streamedContent();

    $refs = [];
    foreach (preg_split("/\r\n|\n|\r/", trim($csv)) as $line) {
        if ($line === '' || str_starts_with($line, 'Tanggal,')) {
            continue;
        }
        $parsed = str_getcsv($line);
        if (filled($parsed[2] ?? null)) {
            $refs[] = (string) $parsed[2];
        }
    }

    expect($refs)->toBe([$refA])
        ->and($refs)->not->toContain($refB);
});

it('downloads csv with report headers for the selected date range', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.download', [
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
        ]));

    $response->assertOk();
    $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $lines = preg_split("/\r\n|\n|\r/", trim($response->streamedContent()));
    expect(str_getcsv($lines[0]))->toBe(OmnichannelOrderDataExport::REPORT_CSV_HEADERS);
});

it('filters monthly report to gudang pindah orders and shows relocation column', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $wtc = Addrbook::factory()->warehouse()->create(['name' => 'WTC - Online']);
    $citos = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $item = Item::factory()->create([
        'code' => 'FABRICBAND-04-WHITEMARBLE-LIGHT',
        'shopee_item_id' => 91001,
        'shopee_model_id' => 91002,
    ]);

    $movedRef = '261205RELOCMOVED';
    $plainRef = '261205RELOCPLAIN';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $movedRef,
        'shop_ref' => '9201',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $citos->id,
        'warehouse_relocation_log' => [
            [
                'at' => '2026-12-05T10:00:00+07:00',
                'prev_aria_warehouse_id' => $wtc->id,
                'prev_platform_location_id' => 'ID00UUL4Z',
                'aria_warehouse_id' => $citos->id,
                'platform_location_id' => 'ID00XPBYZ',
            ],
        ],
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => '2026-12-05 12:00:00',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $plainRef,
        'shop_ref' => '9202',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $citos->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => '2026-12-05 13:00:00',
    ]);

    foreach ([$movedRef, $plainRef] as $ref) {
        MarketplaceOrderShadow::query()->create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $ref,
            'shop_id' => 9201,
            'channel_status' => 'PROCESSED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => $item->code,
                        'qty' => 1,
                        'amount' => 100000,
                        'shopee_item_id' => 91001,
                        'shopee_model_id' => 91002,
                    ],
                ],
                'line_count' => 1,
                'total_amount' => 100000,
            ],
            'channel_payload' => [],
        ]);
    }

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'gudang_pindah' => '1',
        ]))
        ->assertOk()
        ->assertSee($movedRef)
        ->assertDontSee($plainRef)
        ->assertSee('data-testid="omnichannel-monthly-report-gudang-pindah-ya"', false)
        ->assertSee('WTC - Online → CITOS - Online');

    $csv = $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.download', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'gudang_pindah' => '1',
        ]))
        ->assertOk()
        ->streamedContent();

    $lines = preg_split("/\r\n|\n|\r/", trim($csv));
    expect(count($lines))->toBeGreaterThanOrEqual(2);
    $dataRow = str_getcsv($lines[1]);
    expect($dataRow[2])->toBe($movedRef)
        ->and($dataRow[count($dataRow) - 2])->toBe('Ya')
        ->and($dataRow[count($dataRow) - 1])->toContain('WTC - Online')
        ->and($dataRow[count($dataRow) - 1])->toContain('CITOS - Online');
});

it('filters monthly report by partial order ref', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $item = Item::factory()->create([
        'code' => 'MOR-REF-SKU-S',
        'shopee_item_id' => 8201,
        'shopee_model_id' => 8202,
    ]);

    $orderRef = '261210REFPART01';
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '9301',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'marketplace_ordered_at' => '2025-01-15 10:00:00',
        'first_received_at' => now(),
        'last_event_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9301,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => $item->code,
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 8201,
                    'shopee_model_id' => 8202,
                ],
            ],
            'line_count' => 1,
            'total_amount' => 50000,
        ],
        'channel_payload' => [],
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', [
            'order_ref' => 'REFPART',
        ]))
        ->assertOk()
        ->assertSee($orderRef)
        ->assertDontSee('No linked line rows for this date range and filter.');
});

it('filters monthly report by ops status token', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $sku = 'MOR-STATUS-SKU-S';
    Item::factory()->create([
        'code' => $sku,
        'shopee_item_id' => 8301,
        'shopee_model_id' => 8302,
    ]);

    $completedRef = '261210STATUSDONE';
    $unprocessedRef = '261210STATUSOPEN';

    foreach ([
        ['ref' => $completedRef, 'order_status' => 'COMPLETED'],
        ['ref' => $unprocessedRef, 'order_status' => 'PROCESSED'],
    ] as $spec) {
        createMarketplaceChannelOrder([
            'channel' => 'shopee',
            'order_ref' => $spec['ref'],
            'shop_ref' => '9401',
            'order_status' => $spec['order_status'],
            'aria_warehouse_id' => $warehouse->id,
            'marketplace_ordered_at' => '2026-12-10 12:00:00',
            'first_received_at' => now(),
            'last_event_at' => now(),
        ]);

        MarketplaceOrderShadow::query()->create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $spec['ref'],
            'shop_id' => 9401,
            'channel_status' => 'PROCESSED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => $sku,
                        'qty' => 1,
                        'amount' => 10000,
                        'shopee_item_id' => 8301,
                        'shopee_model_id' => 8302,
                    ],
                ],
                'line_count' => 1,
                'total_amount' => 10000,
            ],
            'channel_payload' => [],
        ]);
    }

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'status' => ['completed'],
        ]))
        ->assertOk()
        ->assertSee($completedRef)
        ->assertDontSee($unprocessedRef);
});

it('filters monthly report lines by item sku on screen and csv', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $skuA = 'MOR-MULTI-SKU-A-S';
    $skuB = 'MOR-MULTI-SKU-B-M';
    Item::factory()->create([
        'code' => $skuA,
        'shopee_item_id' => 8401,
        'shopee_model_id' => 8402,
    ]);
    Item::factory()->create([
        'code' => $skuB,
        'shopee_item_id' => 8403,
        'shopee_model_id' => 8404,
    ]);

    $orderRef = '261210MULTISKU1';
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '9501',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'marketplace_ordered_at' => '2026-12-08 09:00:00',
        'first_received_at' => now(),
        'last_event_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9501,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => $skuA,
                    'qty' => 1,
                    'amount' => 60000,
                    'shopee_item_id' => 8401,
                    'shopee_model_id' => 8402,
                ],
                [
                    'sku' => $skuB,
                    'qty' => 2,
                    'amount' => 80000,
                    'shopee_item_id' => 8403,
                    'shopee_model_id' => 8404,
                ],
            ],
            'line_count' => 2,
            'total_amount' => 140000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'total_amount' => 140000,
                        'item_list' => [
                            [
                                'model_sku' => $skuA,
                                'model_quantity_purchased' => 1,
                                'model_discounted_price' => 60000,
                                'item_id' => 8401,
                                'model_id' => 8402,
                            ],
                            [
                                'model_sku' => $skuB,
                                'model_quantity_purchased' => 2,
                                'model_discounted_price' => 40000,
                                'item_id' => 8403,
                                'model_id' => 8404,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'item_sku' => 'multi-sku-a',
        ]))
        ->assertOk()
        ->assertSee($skuA)
        ->assertDontSee($skuB);

    $csv = $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.download', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'item_sku' => $skuA,
        ]))
        ->assertOk()
        ->streamedContent();

    $skus = [];
    foreach (preg_split("/\r\n|\n|\r/", trim($csv)) as $line) {
        if ($line === '' || str_starts_with($line, 'Tanggal,')) {
            continue;
        }
        $parsed = str_getcsv($line);
        if (filled($parsed[3] ?? null)) {
            $skus[] = (string) $parsed[3];
        }
    }

    expect($skus)->toBe([$skuA]);
});

it('excludes orders outside the selected date range', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $sku = 'MOR-DATERANGE-SKU';
    Item::factory()->create([
        'code' => $sku,
        'shopee_item_id' => 8501,
        'shopee_model_id' => 8502,
    ]);

    $inRangeRef = '261201DATERANGEIN';
    $outRangeRef = '261201DATERANGEOUT';

    foreach ([
        ['ref' => $inRangeRef, 'ordered_at' => '2026-12-15 12:00:00'],
        ['ref' => $outRangeRef, 'ordered_at' => '2026-11-15 12:00:00'],
    ] as $spec) {
        createMarketplaceChannelOrder([
            'channel' => 'shopee',
            'order_ref' => $spec['ref'],
            'shop_ref' => '9601',
            'order_status' => 'PROCESSED',
            'aria_warehouse_id' => $warehouse->id,
            'marketplace_ordered_at' => $spec['ordered_at'],
            'first_received_at' => now(),
            'last_event_at' => now(),
        ]);

        MarketplaceOrderShadow::query()->create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $spec['ref'],
            'shop_id' => 9601,
            'channel_status' => 'PROCESSED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => $sku,
                        'qty' => 1,
                        'amount' => 10000,
                        'shopee_item_id' => 8501,
                        'shopee_model_id' => 8502,
                    ],
                ],
                'line_count' => 1,
                'total_amount' => 10000,
            ],
            'channel_payload' => [],
        ]);
    }

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]))
        ->assertOk()
        ->assertSee($inRangeRef)
        ->assertDontSee($outRangeRef);
});

it('shows order invoice total once on the first line row for multi sku orders', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $skuA = 'MOR-INV-TOTAL-A-S';
    $skuB = 'MOR-INV-TOTAL-B-M';
    Item::factory()->create([
        'code' => $skuA,
        'shopee_item_id' => 8701,
        'shopee_model_id' => 8702,
    ]);
    Item::factory()->create([
        'code' => $skuB,
        'shopee_item_id' => 8703,
        'shopee_model_id' => 8704,
    ]);

    $orderRef = '261211INVTOTAL1';
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '9701',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'marketplace_ordered_at' => '2026-12-11 10:00:00',
        'first_received_at' => now(),
        'last_event_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9701,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => $skuA,
                    'qty' => 1,
                    'amount' => 60000,
                    'shopee_item_id' => 8701,
                    'shopee_model_id' => 8702,
                ],
                [
                    'sku' => $skuB,
                    'qty' => 2,
                    'amount' => 80000,
                    'shopee_item_id' => 8703,
                    'shopee_model_id' => 8704,
                ],
            ],
            'line_count' => 2,
            'total_amount' => 140000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'total_amount' => 140000,
                        'item_list' => [
                            [
                                'model_sku' => $skuA,
                                'model_quantity_purchased' => 1,
                                'model_discounted_price' => 60000,
                                'item_id' => 8701,
                                'model_id' => 8702,
                            ],
                            [
                                'model_sku' => $skuB,
                                'model_quantity_purchased' => 2,
                                'model_discounted_price' => 40000,
                                'item_id' => 8703,
                                'model_id' => 8704,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $channelOrder = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    expect($channelOrder)->not->toBeNull();

    $displayRows = app(OmnichannelOrderDataExport::class)->displayRowsForOrders([$channelOrder], $this->admin);
    expect($displayRows)->toHaveCount(2)
        ->and($displayRows[0]['sku'])->toBe($skuA)
        ->and($displayRows[0]['invoice_final_paid'])->toEqual(140000.0)
        ->and($displayRows[1]['sku'])->toBe($skuB)
        ->and($displayRows[1]['invoice_final_paid'])->toBeNull();

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]))
        ->assertOk()
        ->assertSee('Total invoice (setelah diskon)', false);

    $csv = $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.download', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
        ]))
        ->assertOk()
        ->streamedContent();

    $header = null;
    $rowsForOrder = [];
    foreach (preg_split("/\r\n|\n|\r/", trim($csv)) as $line) {
        if ($line === '') {
            continue;
        }
        if ($header === null) {
            $header = str_getcsv($line);

            continue;
        }
        $parsed = str_getcsv($line);
        if (($parsed[2] ?? '') === $orderRef) {
            $rowsForOrder[] = $parsed;
        }
    }

    expect($header)->toContain('Total invoice (setelah diskon)')
        ->and($rowsForOrder)->toHaveCount(2)
        ->and($rowsForOrder[0][10])->toBe('140000')
        ->and($rowsForOrder[1][10])->toBe('');
});

it('uses posted native sell transaction total as invoice final paid on monthly report', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $customer = Addrbook::factory()->customer()->create();
    $sku = 'MOR-INV-TXN-SKU-S';
    Item::factory()->create([
        'code' => $sku,
        'shopee_item_id' => 8801,
        'shopee_model_id' => 8802,
    ]);

    $orderRef = '261211INVPOST1';
    $sellInvoice = 'SP-'.$orderRef;
    $txn = Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => $sellInvoice,
        'total' => -128000,
        'submit_type' => Transaction::SUBMIT_TYPE_MARKETPLACE,
        'sender_id' => $warehouse->id,
        'receiver_id' => $customer->id,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '9801',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'posted_transaction_id' => $txn->id,
        'marketplace_ordered_at' => '2026-12-11 11:00:00',
        'first_received_at' => now(),
        'last_event_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9801,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => $sku,
                    'qty' => 1,
                    'amount' => 140000,
                    'shopee_item_id' => 8801,
                    'shopee_model_id' => 8802,
                ],
            ],
            'line_count' => 1,
            'total_amount' => 140000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'total_amount' => 140000,
                        'item_list' => [
                            [
                                'model_sku' => $sku,
                                'model_quantity_purchased' => 1,
                                'model_discounted_price' => 140000,
                                'item_id' => 8801,
                                'model_id' => 8802,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $channelOrder = MarketplaceChannelOrder::query()->where('order_ref', $orderRef)->first();
    $displayRows = app(OmnichannelOrderDataExport::class)->displayRowsForOrders([$channelOrder], $this->admin);

    expect($displayRows)->toHaveCount(1)
        ->and($displayRows[0]['invoice_final_paid'])->toEqual(128000.0);
});