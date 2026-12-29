<?php

use App\Models\MarketplaceChannelOrder;
use App\Models\Omnichannel;
use App\Models\Setting;
use App\Models\User;
use App\Services\Marketplace\OmnichannelAwbPdfStorage;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Permission::findOrCreate(Omnichannel::getPermissions()['orders'], 'web');

    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
        'services.shopee_admin.shipping_document_type' => 'NORMAL_AIR_WAYBILL',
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

it('reloads stored awb from marketplace without recording a new print', function () {
    if (! Schema::hasColumn('marketplace_channel_orders', 'awb_stored_path')) {
        $this->markTestSkipped('awb_stored_path column required');
    }

    Storage::fake(OmnichannelAwbPdfStorage::DISK);

    $user = User::factory()->create();
    $user->givePermissionTo(Omnichannel::getPermissions()['orders']);

    $orderSn = 'AWB-RELOAD-001';
    $readyAt = now()->subHour();

    MarketplaceChannelOrder::query()->create([
        'channel' => 'shopee',
        'order_ref' => $orderSn,
        'shop_ref' => '100',
        'order_status' => 'READY_TO_SHIP',
        'last_event_at' => now(),
        'first_received_at' => now(),
        'awb_document_ready_at' => $readyAt,
    ]);

    $storage = app(OmnichannelAwbPdfStorage::class);
    $storage->store('shopee', $orderSn, '%PDF-1.4-old-cache');

    $order = MarketplaceChannelOrder::query()->where('order_ref', $orderSn)->firstOrFail();
    $printedAt = now()->subMinutes(30);
    $order->awb_printed_at = $printedAt;
    $order->awb_printed_by = $user->id;
    $order->save();

    Http::fake([
        'partner.shopeemobile.com/api/v2/logistics/get_shipping_document_parameter*' => Http::response([
            'error' => '',
            'response' => ['result_list' => []],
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
            '%PDF-1.4-refreshed-from-api',
            200,
            ['Content-Type' => 'application/pdf'],
        ),
    ]);

    $this->actingAs($user)->post(route('omnichannel.orders.reload-awb', [
        'channel' => 'shopee',
        'orderRef' => $orderSn,
    ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $order->refresh();
    expect($order->awb_stored_path)->not->toBeNull()
        ->and($order->awb_stored_at)->not->toBeNull()
        ->and($order->awb_printed_at?->toDateTimeString())->toBe($printedAt->toDateTimeString())
        ->and(Storage::disk(OmnichannelAwbPdfStorage::DISK)->get((string) $order->awb_stored_path))
        ->toBe('%PDF-1.4-refreshed-from-api');
});