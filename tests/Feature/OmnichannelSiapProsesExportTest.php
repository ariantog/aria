<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\PermissionGenerator;
use Illuminate\Http\Request;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    $this->admin = User::factory()->create();
});

it('denies siap proses export without orders permission', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('omnichannel.orders.export-siap-proses', ['view' => 'orders']))
        ->assertForbidden();
});

it('exports orders csv matching default unprocessed list filters', function () {
    $item = Item::factory()->create([
        'code' => 'GLOVE-01-BLACK-M',
        'shopee_item_id' => 9001,
        'shopee_model_id' => 9002,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SP-EXPORT-UNPROC',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'SPX Standard',
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => '2026-11-25 10:00:00',
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'SP-EXPORT-UNPROC',
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'GLOVE-01-BLACK-M',
                    'qty' => 2,
                    'shopee_item_id' => 9001,
                    'shopee_model_id' => 9002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SP-EXPORT-READY',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'shipping_agent' => 'JNE',
        'awb_printed_at' => now(),
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => '2026-11-25 10:00:00',
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'SP-EXPORT-READY',
        'channel_status' => 'READY_TO_SHIP',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'GLOVE-01-BLACK-M',
                    'qty' => 1,
                    'shopee_item_id' => 9001,
                    'shopee_model_id' => 9002,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $dateTo = '2026-11-25';

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.export-siap-proses', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            'date_from' => '2026-11-20',
            'date_to' => $dateTo,
        ]));

    $response->assertOk();
    $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $disposition = (string) $response->headers->get('content-disposition');
    expect($disposition)->toContain('laporan pesanan 251126.csv');

    $body = $response->streamedContent();
    $lines = array_values(array_filter(explode("\n", trim($body)), fn ($line) => $line !== ''));

    expect($lines[0])->toBe('No Pesanan,SKU,Qty,EXPEDISI');
    expect($lines)->toHaveCount(3);

    $dataRows = array_slice($lines, 1);
    sort($dataRows);
    expect($dataRows)->toBe([
        'SP-EXPORT-READY,GLOVE-01-BLACK-M,1,JNE',
        'SP-EXPORT-UNPROC,GLOVE-01-BLACK-M,2,SPX Standard',
    ]);

    $unprocRow = collect($dataRows)->first(fn ($row) => str_starts_with($row, 'SP-EXPORT-UNPROC,'));
    expect($unprocRow)->toMatch('/^[^,]+,[^,]+,\d+,[^,]+$/');

    $dataCols = explode(',', (string) $unprocRow);
    expect($dataCols)->toHaveCount(4);
    expect($dataCols[2])->toMatch('/^\d+$/');
    expect($dataCols[2])->not->toStartWith('"')->not->toStartWith('=');
    expect((int) $dataCols[2])->toBe(2);

    expect($body)->toContain('SP-EXPORT-READY');
});

it('shows export button on current orders ops view', function () {
    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'OPS-UI-EXP',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.index', ['view' => 'orders']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-siap-proses-export"', false)
        ->assertSee('Export (CSV)', false);
});

it('exports ready_to_ship bucket when that ops tab filter is active', function () {
    Item::factory()->create(['code' => 'LOOPBAND-01', 'shopee_item_id' => 1, 'shopee_model_id' => 2]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SP-ONLY-UNPROC',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'Anteraja Reguler',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'SP-ONLY-UNPROC',
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'LOOPBAND-01',
                    'qty' => 1,
                    'shopee_item_id' => 1,
                    'shopee_model_id' => 2,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SP-SKIP-READY',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_document_requested_at' => now(),
        'awb_printed_at' => now(),
        'awb_scanned_at' => now(),
        'shipping_agent' => 'J&T',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'SP-SKIP-READY',
        'channel_status' => 'READY_TO_SHIP',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'LOOPBAND-01',
                    'qty' => 3,
                    'shopee_item_id' => 1,
                    'shopee_model_id' => 2,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    $body = $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.export-siap-proses', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        ]))
        ->assertOk()
        ->streamedContent();

    expect($body)->toContain('SP-SKIP-READY')
        ->and($body)->not->toContain('SP-ONLY-UNPROC');
});

it('chunks siap proses export by id so list sort does not drop older orders', function () {
    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'CITOS - Online']);

    Item::factory()->create(['code' => 'CHUNK-SKU', 'shopee_item_id' => 11, 'shopee_model_id' => 22]);

    $ordered = [
        ['ref' => 'SP-CHUNK-01', 'at' => '2026-11-20 10:00:00'],
        ['ref' => 'SP-CHUNK-02', 'at' => '2026-11-22 10:00:00'],
        ['ref' => 'SP-CHUNK-03', 'at' => '2026-11-24 10:00:00'],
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

        MarketplaceOrderShadow::query()->create([
            'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
            'external_order_sn' => $row['ref'],
            'channel_status' => 'PROCESSED',
            'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
            'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
            'line_summary' => [
                'lines' => [
                    [
                        'sku' => 'CHUNK-SKU',
                        'qty' => 1,
                        'shopee_item_id' => 11,
                        'shopee_model_id' => 22,
                    ],
                ],
            ],
            'last_event_at' => $row['at'],
        ]);
    }

    $inbox = app(MarketplaceWebhookInboxQuery::class);
    $filters = $inbox->parseFilters(Request::create('/', 'GET', [
        'view' => 'orders',
        'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
        'date_from' => '2026-11-20',
        'date_to' => '2026-11-24',
        'channel' => 'shopee',
    ]));

    $body = $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.export-siap-proses', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            'date_from' => '2026-11-20',
            'date_to' => '2026-11-24',
            'channel' => 'shopee',
        ]))
        ->assertOk()
        ->streamedContent();

    foreach (['SP-CHUNK-01', 'SP-CHUNK-02', 'SP-CHUNK-03'] as $ref) {
        expect($body)->toContain($ref);
    }
});

it('exports qty 1 for 1-unit tiktok order when webhook catalog and on_order disagree on seller sku', function () {
    $orderRef = '588012997623580251';
    $warehouse = Addrbook::factory()->warehouse()->create();

    $item = Item::factory()->create([
        'code' => 'ANKLESTRAP-02-BLUE',
        'tiktok_shop_product_id' => 'ITEM-DEFAULT-PROD',
        'tiktok_shop_sku_id' => 'ITEM-DEFAULT-SKU',
    ]);

    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => 'tiktok',
        'shop_ref' => '32327',
        'tiktok_shop_product_id' => 'ORDER-PROD-1',
        'tiktok_shop_sku_id' => 'ORDER-SKU-1',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_agent' => 'J&T Express',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
        'marketplace_ordered_at' => now()->subDays(2),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'ankle-export-webhook',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'line_items' => [[
                    'seller_sku' => 'LEGACY-TIKTOK-CODE',
                    'quantity' => 1,
                    'sale_price' => 99000,
                    'product_id' => 'ORDER-PROD-1',
                    'sku_id' => 'ORDER-SKU-1',
                ]],
            ],
        ],
    ]);

    MarketplaceOnOrderReservation::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'warehouse_id' => $warehouse->id,
        'item_id' => $item->id,
        'qty' => 1,
    ]);

    $body = $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.export-siap-proses', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
            'invoice' => $orderRef,
        ]))
        ->assertOk()
        ->streamedContent();

    $dataRows = array_values(array_filter(
        explode("\n", trim($body)),
        fn ($line) => $line !== '' && ! str_starts_with($line, 'No Pesanan'),
    ));

    expect($dataRows)->toHaveCount(1)
        ->and($dataRows[0])->toBe('588012997623580251,ANKLESTRAP-02-BLUE,1,J&T Express');
});

it('exports qty 2 when two distinct tiktok catalog lines map to the same aria sku', function () {
    $orderRef = '588008159969510851';
    $warehouse = Addrbook::factory()->warehouse()->create();

    $item = Item::factory()->create([
        'code' => 'KNEESUPPORT-22-BLACK-XL',
        'price' => 189000,
    ]);

    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => 'tiktok',
        'shop_ref' => '32327',
        'tiktok_shop_product_id' => 'KNEE-PROD-A',
        'tiktok_shop_sku_id' => 'KNEE-SKU-A',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);
    ItemMarketplaceLink::query()->create([
        'item_id' => $item->id,
        'channel' => 'tiktok',
        'shop_ref' => '32327',
        'tiktok_shop_product_id' => 'KNEE-PROD-B',
        'tiktok_shop_sku_id' => 'KNEE-SKU-B',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'order_status' => 'AWAITING_COLLECTION',
        'shipping_agent' => 'JNE Express',
        'aria_warehouse_id' => $warehouse->id,
        'last_event_at' => now(),
        'first_received_at' => now(),
        'marketplace_ordered_at' => now(),
    ]);

    MarketplaceWebhookEvent::query()->create([
        'channel' => 'tiktok',
        'order_ref' => $orderRef,
        'shop_ref' => '32327',
        'idempotency_key' => 'knee-export-dual',
        'received_at' => now(),
        'payload' => [
            'data' => [
                'order_id' => $orderRef,
                'line_items' => [
                    [
                        'seller_sku' => 'KNEESUPPORT-22-BLACK-XL',
                        'quantity' => 1,
                        'product_id' => 'KNEE-PROD-A',
                        'sku_id' => 'KNEE-SKU-A',
                    ],
                    [
                        'seller_sku' => 'KNEESUPPORT-22-BLACK-XL',
                        'quantity' => 1,
                        'product_id' => 'KNEE-PROD-B',
                        'sku_id' => 'KNEE-SKU-B',
                    ],
                ],
            ],
        ],
    ]);

    $body = $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.export-siap-proses', [
            'view' => 'orders',
            'invoice' => $orderRef,
        ]))
        ->assertOk()
        ->streamedContent();

    expect($body)->toContain('588008159969510851,KNEESUPPORT-22-BLACK-XL,2,JNE Express');
});

it('exports unprocessed bucket when ops_bucket unprocessed is in the query', function () {
    Item::factory()->create(['code' => 'LOOPBAND-01', 'shopee_item_id' => 1, 'shopee_model_id' => 2]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SP-UNPROC-EXPLICIT',
        'shop_ref' => 'shop-1',
        'order_status' => 'PROCESSED',
        'shipping_agent' => 'Anteraja Reguler',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    MarketplaceOrderShadow::query()->create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'external_order_sn' => 'SP-UNPROC-EXPLICIT',
        'channel_status' => 'PROCESSED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_compare_status' => MarketplaceOrderShadow::LINE_COMPARE_SKIPPED,
        'line_summary' => [
            'lines' => [
                [
                    'sku' => 'LOOPBAND-01',
                    'qty' => 1,
                    'shopee_item_id' => 1,
                    'shopee_model_id' => 2,
                ],
            ],
        ],
        'last_event_at' => now(),
    ]);

    createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => 'SP-READY-OTHER',
        'shop_ref' => 'shop-1',
        'order_status' => 'READY_TO_SHIP',
        'awb_printed_at' => now(),
        'shipping_agent' => 'J&T',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $body = $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.export-siap-proses', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED,
        ]))
        ->assertOk()
        ->streamedContent();

    expect($body)->toContain('SP-UNPROC-EXPLICIT')
        ->and($body)->not->toContain('SP-READY-OTHER');
});
