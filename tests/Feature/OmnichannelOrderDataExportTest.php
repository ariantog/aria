<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Services\Marketplace\OmnichannelOrderDataExport;
use App\Services\PermissionGenerator;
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