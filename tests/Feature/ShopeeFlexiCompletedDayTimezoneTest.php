<?php

use App\Models\Setting;
use App\Services\Marketplace\ShopeeFlexiIndonesiaDomesticCompletedAt;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

it('dates a FLEXI sale by the Jakarta day when the Indonesian order completed just after midnight', function () {
    config([
        'app.timezone' => 'Asia/Jakarta',
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'k',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 100,
    ]);
    Setting::query()->updateOrCreate(['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG], [
        'group' => 'shopee_admin',
        'name' => 'Shopee Admin OAuth',
        'value' => [
            'shop_id' => 100,
            'access_token' => 'access-main',
            'refresh_token' => 'refresh-main',
            'expires_at' => now()->addHours(3)->toIso8601String(),
        ],
    ]);

    // 00:30 in Jakarta on 2 March is still 1 March in UTC.
    $completed = Carbon::parse('2027-03-02 00:30:00', 'Asia/Jakarta');
    Http::fake([
        '*get_order_detail*' => Http::response(['error' => '', 'response' => ['order_list' => [[
            'order_sn' => 'FLEXIDAY1',
            'order_status' => 'COMPLETED',
            'update_time' => $completed->timestamp,
        ]]]]),
    ]);

    expect(app(ShopeeFlexiIndonesiaDomesticCompletedAt::class)->resolveSellTransactionDateString('FLEXIDAY1'))
        ->toBe('2027-03-02');
});
