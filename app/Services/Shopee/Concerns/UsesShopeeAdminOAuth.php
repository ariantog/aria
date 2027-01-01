<?php

namespace App\Services\Shopee\Concerns;

use App\Models\Setting;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Support\ShopeeAdminOAuthStore;
use App\Support\ShopeeOAuthRedirect;

/**
 * Shop OAuth tokens for aria3 live on {@see ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG}
 * (CORENATION ADMIN). Ads and stock API clients read/sign with SHOPEE_ADMIN_*.
 */
trait UsesShopeeAdminOAuth
{
    /**
     * Legacy settings slug to migrate once when admin token is empty (upgrade path).
     */
    abstract protected function legacyOAuthSettingSlug(): string;

    /**
     * @return array<string, mixed>
     */
    protected function adminOAuthConfig(): array
    {
        return config('services.shopee_admin', []);
    }

    public function isConfigured(): bool
    {
        $config = $this->adminOAuthConfig();

        return filled($config['partner_id'] ?? null) && filled($config['partner_key'] ?? null);
    }

    public function buildAuthorizeUrl(): string
    {
        $config = $this->adminOAuthConfig();
        $redirect = (string) ($config['redirect_url'] ?? '');
        ShopeeOAuthRedirect::warnIfConsoleRejects($redirect);

        $path = '/api/v2/shop/auth_partner';
        $timestamp = time();
        $sign = $this->signAdminPublic($path, $timestamp);

        return rtrim((string) $config['base_url'], '/').$path.'?'.http_build_query([
            'partner_id' => (int) $config['partner_id'],
            'timestamp' => $timestamp,
            'sign' => $sign,
            'redirect' => $redirect,
        ]);
    }

    public function getOAuthRedirectUrl(): string
    {
        return (string) ($this->adminOAuthConfig()['redirect_url'] ?? '');
    }

    protected function signAdminPublic(string $path, int $timestamp): string
    {
        $partnerId = (string) ($this->adminOAuthConfig()['partner_id'] ?? '');
        $baseString = $partnerId.$path.$timestamp;

        return hash_hmac('sha256', $baseString, (string) ($this->adminOAuthConfig()['partner_key'] ?? ''));
    }

    protected function signAdminShop(string $path, int $timestamp, string $accessToken, int $shopId): string
    {
        $partnerId = (string) ($this->adminOAuthConfig()['partner_id'] ?? '');
        $baseString = $partnerId.$path.$timestamp.$accessToken.$shopId;

        return hash_hmac('sha256', $baseString, (string) ($this->adminOAuthConfig()['partner_key'] ?? ''));
    }

    protected function adminApiBaseUrl(): string
    {
        return rtrim((string) ($this->adminOAuthConfig()['base_url'] ?? 'https://partner.shopeemobile.com'), '/');
    }

    /**
     * @return array<string, mixed>
     */
    protected function getOAuthPayload(): array
    {
        $slug = ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG;
        $value = Setting::getValue($slug, []);

        if (is_array($value) && filled($value['access_token'] ?? null)) {
            return $value;
        }

        // A row that already holds shops (none of them mirrored to the top level yet) is never
        // replaced by the legacy single-shop row.
        $hasShops = is_array($value) && ShopeeAdminOAuthStore::shopsMap($value) !== [];

        $legacy = $hasShops ? [] : Setting::getValue($this->legacyOAuthSettingSlug(), []);
        if (is_array($legacy) && filled($legacy['access_token'] ?? null)) {
            $this->persistOAuth($legacy);

            return $legacy;
        }

        return is_array($value) ? $value : [];
    }

    /**
     * Store new tokens for one shop and keep everything else in the shared settings row.
     *
     * The row is shared with {@see ShopeeAdminOpenApiService}, which keeps every authorised shop
     * (Indonesia + FLEXI/Malaysia) under {@see ShopeeAdminOAuthStore::SHOPS_KEY}. Replacing the
     * row with one flat shop, as the ads and stock clients did after a token refresh, erased the
     * other shops' tokens: they answered "not_authorized" until someone authorised them again.
     *
     * The row is read again here, so tokens another process stored during the HTTP call survive.
     *
     * @param  array<string, mixed>  $shopTokens  access_token, refresh_token, expires_at, last_refreshed_at
     * @param  bool  $asTopLevelShop  true after a fresh authorisation: this shop becomes the one ads and stock calls use
     */
    protected function persistShopTokens(int $shopId, array $shopTokens, bool $asTopLevelShop = false): void
    {
        $stored = Setting::getValue(ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG, []);
        $merged = ShopeeAdminOAuthStore::mergeShopAuthorization(is_array($stored) ? $stored : [], $shopId, $shopTokens);

        // Ads and stock calls read the flat top-level copy, so it has to follow the shop they use.
        $topLevelShopId = (int) ($merged['shop_id'] ?? 0);
        if ($asTopLevelShop || $topLevelShopId <= 0 || $topLevelShopId === $shopId) {
            $merged['shop_id'] = $shopId;
            foreach (['access_token', 'refresh_token', 'expires_at', 'last_refreshed_at'] as $key) {
                $merged[$key] = $shopTokens[$key] ?? null;
            }
        }

        $merged['last_error'] = null;

        $this->persistOAuth($merged);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function persistOAuth(array $payload): void
    {
        Setting::query()->updateOrCreate(
            ['slug' => ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG],
            [
                'group' => 'shopee_admin',
                'name' => 'Shopee Admin OAuth',
                'value' => $payload,
            ]
        );
    }
}
