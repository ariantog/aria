<?php

use App\Models\Item;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\PermissionGenerator;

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

it('exports unprocessed orders as siap proses csv with canonical headers and filename', function () {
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
            'date_from' => '2026-11-20',
            'date_to' => $dateTo,
        ]));

    $response->assertOk();
    $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $disposition = (string) $response->headers->get('content-disposition');
    expect($disposition)->toContain('laporan siap proses 251126.csv');

    $body = $response->streamedContent();
    $lines = array_values(array_filter(explode("\n", trim($body)), fn ($line) => $line !== ''));

    expect($lines[0])->toBe('No Pesanan,SKU,Qty,EXPEDISI');
    expect($lines)->toHaveCount(2);
    expect($lines[1])->toBe('SP-EXPORT-UNPROC,GLOVE-01-BLACK-M,2,SPX Standard');
    expect($lines[1])->toMatch('/^[^,]+,[^,]+,\d+,[^,]+$/');

    $dataCols = explode(',', $lines[1]);
    expect($dataCols)->toHaveCount(4);
    expect($dataCols[2])->toMatch('/^\d+$/');
    expect($dataCols[2])->not->toStartWith('"')->not->toStartWith('=');
    expect((int) $dataCols[2])->toBe(2);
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
        ->assertSee('Export Siap proses (CSV)', false);
});

it('forces unprocessed bucket even when export requested from ready_to_ship list', function () {
    $item = Item::factory()->create(['code' => 'LOOPBAND-01', 'shopee_item_id' => 1, 'shopee_model_id' => 2]);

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
        'awb_printed_at' => now(),
        'shipping_agent' => 'J&T',
        'last_event_at' => now(),
        'first_received_at' => now(),
    ]);

    $body = $this->actingAs($this->admin)
        ->get(route('omnichannel.orders.export-siap-proses', [
            'view' => 'orders',
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_READY_TO_SHIP,
        ]))
        ->assertOk()
        ->streamedContent();

    expect($body)->toContain('SP-ONLY-UNPROC')
        ->and($body)->not->toContain('SP-SKIP-READY');
});