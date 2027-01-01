<?php

use App\Models\Setting;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeStockOpenApiService;
use App\Services\ShopeeAds\ShopeeAdsApiService;
use App\Support\ShopeeAdminOAuthStore;
use Illuminate\Support\Facades\Http;

/*
 * The ads, stock and admin Shopee clients share one settings row. The row holds every authorised
 * shop (Indonesia + FLEXI) under "shops"; a token refresh by any client must keep the others.
 */

beforeEach(function () {
    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 0,
    ]);
});

/**
 * Two shops: 111 (Indonesia, about to expire, mirrored at the top level) and 222 (FLEXI, valid).
 *
 * @return array<string, mixed>
 */
function sharedTokenStoreSeedTwoShops(): array
{
    $expiring = now()->addSeconds(60)->toIso8601String();
    $valid = now()->addHours(3)->toIso8601String();

    $payload = [
        'shop_id' => 111,
        'access_token' => 'id-access-old',
        'refresh_token' => 'id-refresh-old',
        'expires_at' => $expiring,
        'last_refreshed_at' => now()->subHours(4)->toIso8601String(),
        'main_account_id' => 9001,
        'shop_id_list' => [111, 222],
        'merchant_id_list' => [31],
        'shops' => [
            '111' => [
                'shop_id' => 111,
                'access_token' => 'id-access-old',
                'refresh_token' => 'id-refresh-old',
                'expires_at' => $expiring,
            ],
            '222' => [
                'shop_id' => 222,
                'access_token' => 'flexi-access',
                'refresh_token' => 'flexi-refresh',
                'expires_at' => $valid,
            ],
        ],
    ];

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        ['group' => 'shopee_admin', 'name' => 'Shopee Admin OAuth', 'value' => $payload],
    );

    return $payload;
}

function sharedTokenStoreFakeRefresh(): void
{
    Http::fake([
        'partner.shopeemobile.com/api/v2/auth/access_token/get*' => Http::response([
            'error' => '',
            'access_token' => 'id-access-new',
            'refresh_token' => 'id-refresh-new',
            'expire_in' => 14400,
        ]),
    ]);
}

/**
 * @return array<string, mixed>
 */
function sharedTokenStoreStored(): array
{
    return (array) Setting::getValue(ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG, []);
}

it('keeps the other shops when the stock client refreshes the token', function () {
    sharedTokenStoreSeedTwoShops();
    sharedTokenStoreFakeRefresh();

    expect(app(ShopeeStockOpenApiService::class)->getAccessToken())->toBe('id-access-new');

    $stored = sharedTokenStoreStored();

    expect($stored['access_token'])->toBe('id-access-new')
        ->and($stored['refresh_token'])->toBe('id-refresh-new')
        ->and($stored['shop_id'])->toBe(111)
        ->and($stored['shops']['111']['access_token'])->toBe('id-access-new')
        ->and($stored['shops']['111']['refresh_token'])->toBe('id-refresh-new')
        ->and($stored['shops']['222']['access_token'])->toBe('flexi-access')
        ->and($stored['shops']['222']['refresh_token'])->toBe('flexi-refresh')
        ->and($stored['main_account_id'])->toBe(9001)
        ->and($stored['shop_id_list'])->toBe([111, 222]);

    // The FLEXI shop still answers, and no second refresh is sent for the Indonesian shop.
    $admin = app(ShopeeAdminOpenApiService::class);
    expect($admin->getAccessToken(222))->toBe('flexi-access')
        ->and($admin->getAccessToken(111))->toBe('id-access-new')
        ->and(ShopeeAdminOAuthStore::authorizedShopIds($stored))->toBe([111, 222]);

    Http::assertSentCount(1);
});

it('keeps the other shops when the ads client refreshes the token', function () {
    sharedTokenStoreSeedTwoShops();
    sharedTokenStoreFakeRefresh();

    expect(app(ShopeeAdsApiService::class)->getAccessToken())->toBe('id-access-new');

    $stored = sharedTokenStoreStored();

    expect($stored['access_token'])->toBe('id-access-new')
        ->and($stored['shops']['111']['access_token'])->toBe('id-access-new')
        ->and($stored['shops']['222']['access_token'])->toBe('flexi-access')
        ->and($stored['shops']['222']['refresh_token'])->toBe('flexi-refresh')
        ->and($stored['main_account_id'])->toBe(9001);

    expect(app(ShopeeAdminOpenApiService::class)->getAccessToken(222))->toBe('flexi-access');

    Http::assertSentCount(1);
});

it('keeps the other shops when a shop is authorised through the stock or ads client', function (string $client) {
    sharedTokenStoreSeedTwoShops();

    Http::fake([
        'partner.shopeemobile.com/api/v2/auth/token/get*' => Http::response([
            'error' => '',
            'access_token' => 'third-access',
            'refresh_token' => 'third-refresh',
            'expire_in' => 14400,
        ]),
    ]);

    app($client)->exchangeAuthCode('good-code', 333);

    $stored = sharedTokenStoreStored();

    expect($stored['access_token'])->toBe('third-access')
        ->and($stored['shop_id'])->toBe(333)
        ->and($stored['shops']['333']['refresh_token'])->toBe('third-refresh')
        ->and($stored['shops']['111']['refresh_token'])->toBe('id-refresh-old')
        ->and($stored['shops']['222']['refresh_token'])->toBe('flexi-refresh');
})->with([
    'stock' => [ShopeeStockOpenApiService::class],
    'ads' => [ShopeeAdsApiService::class],
]);

it('does not replace a multi-shop row with a legacy single-shop row', function () {
    // Only the FLEXI shop is authorised so far and it is not the primary shop: no top-level token.
    config(['services.shopee_admin.primary_shop_id' => 111]);

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shops' => [
                    '222' => [
                        'shop_id' => 222,
                        'access_token' => 'flexi-access',
                        'refresh_token' => 'flexi-refresh',
                        'expires_at' => now()->addHours(3)->toIso8601String(),
                    ],
                ],
            ],
        ],
    );

    Setting::query()->updateOrCreate(
        ['slug' => ShopeeStockOpenApiService::LEGACY_OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_stock',
            'name' => 'Shopee Stock OAuth',
            'value' => [
                'access_token' => 'legacy-stock-token',
                'shop_id' => 55,
                'expires_at' => now()->addHour()->toIso8601String(),
            ],
        ],
    );

    app(ShopeeStockOpenApiService::class)->hasShopAuthorization();

    $stored = sharedTokenStoreStored();

    expect($stored['shops']['222']['access_token'])->toBe('flexi-access')
        ->and($stored['access_token'] ?? null)->toBeNull();
});

it('keeps tokens another process stored for another shop during an admin refresh', function () {
    sharedTokenStoreSeedTwoShops();

    // While this process waits for Shopee, another one refreshes the FLEXI shop and stores it.
    Http::fake([
        'partner.shopeemobile.com/api/v2/auth/access_token/get*' => function () {
            $row = Setting::query()->where('slug', ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG)->firstOrFail();
            $value = $row->value;
            $value['shops']['222']['access_token'] = 'flexi-access-by-other-process';
            $value['shops']['222']['refresh_token'] = 'flexi-refresh-by-other-process';
            $row->update(['value' => $value]);

            return Http::response([
                'error' => '',
                'access_token' => 'id-access-new',
                'refresh_token' => 'id-refresh-new',
                'expire_in' => 14400,
            ]);
        },
    ]);

    expect(app(ShopeeAdminOpenApiService::class)->getAccessToken(111))->toBe('id-access-new');

    $stored = sharedTokenStoreStored();

    expect($stored['shops']['111']['refresh_token'])->toBe('id-refresh-new')
        ->and($stored['shops']['222']['access_token'])->toBe('flexi-access-by-other-process')
        ->and($stored['shops']['222']['refresh_token'])->toBe('flexi-refresh-by-other-process');
});
