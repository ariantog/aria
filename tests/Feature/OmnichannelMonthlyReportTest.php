<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceOrderShadow;
use App\Models\User;
use App\Services\Marketplace\OmnichannelOrderDataExport;
use App\Services\PermissionGenerator;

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

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index'))
        ->assertOk()
        ->assertSee('Monthly order report')
        ->assertSee('data-testid="omnichannel-monthly-report-page"', false);
});

it('filters monthly report by year_month and shows a linked line row', function () {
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

    $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.index', ['year_month' => '2026-12']))
        ->assertOk()
        ->assertSee($orderRef)
        ->assertSee('GLOVE-01-LAVENDER-S')
        ->assertSee('J&T Express')
        ->assertSee('SHOPEE')
        ->assertDontSee('No linked line rows for this month and filter.');

    expect($item->code)->toBe('GLOVE-01-LAVENDER-S');
});

it('downloads csv with report headers for the selected month', function () {
    $this->admin->givePermissionTo('omnichannel-orders');

    $response = $this->actingAs($this->admin)
        ->get(route('omnichannel.monthly-report.download', ['year_month' => '2026-11']));

    $response->assertOk();
    $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

    $lines = preg_split("/\r\n|\n|\r/", trim($response->streamedContent()));
    expect(str_getcsv($lines[0]))->toBe(OmnichannelOrderDataExport::REPORT_CSV_HEADERS);
});