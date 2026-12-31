<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceOrderShadow;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelFlexiSellWarehouseResolver;
use App\Services\Marketplace\OmnichannelOrderStockPostPresenter;
use App\Services\Marketplace\OmnichannelPostSellBlockEvaluator;
use App\Services\Marketplace\OmnichannelPostSellEligibility;
use App\Services\Marketplace\OmnichannelPostSellItemMatcher;
use App\Services\Marketplace\OmnichannelPostSellLineResolver;
use App\Services\Marketplace\OmnichannelSettingStore;
use App\Services\PermissionGenerator;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    app(PermissionGenerator::class)->generateForModule('Omnichannel');
    Permission::findOrCreate('transactions-type-sell', 'web');
    Permission::findOrCreate('transactions-create', 'web');
    $this->artisan('migrate', ['--path' => 'database/migrations/2026_11_23_120000_install_omnichannel_settings_table.php']);
    config([
        'marketplace.post_sell.enabled' => true,
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
    ]);
});

/**
 * FLEXI export rows use shop_ref export; Indonesia COMPLETED gate needs domestic signal (webhook row or primary API).
 */
function flexiOmnichannelSeedIndonesiaDomesticCompleted(string $orderRef): void
{
    \App\Models\MarketplaceWebhookEvent::query()->create([
        'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        'idempotency_key' => 'shopee:100:'.$orderRef.':completed:omni-flexi-test',
        'shop_ref' => '100',
        'order_ref' => $orderRef,
        'order_status' => 'COMPLETED',
        'received_at' => now(),
        'signature_ok' => true,
        'payload' => ['status' => 'COMPLETED'],
    ]);
}

function flexiOmnichannelFlexiOrderDetailResponse(string $orderSn): array
{
    return [
        'error' => '',
        'response' => [
            'order_list' => [[
                'order_sn' => $orderSn,
                'order_status' => 'COMPLETED',
                'currency' => 'MYR',
                'total_amount' => 200,
                'item_list' => [[
                    'model_sku' => 'SKU-FLEXI-STG',
                    'model_quantity_purchased' => 2,
                    'model_discounted_price' => 100,
                    'product_location_id' => ['LOC-1'],
                ]],
            ]],
        ],
    ];
}

function flexiOmnichannelHttpFakeForManualSell(string $orderSn, ?array $escrowBody = null): void
{
    $escrowBody ??= [
        'error' => '',
        'response' => [
            'order_income' => [
                'currency' => 'MYR',
                'aff_currency' => 'MYR',
                'pri_currency' => 'IDR',
                'exchange_rate' => 3600,
                'escrow_amount' => 200,
                'escrow_amount_pri' => 720000,
            ],
        ],
    ];

    Http::fake(function (\Illuminate\Http\Client\Request $request) use ($orderSn, $escrowBody) {
        $url = $request->url();
        if (str_contains($url, 'get_order_detail') && str_contains($url, 'shop_id=100')) {
            return Http::response([
                'error' => '',
                'response' => ['order_list' => [[
                    'order_sn' => $orderSn,
                    'order_status' => 'COMPLETED',
                    'update_time' => now()->timestamp,
                ]]],
            ]);
        }
        if (str_contains($url, 'get_order_detail')) {
            return Http::response(flexiOmnichannelFlexiOrderDetailResponse($orderSn));
        }
        if (str_contains($url, 'get_escrow_detail')) {
            return Http::response($escrowBody);
        }

        return Http::response([], 404);
    });
}

function flexiStockPanelWarehouses(): array
{
    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'MY Online Pickup']);
    $staging = Addrbook::factory()->warehouse()->create(['name' => 'FLEXI Staging']);
    $customer = Addrbook::factory()->create(['type' => Addrbook::TYPE_CUSTOMER]);
    $item = Item::factory()->create([
        'code' => 'SKU-FLEXI-STG',
        'shopee_item_id' => 90001,
        'shopee_model_id' => 90002,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $pickup->id,
        'warehouse_type' => $pickup->type,
        'item_id' => $item->id,
        'quantity' => 99,
    ]);
    WarehouseItem::create([
        'warehouse_id' => $staging->id,
        'warehouse_type' => $staging->type,
        'item_id' => $item->id,
        'quantity' => 5,
    ]);

    ShopeeFlexiShop::query()->create([
        'shop_id' => 7777,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID,
        (string) $staging->id,
    );

    Shopeesync::create([
        'warehouse_id' => $pickup->id,
        'shop_id' => 7777,
        'shopee_location_id' => 'LOC-1',
        'shopee_warehouse_id' => 701,
        'shopee_warehouse_name' => 'MY',
    ]);

    Jubeliosync::create([
        'jubelio_store_id' => 1,
        'jubelio_store_name' => 'MY',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'warehouse_id' => $pickup->id,
        'customer_id' => $customer->id,
        'bin_id' => 0,
    ]);

    seedNativeShopCustomerMapping('shopee', '7777', (int) $pickup->id, (int) $customer->id);

    $orderRef = 'FLEXI-OMNI-STG-1';
    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => $orderRef,
        'shop_ref' => '7777',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $pickup->id,
        'line_summary' => [
            ['sku' => 'SKU-FLEXI-STG', 'qty' => 2, 'shopee_item_id' => 90001, 'shopee_model_id' => 90002],
        ],
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    flexiOmnichannelSeedIndonesiaDomesticCompleted($orderRef);

    return compact('pickup', 'staging', 'item', 'order');
}

it('resolves flexi sell warehouse to staging gudang', function () {
    $setup = flexiStockPanelWarehouses();
    $resolver = app(OmnichannelFlexiSellWarehouseResolver::class);

    expect($resolver->isFlexiExportOrder($setup['order']))->toBeTrue()
        ->and($resolver->resolveSellWarehouseId($setup['order']->fresh()))->toBe($setup['staging']->id);
});

it('matches flexi native post by seller sku without shopee catalog link', function () {
    $pickup = Addrbook::factory()->warehouse()->create(['name' => 'MY Online Pickup']);
    $staging = Addrbook::factory()->warehouse()->create(['name' => 'Gudang Shopee Flexi']);
    $customer = Addrbook::factory()->create(['type' => Addrbook::TYPE_CUSTOMER]);

    $item = Item::factory()->create([
        'code' => 'HOOKSTRAP-01-GREEN',
        'shopee_item_id' => 0,
        'shopee_model_id' => 0,
    ]);

    WarehouseItem::create([
        'warehouse_id' => $staging->id,
        'warehouse_type' => $staging->type,
        'item_id' => $item->id,
        'quantity' => 10,
    ]);

    ShopeeFlexiShop::query()->create([
        'shop_id' => 7777,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    app(OmnichannelSettingStore::class)->set(
        OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID,
        (string) $staging->id,
    );

    seedNativeShopCustomerMapping('shopee', '7777', (int) $pickup->id, (int) $customer->id);

    $order = createMarketplaceChannelOrder([
        'channel' => 'shopee',
        'order_ref' => '26120531NKNBKX',
        'shop_ref' => '7777',
        'order_status' => 'COMPLETED',
        'aria_warehouse_id' => $pickup->id,
        'last_event_at' => now(),
        'first_received_at' => now()->subDay(),
    ]);

    MarketplaceOrderShadow::create([
        'channel' => MarketplaceOrderShadow::CHANNEL_SHOPEE,
        'shop_id' => 7777,
        'external_order_sn' => '26120531NKNBKX',
        'channel_status' => 'COMPLETED',
        'compare_status' => MarketplaceOrderShadow::COMPARE_PENDING,
        'line_summary' => [
            'lines' => [[
                'sku' => 'HOOKSTRAP-01-GREEN',
                'qty' => 1,
                'amount' => 10000,
                'shopee_item_id' => 123456,
                'shopee_model_id' => 789012,
            ]],
        ],
        'last_event_at' => now(),
    ]);

    $fresh = $order->fresh();
    $rawLines = app(OmnichannelPostSellLineResolver::class)->linesForOrder($fresh);
    expect($rawLines)->not->toBeEmpty();

    $matched = app(OmnichannelPostSellItemMatcher::class)->match('shopee', $rawLines, '7777');
    expect($matched['error'])->toBeNull()
        ->and($matched['items'][0]['code'])->toBe('HOOKSTRAP-01-GREEN');

    $panel = app(OmnichannelOrderStockPostPresenter::class)->forOrder($fresh, 'shopee', null);
    expect($panel['show'])->toBeTrue()
        ->and($panel['lines'][0]['match_error'])->toBeNull()
        ->and($panel['lines'][0]['item_code'])->toBe('HOOKSTRAP-01-GREEN');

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

    Http::fake(function (\Illuminate\Http\Client\Request $request) {
        $url = $request->url();
        if (str_contains($url, 'get_order_detail') && str_contains($url, 'shop_id=100')) {
            return Http::response([
                'error' => '',
                'response' => ['order_list' => [['order_sn' => '26120531NKNBKX', 'order_status' => 'COMPLETED']]],
            ]);
        }

        return Http::response([], 404);
    });

    expect(app(OmnichannelPostSellBlockEvaluator::class)->primaryBlockReason($fresh))
        ->toBe(OmnichannelPostSellEligibility::FLEXI_WAIT_ESCROW);
});

it('uses staging warehouse qty on omnichannel stock panel for flexi order', function () {
    $setup = flexiStockPanelWarehouses();
    $panel = app(OmnichannelOrderStockPostPresenter::class)->forOrder($setup['order']->fresh(), 'shopee', null);

    expect($panel['show'])->toBeTrue()
        ->and($panel['warehouse']['id'])->toBe($setup['staging']->id)
        ->and($panel['warehouse']['id'])->not->toBe($setup['pickup']->id);
});

it('registers the omnichannel flexi create sell route', function () {
    expect(Route::has('omnichannel.orders.flexi-create-sell'))->toBeTrue();
});

it('redirects omnichannel flexi create sell to prefilled sell form', function () {
    $setup = flexiStockPanelWarehouses();
    $user = User::factory()->create();
    $user->givePermissionTo(['omnichannel-orders', 'transactions-type-sell', 'transactions-create']);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'OAuth',
            'value' => [
                'shop_id' => 100,
                'access_token' => 'tok',
                'refresh_token' => 'ref',
                'expires_at' => now()->addHour()->toIso8601String(),
                'shops' => [
                    '7777' => [
                        'shop_id' => 7777,
                        'access_token' => 'tok-flexi',
                        'refresh_token' => 'ref-flexi',
                        'expires_at' => now()->addHour()->toIso8601String(),
                    ],
                ],
            ],
        ]
    );

    flexiOmnichannelHttpFakeForManualSell('FLEXI-OMNI-STG-1');

    $this->actingAs($user)
        ->post(route('omnichannel.orders.flexi-create-sell', [
            'channel' => 'shopee',
            'orderRef' => 'FLEXI-OMNI-STG-1',
        ]))
        ->assertRedirect(route('transactions.create', ['type' => 'sell']));
});

it('does not offer flexi manual sell when flexi create sell route is not registered', function () {
    flexiStockPanelWarehouses();
    $user = User::factory()->create();
    $user->givePermissionTo(['omnichannel-orders', 'transactions-type-sell', 'transactions-create']);

    Route::partialMock()
        ->shouldReceive('has')
        ->with('omnichannel.orders.flexi-create-sell')
        ->andReturn(false);

    $controller = app(\App\Http\Controllers\OmnichannelOrdersController::class);
    $method = new ReflectionMethod($controller, 'flexiManualPostViewState');
    $method->setAccessible(true);

    $state = $method->invoke($controller, 'shopee', 'FLEXI-OMNI-STG-1', 'shopee', $user);

    expect($state['can_post'])->toBeFalse()
        ->and($state['can_offer'])->toBeFalse()
        ->and($state['post_url'])->toBeNull();
});

it('offers flexi manual sell from omnichannel shopee show', function () {
    $setup = flexiStockPanelWarehouses();
    $user = User::factory()->create();
    $user->givePermissionTo(['omnichannel-orders', 'transactions-type-sell', 'transactions-create']);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'OAuth',
            'value' => [
                'shop_id' => 100,
                'access_token' => 'tok',
                'refresh_token' => 'ref',
                'expires_at' => now()->addHour()->toIso8601String(),
                'shops' => [
                    '7777' => [
                        'shop_id' => 7777,
                        'access_token' => 'tok-flexi',
                        'refresh_token' => 'ref-flexi',
                        'expires_at' => now()->addHour()->toIso8601String(),
                    ],
                ],
            ],
        ]
    );

    flexiOmnichannelHttpFakeForManualSell('FLEXI-OMNI-STG-1');

    $this->actingAs($user)
        ->get(route('omnichannel.shopee.show', ['ordersn' => 'FLEXI-OMNI-STG-1']))
        ->assertOk()
        ->assertSee('data-testid="omnichannel-flexi-manual-post-sell"', false)
        ->assertSee('gudang staging FLEXI', false);
});
