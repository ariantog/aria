<?php

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\Jubeliosync;
use App\Models\MarketplaceChannelOrder;
use App\Models\Setting;
use App\Models\ShopeeFlexiShop;
use App\Models\Shopeesync;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WarehouseItem;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Permission::findOrCreate('shopee-stock-sync', 'web');
    Permission::findOrCreate('transactions-type-sell', 'web');
    Permission::findOrCreate('transactions-create', 'web');

    config([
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

function flexiManualSellSetup(): array
{
    ShopeeFlexiShop::query()->create([
        'shop_id' => 9999,
        'invoice_prefix' => 'SPMY',
        'direct_order_ingest' => true,
    ]);

    $warehouse = Addrbook::factory()->warehouse()->create(['name' => 'MY Online']);
    $customer = Addrbook::factory()->create(['type' => Addrbook::TYPE_CUSTOMER]);
    $item = Item::factory()->create(['code' => 'SKU-FLEXI-MY-S']);

    WarehouseItem::create([
        'warehouse_id' => $warehouse->id,
        'warehouse_type' => $warehouse->type,
        'item_id' => $item->id,
        'quantity' => 20,
    ]);

    Shopeesync::create([
        'warehouse_id' => $warehouse->id,
        'shop_id' => 9999,
        'shopee_location_id' => 'MY-WH-1',
        'shopee_warehouse_id' => 501,
        'shopee_warehouse_name' => 'MY',
    ]);

    Jubeliosync::create([
        'jubelio_store_id' => 77,
        'jubelio_store_name' => 'MY Store',
        'jubelio_location_id' => 8,
        'jubelio_location_name' => 'Online',
        'warehouse_id' => $warehouse->id,
        'customer_id' => $customer->id,
        'bin_id' => 0,
    ]);

    Http::fake(function (\Illuminate\Http\Client\Request $request) {
        $url = $request->url();
        if (str_contains($url, 'get_order_detail') && str_contains($url, 'shop_id=100')) {
            return Http::response([
                'error' => '',
                'response' => ['order_list' => [['order_sn' => 'MANUAL-SELL-01', 'order_status' => 'COMPLETED']]],
            ]);
        }
        if (str_contains($url, 'get_order_detail')) {
            return Http::response([
            'error' => '',
            'response' => [
                'order_list' => [
                    [
                        'order_sn' => 'MANUAL-SELL-01',
                        'order_status' => 'COMPLETED',
                        'total_amount' => 150000,
                        'update_time' => now()->timestamp,
                        'item_list' => [
                            [
                                'model_sku' => 'SKU-FLEXI-MY-S',
                                'model_quantity_purchased' => 2,
                                'model_discounted_price' => 75000,
                                'product_location_id' => ['MY-WH-1'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        }
        if (str_contains($url, 'get_escrow_detail')) {
            return Http::response([
            'error' => '',
            'response' => [
                'order_income' => [
                    'escrow_amount' => 150000,
                    'currency' => 'IDR',
                ],
            ],
        ]);
        }

        return Http::response([], 404);
    });

    foreach (['MANUAL-SELL-01', 'SPMY-MANUAL-SELL-01'] as $ref) {
        $sn = str_contains($ref, 'SPMY-') ? substr($ref, 5) : $ref;
        MarketplaceChannelOrder::query()->updateOrCreate(
            [
                'channel' => MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
                'order_ref' => $sn,
            ],
            [
                'shop_ref' => '100',
                'order_status' => 'COMPLETED',
                'last_event_at' => now(),
                'first_received_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    return compact('warehouse', 'customer', 'item');
}

it('redirects flexi manual sell to prefilled sell create form', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['shopee-stock-sync', 'transactions-type-sell', 'transactions-create']);
    flexiManualSellSetup();

    $response = $this->actingAs($user)
        ->post(route('shopee.flexi.orders.create-sell'), [
            'order_ref' => 'SPMY-MANUAL-SELL-01',
            'shop_id' => 9999,
        ]);

    $response->assertRedirect(route('transactions.create', ['type' => 'sell']));

    expect(Transaction::query()->where('invoice', 'SPMY-MANUAL-SELL-01')->exists())->toBeFalse();

    $follow = $this->actingAs($user)
        ->get($response->headers->get('Location'));

    $follow->assertOk()
        ->assertSee('SPMY-MANUAL-SELL-01', false)
        ->assertSee('SKU-FLEXI-MY-S', false);
});

it('rejects duplicate invoice on flexi manual sell', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['shopee-stock-sync', 'transactions-type-sell', 'transactions-create']);
    $setup = flexiManualSellSetup();

    Transaction::factory()->create([
        'type' => Transaction::TYPE_SELL,
        'invoice' => 'SPMY-MANUAL-SELL-01',
        'sender_id' => $setup['warehouse']->id,
        'receiver_id' => $setup['customer']->id,
        'total' => -1,
        'status' => Transaction::STATUS_COMPLETED,
    ]);

    $this->actingAs($user)
        ->post(route('shopee.flexi.orders.create-sell'), [
            'order_ref' => 'MANUAL-SELL-01',
            'shop_id' => 9999,
        ])
        ->assertOk()
        ->assertSee('Invoice sudah ada di Transaksi', false)
        ->assertSee('data-testid="shopee-orders-flash-error"', false)
        ->assertDontSee('data-testid="shopee-flexi-create-sell"', false);
});