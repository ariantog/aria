<?php

use App\Models\Setting;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\Shopee\ShopeeStockOpenApiService;
use App\Services\TikTokShop\TikTokShopOAuthService;
use App\Support\MarketplaceOAuthRefreshLock;
use App\Support\ProcessFileLock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/*
 * One token refresh at a time per shop. A second handle on the lock file stands in for "another
 * process": flock treats two handles in one process like two processes.
 */

beforeEach(function () {
    config([
        'services.shopee_admin.partner_id' => '2053195',
        'services.shopee_admin.partner_key' => 'test-admin-partner-key',
        'services.shopee_admin.base_url' => 'https://partner.shopeemobile.com',
        'services.shopee_admin.primary_shop_id' => 0,
    ]);
});

function refreshLockSeedShopee(string $expiresAt): void
{
    Setting::query()->updateOrCreate(
        ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
        [
            'group' => 'shopee_admin',
            'name' => 'Shopee Admin OAuth',
            'value' => [
                'shop_id' => 111,
                'access_token' => 'stored-access',
                'refresh_token' => 'stored-refresh',
                'expires_at' => $expiresAt,
                'shops' => [
                    '111' => [
                        'shop_id' => 111,
                        'access_token' => 'stored-access',
                        'refresh_token' => 'stored-refresh',
                        'expires_at' => $expiresAt,
                    ],
                ],
            ],
        ],
    );
}

function refreshLockFakeShopeeRefresh(): void
{
    Http::fake([
        'partner.shopeemobile.com/api/v2/auth/access_token/get*' => Http::response([
            'error' => '',
            'access_token' => 'new-access',
            'refresh_token' => 'new-refresh',
            'expire_in' => 14400,
        ]),
    ]);
}

it('lets one holder in and tells the next one the lock is busy', function () {
    $first = ProcessFileLock::acquire('refresh-lock-test');
    $second = ProcessFileLock::acquire('refresh-lock-test');
    $other = ProcessFileLock::acquire('refresh-lock-test-other-name');

    expect($first->held())->toBeTrue()
        ->and($second->held())->toBeFalse()
        ->and($second->busy())->toBeTrue()
        ->and($other->held())->toBeTrue();

    $first->release();

    $third = ProcessFileLock::acquire('refresh-lock-test');
    expect($third->held())->toBeTrue();

    $third->release();
    $other->release();
});

it('waits for the holder only as long as asked', function () {
    $holder = ProcessFileLock::acquire('refresh-lock-wait');

    $started = microtime(true);
    $waiting = ProcessFileLock::acquire('refresh-lock-wait', 0.3);
    $waited = microtime(true) - $started;

    expect($waiting->busy())->toBeTrue()
        ->and($waited)->toBeGreaterThanOrEqual(0.3)
        ->and($waited)->toBeLessThan(2.0);

    $holder->release();
});

it('reports unavailable, not busy, when lock files cannot be written', function () {
    $file = tempnam(sys_get_temp_dir(), 'aria-not-a-folder');
    ProcessFileLock::useDirectory($file.DIRECTORY_SEPARATOR.'locks');

    $lock = ProcessFileLock::acquire('refresh-lock-unavailable');

    expect($lock->held())->toBeFalse()
        ->and($lock->busy())->toBeFalse();

    @unlink($file);
});

it('still refreshes when the lock cannot be used or stays busy', function (string $case) {
    $holder = null;
    if ($case === 'unavailable') {
        $file = tempnam(sys_get_temp_dir(), 'aria-not-a-folder');
        ProcessFileLock::useDirectory($file.DIRECTORY_SEPARATOR.'locks');
    } else {
        $holder = ProcessFileLock::acquire('oauth-refresh-busy-shop');
    }

    $calls = 0;
    $token = MarketplaceOAuthRefreshLock::run(
        'busy-shop',
        fn (): ?string => null,
        function () use (&$calls): string {
            $calls++;

            return 'refreshed';
        },
        waitSeconds: 0.0,
    );

    expect($token)->toBe('refreshed')->and($calls)->toBe(1);

    $holder?->release();
})->with(['unavailable', 'busy']);

it('uses the token another process stored while this one waited, without a second refresh', function () {
    // What a second caller finds once it gets the lock: the first caller already stored a new token.
    refreshLockSeedShopee(now()->addHours(4)->toIso8601String());
    Http::fake();

    expect(app(ShopeeAdminOpenApiService::class)->refreshAccessToken(111))->toBe('stored-access')
        ->and(app(ShopeeStockOpenApiService::class)->refreshAccessToken())->toBe('stored-access');

    Http::assertNothingSent();
});

it('refreshes an expiring Shopee token once and frees the lock', function () {
    refreshLockSeedShopee(now()->addSeconds(30)->toIso8601String());
    refreshLockFakeShopeeRefresh();

    $admin = app(ShopeeAdminOpenApiService::class);

    expect($admin->getAccessToken(111))->toBe('new-access')
        ->and($admin->getAccessToken(111))->toBe('new-access')
        ->and(app(ShopeeStockOpenApiService::class)->getAccessToken())->toBe('new-access');

    Http::assertSentCount(1);

    $lock = ProcessFileLock::acquire('oauth-refresh-shopee-111');
    expect($lock->held())->toBeTrue();
    $lock->release();
});

it('frees the lock when the token call throws', function () {
    refreshLockSeedShopee(now()->addSeconds(30)->toIso8601String());
    Http::fake(fn () => throw new ConnectionException('timed out'));

    expect(fn () => app(ShopeeAdminOpenApiService::class)->getAccessToken(111))
        ->toThrow(ConnectionException::class);

    $lock = ProcessFileLock::acquire('oauth-refresh-shopee-111');
    expect($lock->held())->toBeTrue();
    $lock->release();
});

it('does not send a second TikTok refresh when a fresh token is already stored', function () {
    Setting::query()->updateOrCreate(
        ['slug' => TikTokShopOAuthService::OAUTH_SETTING_SLUG],
        [
            'group' => 'tiktok_shop',
            'name' => 'TikTok Shop OAuth',
            'value' => [
                'access_token' => 'tiktok-stored-access',
                'refresh_token' => 'tiktok-stored-refresh',
                'expires_at' => now()->addDays(5)->toIso8601String(),
            ],
        ],
    );
    Http::fake();

    expect(app(TikTokShopOAuthService::class)->refreshAccessToken())->toBe('tiktok-stored-access');

    Http::assertNothingSent();
});
