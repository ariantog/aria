<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceWebhookEvent;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\Marketplace\ShopeeFlexiEscrowSellPoster;
use App\Services\Marketplace\ShopeeFlexiIndonesiaDomesticCompletedAt;
use App\Services\Marketplace\ShopeeFlexiSellPrefillService;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'marketplace.post_sell.enabled' => true,
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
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
                'shops' => [
                    '9999' => [
                        'shop_id' => 9999,
                        'access_token' => 'access-flexi',
                        'refresh_token' => 'refresh-flexi',
                        'expires_at' => now()->addHours(2)->toIso8601String(),
                    ],
                ],
            ],
        ]
    );
});

/**
 * @return array{pickup: Addrbook, staging: Addrbook, customer: Addrbook, item: Item}
 */
function flexiSellDateWorkflowSetup(): array
{
    ShopeeFlexiShop::query()->create([
        'shop_id' => 9999,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'MY Pickup']);
    $staging = Addrbook::factory()->warehouse()->create(['name' => 'FLEXI Staging']);
    $customer = Addrbook::factory()->create(['type' => Addrbook::TYPE_CUSTOMER]);
    $item = Item::factory()->create(['code' => 'SKU-FLEXI-DATE-S', 'price' => 99000]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID,
        (string) $staging->id,
    );

    foreach ([$pickup, $staging] as $wh) {
        WarehouseItem::create([
            'warehouse_id' => $wh->id,
            'warehouse_type' => $wh->type,
            'item_id' => $item->id,
            'quantity' => 50,
        ]);
    }

    Shopeesync::create([
        'warehouse_id' => $pickup->id,
        'shop_id' => 9999,
        'shopee_location_id' => 'MY-WH-DATE',
        'shopee_warehouse_id' => 701,
        'shopee_warehouse_name' => 'MY',
    ]);

    Jubeliosync::create([
        'jubelio_store_id' => 77,
        'jubelio_store_name' => 'MY Store',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'warehouse_id' => $pickup->id,
        'customer_id' => $customer->id,
        'bin_id' => 0,
    ]);

    return compact('pickup', 'staging', 'customer', 'item');
}

function flexiSellDateSeedDomesticCompleted(string $orderRef, Carbon $orderPlacedAt, Carbon $domesticCompletedAt): void
{
    MarketplaceChannelOrder::query()->updateOrCreate(
        [
            'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
            'order_ref' => $orderRef,
        ],
        [
            'shop_ref' => '100',
            'order_status' => 'COMPLETED',
            'marketplace_ordered_at' => $orderPlacedAt,
            'last_event_at' => $domesticCompletedAt,
            'first_received_at' => $orderPlacedAt,
            'updated_at' => $domesticCompletedAt,
        ],
    );

    MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'idempotency_key' => 'shopee:100:'.$orderRef.':completed:date-test',
        'shop_ref' => '100',
        'order_ref' => $orderRef,
        'order_status' => 'COMPLETED',
        'received_at' => $domesticCompletedAt,
        'signature_ok' => true,
        'payload' => ['status' => 'COMPLETED'],
    ]);
}

function flexiSellDateOrderDetail(string $orderSn, int $updateTime): array
{
    return [
        'error' => '',
        'response' => [
            'order_list' => [[
                'order_sn' => $orderSn,
                'order_status' => 'COMPLETED',
                'currency' => 'MYR',
                'total_amount' => 200,
                'update_time' => $updateTime,
                'item_list' => [[
                    'model_sku' => 'SKU-FLEXI-DATE-S',
                    'model_quantity_purchased' => 2,
                    'model_discounted_price' => 100,
                    'product_location_id' => ['MY-WH-DATE'],
                ]],
            ]],
        ],
    ];
}

it('uses indonesia domestic completed received date not marketplace order date', function () {
    $orderRef = 'DATE-SELL-001';
    $orderPlacedAt = Carbon::parse('2026-12-03 08:00:00');
    $domesticCompletedAt = Carbon::parse('2026-12-09 14:30:00');

    flexiSellDateWorkflowSetup();
    flexiSellDateSeedDomesticCompleted($orderRef, $orderPlacedAt, $domesticCompletedAt);

    expect(app(ShopeeFlexiIndonesiaDomesticCompletedAt::class)
        ->resolveSellTransactionDateString($orderRef))
        ->toBe('2026-12-09');

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderRef, $domesticCompletedAt) {
        $url = $request->url();
        if (str_contains($url, 'get_order_detail') && str_contains($url, 'shop_id=100')) {
            return Http::response([
                'error' => '',
                'response' => ['order_list' => [[
                    'order_sn' => $orderRef,
                    'order_status' => 'COMPLETED',
                    'update_time' => $domesticCompletedAt->timestamp,
                ]]],
            ]);
        }
        if (str_contains($url, 'get_order_detail')) {
            return Http::response(flexiSellDateOrderDetail($orderRef, $domesticCompletedAt->timestamp));
        }
        if (str_contains($url, 'get_escrow_detail')) {
            return Http::response([
                'error' => '',
                'response' => [
                    'order_income' => [
                        'currency' => 'MYR',
                        'exchange_rate' => 3500,
                        'escrow_amount_pri' => 350000,
                    ],
                ],
            ]);
        }

        return Http::response([], 404);
    });

    $prefill = app(ShopeeFlexiSellPrefillService::class)->build(9999, $orderRef);
    expect($prefill['success'] ?? false)->toBeTrue()
        ->and($prefill['prefill']['date'] ?? null)->toBe('2026-12-09');
});

it('posts flexi auto sell with domestic completed date on transaction row', function () {
    // The dates below are fixed, so the clock is too: the day after the order completed. An order older than
    // marketplace.post_sell.max_age_days without its own MOVE is not posted automatically, and on the real
    // clock this order crossed that limit on 2027-01-03.
    $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));

    $orderRef = 'DATE-AUTO-001';
    $orderPlacedAt = Carbon::parse('2026-12-03');
    $domesticCompletedAt = Carbon::parse('2026-12-09 09:00:00');

    flexiSellDateWorkflowSetup();
    flexiSellDateSeedDomesticCompleted($orderRef, $orderPlacedAt, $domesticCompletedAt);

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderRef, $domesticCompletedAt) {
        $url = $request->url();
        if (str_contains($url, 'get_order_detail') && str_contains($url, 'shop_id=100')) {
            return Http::response([
                'error' => '',
                'response' => ['order_list' => [[
                    'order_sn' => $orderRef,
                    'order_status' => 'COMPLETED',
                    'update_time' => $domesticCompletedAt->timestamp,
                ]]],
            ]);
        }
        if (str_contains($url, 'get_order_detail')) {
            return Http::response(flexiSellDateOrderDetail($orderRef, $domesticCompletedAt->timestamp));
        }
        if (str_contains($url, 'get_escrow_detail')) {
            return Http::response([
                'error' => '',
                'response' => [
                    'order_income' => [
                        'currency' => 'MYR',
                        'exchange_rate' => 3500,
                        'escrow_amount_pri' => 350000,
                    ],
                ],
            ]);
        }

        return Http::response([], 404);
    });

    $result = app(ShopeeFlexiEscrowSellPoster::class)->postIfEligible(9999, $orderRef);

    expect($result['posted'] ?? false)->toBeTrue('post failed: '.json_encode($result));

    $sell = Transaction::query()
        ->where('type', Transaction::TYPE_SELL)
        ->where('invoice', 'SPMY-'.$orderRef)
        ->first();

    expect($sell)->not->toBeNull()
        ->and(Carbon::parse($sell->date)->toDateString())->toBe('2026-12-09');
});
