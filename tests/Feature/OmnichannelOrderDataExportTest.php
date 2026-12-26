<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Shopeesync;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\OmnichannelOrderDataExport;
use App\Services\Marketplace\OmnichannelReceivedTimes;
use App\Services\PermissionGenerator;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();
});

it('denies order data export without orders permission', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-25',
        ]))
        ->assertForbidden();
});

it('exports xlsx with cts headers and a linked shopee line row', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $item = Item::factory()->create([
        'code' => 'GLOVE-01-LAVENDER-S',
        'shopee_item_id' => 7001,
        'shopee_model_id' => 7002,
    ]);

    $orderRef = '261209EXPORT01';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'Instant',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subHour(),
        'marketplace_ordered_at' => '2026-11-25 10:15:00',
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'GLOVE-01-LAVENDER-S',
                    'qty' => 1,
                    'amount' => 109000,
                    'shopee_item_id' => 7001,
                    'shopee_model_id' => 7002,
                ],
            ],
            'line_count' => 1,
            'total_amount' => 109000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'SPX Standard',
                        'total_amount' => 109000,
                        'buyer_username' => 'Test Buyer',
                        'recipient_address' => [
                            'name' => 'Test Buyer',
                            'phone' => '08123456789',
                        ],
                        'item_list' => [
                            [
                                'model_sku' => 'GLOVE-01-LAVENDER-S',
                                'model_quantity_purchased' => 1,
                                'model_original_price' => 129000,
                                'model_discounted_price' => 109000,
                                'item_id' => 7001,
                                'model_id' => 7002,
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-25',
            'channel' => 'shopee',
            'ops_bucket' => 'all',
        ]));

    $response->assertOk();
    $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

    $tmp = tempnam(sys_get_temp_dir(), 'cts-export-').'.xlsx';
    file_put_contents($tmp, $response->streamedContent());
    $sheet = IOFactory::load($tmp)->getSheetByName('Data1');
    unlink($tmp);

    expect($sheet)->not->toBeNull();

    $headers = [];
    foreach (range('A', 'V') as $col) {
        $headers[] = (string) $sheet->getCell($col.'1')->getValue();
    }

    expect($headers)->toBe(OmnichannelOrderDataExport::HEADERS);

    expect((string) $sheet->getCell('B2')->getValue())->toBe('SP-'.$orderRef)
        ->and((string) $sheet->getCell('C2')->getValue())->toBe($orderRef)
        ->and((string) $sheet->getCell('D2')->getValue())->toBe('GLOVE-01-LAVENDER-S')
        ->and((string) $sheet->getCell('E2')->getValue())->toBe('SHOPEE')
        ->and((string) $sheet->getCell('J2')->getValue())->toBe('SPX Standard')
        ->and((string) $sheet->getCell('K2')->getValue())->toBe('PROCESSING')
        ->and((int) $sheet->getCell('L2')->getValue())->toBe(1)
        ->and((float) $sheet->getCell('V2')->getValue())->toBe(109000.0);
});

it('exports full kurir label from shopee shadow when stored shipping_agent is normalized instant', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $item = Item::factory()->create([
        'code' => 'GLOVE-02-BLUE-M',
        'shopee_item_id' => 7101,
        'shopee_model_id' => 7102,
    ]);

    $orderRef = '261209EXPORT02';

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

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-25',
            'channel' => 'shopee',
            'ops_bucket' => 'all',
        ]));

    $response->assertOk();

    $tmp = tempnam(sys_get_temp_dir(), 'cts-export-kurir-').'.xlsx';
    file_put_contents($tmp, $response->streamedContent());
    $sheet = IOFactory::load($tmp)->getSheetByName('Data1');
    unlink($tmp);

    expect($sheet)->not->toBeNull();

    $kurirCell = null;
    for ($row = 2; $row <= (int) $sheet->getHighestRow(); $row++) {
        if ((string) $sheet->getCell('C'.$row)->getValue() === $orderRef) {
            $kurirCell = (string) $sheet->getCell('J'.$row)->getValue();
            break;
        }
    }

    expect($kurirCell)->toBe('SPX Instant');
});

it('renders export data page for orders users', function () {
    $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.index'))
        ->assertOk()
        ->assertSee('Export order data', false);
});

it('disables column autosize above the export row threshold', function () {
    expect(OmnichannelOrderDataExport::shouldAutoSizeColumnDimensions(500))->toBeTrue()
        ->and(OmnichannelOrderDataExport::shouldAutoSizeColumnDimensions(501))->toBeFalse();
});

/**
 * @param  array{
 *     order_ref: string,
 *     marketplace_ordered_at: string,
 *     item: Item,
 *     shopee_item_id: int,
 *     shopee_model_id: int,
 * }  $spec
 */
function seedShopeeExportOrder(array $spec): void
{
    $warehouseId = $spec['warehouse_id'] ?? Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online'])->id;

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $spec['order_ref'],
        'shop_ref' => '9001',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'SPX Standard',
        'aria_warehouse_id' => $warehouseId,
        'last_event_at' => $spec['marketplace_ordered_at'],
        'first_received_at' => $spec['marketplace_ordered_at'],
        'marketplace_ordered_at' => $spec['marketplace_ordered_at'],
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $spec['order_ref'],
        'shop_id' => 9001,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => $spec['item']->code,
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => $spec['shopee_item_id'],
                    'shopee_model_id' => $spec['shopee_model_id'],
                ],
            ],
            'line_count' => 1,
            'total_amount' => 50000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $spec['order_ref'],
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'SPX Standard',
                        'total_amount' => 50000,
                        'item_list' => [
                            [
                                'model_sku' => $spec['item']->code,
                                'model_quantity_purchased' => 1,
                                'model_discounted_price' => 50000,
                                'item_id' => $spec['shopee_item_id'],
                                'model_id' => $spec['shopee_model_id'],
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => $spec['marketplace_ordered_at'],
    ]);
}

it('exports shopee lines for every day in an inclusive date range', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $item = Item::factory()->create([
        'code' => 'RANGE-SKU-01',
        'shopee_item_id' => 8201,
        'shopee_model_id' => 8202,
    ]);

    $refs = [
        '261120RANGE01' => '2026-11-20 09:00:00',
        '261122RANGE02' => '2026-11-22 09:00:00',
        '261124RANGE03' => '2026-11-24 09:00:00',
    ];

    foreach ($refs as $orderRef => $orderedAt) {
        seedShopeeExportOrder([
            'order_ref' => $orderRef,
            'marketplace_ordered_at' => $orderedAt,
            'item' => $item,
            'shopee_item_id' => 8201,
            'shopee_model_id' => 8202,
            'warehouse_id' => $warehouse->id,
        ]);
    }

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-24',
            'channel' => 'shopee',
            'ops_bucket' => 'all',
        ]));

    $response->assertOk();

    $tmp = tempnam(sys_get_temp_dir(), 'cts-export-range-').'.xlsx';
    file_put_contents($tmp, $response->streamedContent());
    $sheet = IOFactory::load($tmp)->getSheetByName('Data1');
    unlink($tmp);

    $exportedRefs = [];
    for ($row = 2; $row <= (int) $sheet->getHighestRow(); $row++) {
        $ref = (string) $sheet->getCell('C'.$row)->getValue();
        if ($ref !== '') {
            $exportedRefs[$ref] = true;
        }
    }

    expect(array_keys($exportedRefs))->toEqualCanonicalizing(array_keys($refs));
});

it('sorts export rows by tanggal descending like mor sample files', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);

    $olderRef = '261120SORT-OLD';
    $newerRef = '261124SORT-NEW';

    foreach ([
        ['ref' => $olderRef, 'at' => '2026-11-20 10:00:00'],
        ['ref' => $newerRef, 'at' => '2026-11-24 18:00:00'],
    ] as $spec) {
        createMarketplaceChannelOrder([
            'channel' => 'shopee',
            'order_ref' => $spec['ref'],
            'shop_ref' => '9010',
            'order_status' => 'PROCESSED',
            'shipping_agent' => 'SPX',
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => $spec['at'],
            'first_received_at' => $spec['at'],
            'marketplace_ordered_at' => $spec['at'],
        ]);

        MarketplaceOrderShadow::query()->create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $spec['ref'],
            'shop_id' => 9010,
            'channel_status' => 'PROCESSED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
            'line_summary' => [
                'lines' => [['sku' => 'SKU-SORT-'.$spec['ref'], 'qty' => 1, 'amount' => 10000]],
                'line_count' => 1,
                'total_amount' => 10000,
            ],
            'channel_payload' => [
                'response' => [
                    'order_list' => [
                        [
                            'order_sn' => $spec['ref'],
                            'order_status' => 'PROCESSED',
                            'total_amount' => 10000,
                            'item_list' => [
                                [
                                    'model_sku' => 'SKU-SORT-'.$spec['ref'],
                                    'model_quantity_purchased' => 1,
                                    'model_discounted_price' => 10000,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'last_event_at' => now(),
        ]);
    }

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-24',
            'channel' => 'shopee',
            'ops_bucket' => 'all',
        ]));

    $response->assertOk();

    $tmp = tempnam(sys_get_temp_dir(), 'cts-export-sort-').'.xlsx';
    file_put_contents($tmp, $response->streamedContent());
    $sheet = IOFactory::load($tmp)->getSheetByName('Data1');
    unlink($tmp);

    $refs = [];
    for ($row = 2; $row <= (int) $sheet->getHighestRow(); $row++) {
        $ref = (string) $sheet->getCell('C'.$row)->getValue();
        if ($ref !== '') {
            $refs[] = $ref;
        }
    }

    expect($refs)->toBe([$newerRef, $olderRef]);
});

it('chunks export queries by id so list sort does not drop older orders', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);

    $ordered = [
        ['ref' => '261120CHUNK01', 'at' => '2026-11-20 10:00:00'],
        ['ref' => '261122CHUNK02', 'at' => '2026-11-22 10:00:00'],
        ['ref' => '261124CHUNK03', 'at' => '2026-11-24 10:00:00'],
    ];
    foreach ($ordered as $row) {
        createMarketplaceChannelOrder([
            'channel' => 'shopee',
            'order_ref' => $row['ref'],
            'shop_ref' => '9010',
            'order_status' => 'PROCESSED',
            'shipping_agent' => 'SPX',
            'aria_warehouse_id' => $warehouse->id,
            'last_event_at' => $row['at'],
            'first_received_at' => $row['at'],
            'marketplace_ordered_at' => $row['at'],
        ]);
    }

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
        'date_from' => '2026-11-20',
        'date_to' => '2026-11-24',
        'channel' => 'shopee',
    ]));

    $expectedIds = $inbox->ordersQuery($filters)->reorder('id')->pluck('id')->all();

    $reorderedQuery = $inbox->ordersQuery($filters);
    $reorderedQuery->getQuery()->limit = null;
    $reorderedQuery->getQuery()->offset = null;
    $reorderedQuery->reorder('id');
    $chunkedIds = [];
    foreach ($reorderedQuery->lazyById(1, 'id') as $order) {
        $chunkedIds[] = $order->id;
    }

    expect($chunkedIds)->toBe($expectedIds);

    $listSortQuery = $inbox->ordersQuery($filters);
    $listSortQuery->getQuery()->limit = null;
    $listSortQuery->getQuery()->offset = null;
    $buggyChunkIds = [];
    foreach ($listSortQuery->lazyById(1, 'id') as $order) {
        $buggyChunkIds[] = $order->id;
    }

    expect($buggyChunkIds)->not->toBe($expectedIds);
});

it('exports tiktok ref column as excel text preserving full 18 digit order id', function () {
    $orderRef = '587133063629734950';
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'Pusat - Online']);
    $item = Item::factory()->create([
        'code' => 'BAG-15-RED-M',
        'tiktok_shop_product_id' => 'prod-exp-tt',
        'tiktok_shop_sku_id' => 'sku-exp-tt',
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'IN_TRANSIT',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => '2026-12-20 17:11:00',
        'marketplace_ordered_at' => '2026-12-19 08:00:00',
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'idempotency_key' => 'tiktok:32327:export:'.$orderRef,
        'event_type' => '1',
        'shop_ref' => '32327',
        'order_ref' => $orderRef,
        'order_status' => 'IN_TRANSIT',
        'signature_ok' => true,
        'payload' => [
            'data' => [
                'line_items' => [
                    [
                        'seller_sku' => 'BAG-15-RED-M',
                        'quantity' => 1,
                        'sale_price' => 125000,
                        'product_id' => 'prod-exp-tt',
                        'sku_id' => 'sku-exp-tt',
                    ],
                ],
            ],
        ],
        'received_at' => '2026-12-20 17:11:00',
    ]);

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-31',
            'channel' => 'tiktok',
            'ops_bucket' => 'all',
        ]));

    $response->assertOk();

    $tmp = tempnam(sys_get_temp_dir(), 'cts-export-tt-').'.xlsx';
    file_put_contents($tmp, $response->streamedContent());
    $sheet = IOFactory::load($tmp)->getSheetByName('Data1');
    unlink($tmp);

    $refCell = $sheet->getCell('C2');
    expect($refCell->getDataType())->toBe(DataType::TYPE_STRING)
        ->and((string) $refCell->getValue())->toBe($orderRef);

    $invoiceCell = $sheet->getCell('B2');
    expect($invoiceCell->getDataType())->toBe(DataType::TYPE_STRING)
        ->and((string) $invoiceCell->getValue())->toBe('TT-'.$orderRef);
});

it('exports rows for mapped shop_ref when aria warehouse id is still unset', function () {
    $warehouseA = Addrbook::factory()->warehouse()->create(['name' => 'Export Gudang A']);
    $warehouseB = Addrbook::factory()->warehouse()->create(['name' => 'Export Gudang B']);

    Shopeesync::factory()->create([
        'warehouse_id' => $warehouseA->id,
        'shop_id' => 88021,
    ]);
    Shopeesync::factory()->create([
        'warehouse_id' => $warehouseB->id,
        'shop_id' => 88022,
    ]);

    Item::factory()->create([
        'code' => 'WH-UNMAPPED-SKU',
        'shopee_item_id' => 8501,
        'shopee_model_id' => 8502,
    ]);

    $ref = '261220WHUNMAP';
    $orderedAt = '2026-11-24 11:00:00';

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $ref,
        'shop_ref' => '88021',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => 0,
        'last_event_at' => $orderedAt,
        'first_received_at' => $orderedAt,
        'marketplace_ordered_at' => $orderedAt,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $ref,
        'shop_id' => 88021,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'WH-UNMAPPED-SKU',
                    'qty' => 1,
                    'amount' => 50000,
                    'shopee_item_id' => 8501,
                    'shopee_model_id' => 8502,
                ],
            ],
            'line_count' => 1,
            'total_amount' => 50000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $ref,
                        'order_status' => 'PROCESSED',
                        'total_amount' => 50000,
                        'item_list' => [
                            [
                                'model_sku' => 'WH-UNMAPPED-SKU',
                                'model_quantity_purchased' => 1,
                                'model_discounted_price' => 50000,
                                'item_id' => 8501,
                                'model_id' => 8502,
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => $orderedAt,
    ]);

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-25',
            'channel' => 'shopee',
            'warehouse_id' => $warehouseA->id,
        ]));

    $response->assertOk();

    $tmp = tempnam(sys_get_temp_dir(), 'cts-export-unmapped-').'.xlsx';
    file_put_contents($tmp, $response->streamedContent());
    $sheet = IOFactory::load($tmp)->getSheetByName('Data1');
    unlink($tmp);

    expect((int) $sheet->getHighestRow())->toBeGreaterThan(1)
        ->and((string) $sheet->getCell('C2')->getValue())->toBe($ref);
});

it('exports only rows for the selected warehouse gudang filter', function () {
    $warehouseA = Addrbook::factory()->warehouse()->create(['name' => 'Export Gudang A']);
    $warehouseB = Addrbook::factory()->warehouse()->create(['name' => 'Export Gudang B']);

    Shopeesync::factory()->create([
        'warehouse_id' => $warehouseA->id,
        'shop_id' => 88011,
    ]);
    Shopeesync::factory()->create([
        'warehouse_id' => $warehouseB->id,
        'shop_id' => 88012,
    ]);

    $item = Item::factory()->create([
        'code' => 'WH-FILTER-SKU-A',
        'shopee_item_id' => 8401,
        'shopee_model_id' => 8402,
    ]);

    $refA = '261220WHFILTA';
    $refB = '261220WHFILTB';
    $orderedAt = '2026-11-24 10:00:00';

    foreach ([
        ['ref' => $refA, 'warehouse_id' => $warehouseA->id, 'shop_ref' => '88011', 'sku' => 'WH-FILTER-SKU-A'],
        ['ref' => $refB, 'warehouse_id' => $warehouseB->id, 'shop_ref' => '88012', 'sku' => 'WH-FILTER-SKU-B'],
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
                        'amount' => 75000,
                        'shopee_item_id' => $spec['sku'] === 'WH-FILTER-SKU-A' ? 8401 : 8403,
                        'shopee_model_id' => $spec['sku'] === 'WH-FILTER-SKU-A' ? 8402 : 8404,
                    ],
                ],
                'line_count' => 1,
                'total_amount' => 75000,
            ],
            'channel_payload' => [
                'response' => [
                    'order_list' => [
                        [
                            'order_sn' => $spec['ref'],
                            'order_status' => 'PROCESSED',
                            'total_amount' => 75000,
                            'item_list' => [
                                [
                                    'model_sku' => $spec['sku'],
                                    'model_quantity_purchased' => 1,
                                    'model_discounted_price' => 75000,
                                    'item_id' => $spec['sku'] === 'WH-FILTER-SKU-A' ? 8401 : 8403,
                                    'model_id' => $spec['sku'] === 'WH-FILTER-SKU-A' ? 8402 : 8404,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'last_event_at' => $orderedAt,
        ]);
    }

    expect($item->code)->toBe('WH-FILTER-SKU-A');

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-25',
            'channel' => 'shopee',
            'warehouse_id' => $warehouseA->id,
        ]));

    $response->assertOk();

    $tmp = tempnam(sys_get_temp_dir(), 'cts-export-wh-').'.xlsx';
    file_put_contents($tmp, $response->streamedContent());
    $sheet = IOFactory::load($tmp)->getSheetByName('Data1');
    unlink($tmp);

    $exportedRefs = [];
    for ($row = 2; $row <= (int) $sheet->getHighestRow(); $row++) {
        $ref = (string) $sheet->getCell('C'.$row)->getValue();
        if ($ref !== '') {
            $exportedRefs[] = $ref;
        }
    }

    expect($exportedRefs)->toBe([$refA])
        ->and($exportedRefs)->not->toContain($refB);
});

it('uses aria first received time in tanggal column not marketplace order date', function () {
    $orderRef = '261209EXPORT-TGL';
    $firstReceivedAt = '2026-11-25 02:11:00';
    $marketplaceOrderedAt = '2026-11-24 20:00:00';

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);
    $item = Item::factory()->create([
        'code' => 'GLOVE-01-LAVENDER-S',
        'shopee_item_id' => 7001,
        'shopee_model_id' => 7002,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '9001',
        'order_status' => 'PROCESSED',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => $firstReceivedAt,
        'marketplace_ordered_at' => $marketplaceOrderedAt,
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => $orderRef,
        'shop_id' => 9001,
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'GLOVE-01-LAVENDER-S',
                    'qty' => 1,
                    'amount' => 109000,
                    'shopee_item_id' => 7001,
                    'shopee_model_id' => 7002,
                ],
            ],
            'line_count' => 1,
            'total_amount' => 109000,
        ],
        'channel_payload' => [
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => $orderRef,
                        'order_status' => 'PROCESSED',
                        'total_amount' => 109000,
                        'item_list' => [
                            [
                                'model_sku' => 'GLOVE-01-LAVENDER-S',
                                'model_quantity_purchased' => 1,
                                'model_discounted_price' => 109000,
                                'item_id' => 7001,
                                'model_id' => 7002,
                            ],
                        ],
                    ],
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.export-data.download', [
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-25',
            'channel' => 'shopee',
            'ops_bucket' => 'all',
        ]));

    $response->assertOk();

    $tmp = tempnam(sys_get_temp_dir(), 'cts-export-tgl-').'.xlsx';
    file_put_contents($tmp, $response->streamedContent());
    $sheet = IOFactory::load($tmp)->getSheetByName('Data1');
    unlink($tmp);

    $tanggalCell = $sheet->getCell('A2');
    $tanggal = (string) $tanggalCell->getValue();
    $expectedTanggal = \Carbon\Carbon::parse($firstReceivedAt)
        ->timezone(\App\Services\Marketplace\OmnichannelReceivedTimes::TZ)
        ->format('d.m.Y H:i');

    expect($tanggalCell->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($tanggal)->toBe($expectedTanggal)
        ->and($tanggal)->toContain('02:11');

    expect($tanggal)->not->toBe($marketplaceOrderedAt);
});
