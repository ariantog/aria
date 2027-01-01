<?php

namespace App\Services\Shopee;

use App\Support\MarketplaceOAuthRefreshLock;
use App\Support\ShopeeOAuthExpiry;
use App\Support\ShopeeOAuthRedirect;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Shopee Open Platform v2 client for warehouse stock / product shop APIs.
 *
 * On aria3, OAuth + signing use CORENATION ADMIN ({@see ShopeeAdminOpenApiService}), same as ads / omnichannel.
 */
class ShopeeStockOpenApiService
{
    use Concerns\UsesShopeeAdminOAuth;

    public const LEGACY_OAUTH_SETTING_SLUG = 'shopee_stock_oauth';

    public const OAUTH_SETTING_SLUG = ShopeeAdminOpenApiService::OAUTH_SETTING_SLUG;

    protected function legacyOAuthSettingSlug(): string
    {
        return self::LEGACY_OAUTH_SETTING_SLUG;
    }

    public function hasShopAuthorization(): bool
    {
        $oauth = $this->getOAuthPayload();

        return filled($oauth['shop_id'] ?? null)
            && (filled($oauth['access_token'] ?? null) || filled($oauth['refresh_token'] ?? null));
    }

    /**
     * @return array<string, mixed>
     */
    public function getConnectionStatus(): array
    {
        $oauth = $this->getOAuthPayload();
        $expiresAt = ShopeeOAuthExpiry::accessExpiresAt($oauth);

        return [
            'configured' => $this->isConfigured(),
            'has_token' => filled($oauth['access_token'] ?? null) || filled($oauth['refresh_token'] ?? null),
            'shop_id' => $oauth['shop_id'] ?? null,
            'expires_at' => $expiresAt?->toIso8601String(),
            'expires_in_minutes' => $expiresAt ? (int) now()->diffInMinutes($expiresAt, false) : null,
            'is_expired' => ShopeeOAuthExpiry::requiresReauthorization($oauth),
            'can_refresh' => filled($oauth['refresh_token'] ?? null) && (int) ($oauth['shop_id'] ?? 0) > 0,
            'last_error' => $oauth['last_error'] ?? null,
            'redirect_url' => $this->getOAuthRedirectUrl(),
            'redirect_url_recommended' => ShopeeOAuthRedirect::defaultAdminCallbackUrl(),
            'redirect_url_console_rejected' => ShopeeOAuthRedirect::consoleRejects($this->getOAuthRedirectUrl()),
        ];
    }

    public function getLastOAuthError(): ?string
    {
        $oauth = $this->getOAuthPayload();

        return isset($oauth['last_error']) ? (string) $oauth['last_error'] : null;
    }

    public function formatOAuthErrorForUser(?string $detail): ?string
    {
        if ($detail === null || $detail === '') {
            return null;
        }

        if (str_contains($detail, 'source_ip_undeclared')) {
            if (preg_match('/Request Source IP \(([^)]+)\)/', $detail, $matches)) {
                return 'IP server ('.$matches[1].') belum di-whitelist di app CORENATION ADMIN. Shopee Open Platform → CORENATION ADMIN → IP Address Whitelist, lalu Authorize lagi.';
            }

            return 'IP server belum di-whitelist di app CORENATION ADMIN. Tambahkan outbound IP Aria di Open Platform, lalu authorize ulang.';
        }

        if (str_contains(strtolower($detail), 'invalid_partner_id')) {
            return $detail.' — Periksa SHOPEE_ADMIN_PARTNER_ID / SHOPEE_ADMIN_REDIRECT_URL = route callback CORENATION ADMIN di APP_URL (/shopee-admin/oauth/callback; tanpa "bot" atau ".php").';
        }

        return $detail;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function exchangeAuthCode(string $code, int $shopId): ?array
    {
        $path = '/api/v2/auth/token/get';
        $timestamp = time();
        $body = [
            'code' => $code,
            'shop_id' => $shopId,
            'partner_id' => (int) ($this->adminOAuthConfig()['partner_id'] ?? 0),
        ];

        $response = $this->postPublic($path, $timestamp, $body);

        $data = $this->parseShopeeResponse($response, 'Shopee stock token exchange');
        if ($data === null) {
            return null;
        }

        $payload = $data['response'] ?? $data;

        if (! isset($payload['access_token'])) {
            $this->recordOAuthError('Token exchange missing access_token: '.json_encode($data));

            return null;
        }

        $this->persistShopTokens($shopId, [
            'access_token' => $payload['access_token'],
            'refresh_token' => $payload['refresh_token'] ?? null,
            'expires_at' => now()->addSeconds(ShopeeOAuthExpiry::expireInSecondsFromPayload($payload))->toIso8601String(),
            'last_refreshed_at' => now()->toIso8601String(),
        ], asTopLevelShop: true);

        return $payload;
    }

    /**
     * New access token for the shop ads and stock calls use. Shares the lock with the admin client,
     * which refreshes the same tokens ({@see MarketplaceOAuthRefreshLock}).
     */
    public function refreshAccessToken(): ?string
    {
        $shopId = (int) ($this->getOAuthPayload()['shop_id'] ?? 0);

        return MarketplaceOAuthRefreshLock::run(
            'shopee-'.$shopId,
            function (): ?string {
                $oauth = $this->getOAuthPayload();
                $token = $oauth['access_token'] ?? null;

                return $token && ! ShopeeOAuthExpiry::shouldRefreshAccessToken($oauth) ? (string) $token : null;
            },
            fn (): ?string => $this->requestTokenRefresh(),
        );
    }

    private function requestTokenRefresh(): ?string
    {
        $oauth = $this->getOAuthPayload();
        $refreshToken = $oauth['refresh_token'] ?? null;
        $shopId = (int) ($oauth['shop_id'] ?? 0);

        if (! $refreshToken || $shopId <= 0) {
            return null;
        }

        $path = '/api/v2/auth/access_token/get';
        $timestamp = time();
        $body = [
            'refresh_token' => $refreshToken,
            'shop_id' => $shopId,
            'partner_id' => (int) ($this->adminOAuthConfig()['partner_id'] ?? 0),
        ];

        $response = $this->postPublic($path, $timestamp, $body);

        $data = $this->parseShopeeResponse($response, 'Shopee stock token refresh');
        if ($data === null) {
            return null;
        }

        $payload = $data['response'] ?? $data;

        if (! isset($payload['access_token'])) {
            $this->recordOAuthError('Refresh missing access_token: '.json_encode($data));

            return null;
        }

        $this->persistShopTokens($shopId, [
            'access_token' => $payload['access_token'],
            'refresh_token' => $payload['refresh_token'] ?? $refreshToken,
            'expires_at' => now()->addSeconds(ShopeeOAuthExpiry::expireInSecondsFromPayload($payload))->toIso8601String(),
            'last_refreshed_at' => now()->toIso8601String(),
        ]);

        return $payload['access_token'];
    }

    public function getAccessToken(): ?string
    {
        $oauth = $this->getOAuthPayload();
        $token = $oauth['access_token'] ?? null;

        if ($token && ! ShopeeOAuthExpiry::shouldRefreshAccessToken($oauth)) {
            return $token;
        }

        return $this->refreshAccessToken();
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, list<string>>  $repeatedQuery  e.g. item_status => ['NORMAL','UNLIST']
     */
    public function shopApiGet(string $path, array $query = [], array $repeatedQuery = []): Response
    {
        return $this->shopRequest('get', $path, $query, [], $repeatedQuery);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOrderDetail(string $orderSn, string $optionalFields = 'order_status,item_list,total_amount'): ?array
    {
        $orderSn = trim($orderSn);
        if ($orderSn === '') {
            return null;
        }

        $response = $this->shopApiGet('/api/v2/order/get_order_detail', [
            'order_sn_list' => $orderSn,
            'response_optional_fields' => $optionalFields,
        ]);

        return $this->decodeShopResponse($response, 'get_order_detail');
    }

    /**
     * Signed GET URL for Http::pool (each call gets a fresh timestamp/sign).
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, list<string>>  $repeatedQuery
     */
    public function signedShopGetUrl(string $path, array $query = [], array $repeatedQuery = []): ?string
    {
        $token = $this->getAccessToken();
        $oauth = $this->getOAuthPayload();
        $shopId = (int) ($oauth['shop_id'] ?? 0);

        if (! $token || $shopId <= 0) {
            return null;
        }

        $timestamp = time();
        $sign = $this->signAdminShop($path, $timestamp, $token, $shopId);

        $baseQuery = [
            'partner_id' => (int) ($this->adminOAuthConfig()['partner_id'] ?? 0),
            'timestamp' => $timestamp,
            'access_token' => $token,
            'shop_id' => $shopId,
            'sign' => $sign,
        ];

        $url = $this->adminApiBaseUrl().$path;
        if ($repeatedQuery === []) {
            return $url.'?'.http_build_query(array_merge($baseQuery, $query));
        }

        return $url.'?'.$this->encodeShopQuery(array_merge($baseQuery, $query), $repeatedQuery);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function shopApiPost(string $path, array $body = []): Response
    {
        return $this->shopRequest('post', $path, [], $body, []);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function decodeShopResponse(Response $response, string $context): ?array
    {
        return $this->parseShopeeResponse($response, $context);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $body
     * @param  array<string, list<string>>  $repeatedQuery
     */
    private function shopRequest(
        string $method,
        string $path,
        array $query = [],
        array $body = [],
        array $repeatedQuery = [],
    ): Response {
        $token = $this->getAccessToken();
        $oauth = $this->getOAuthPayload();
        $shopId = (int) ($oauth['shop_id'] ?? 0);

        if (! $token || $shopId <= 0) {
            return new Response(new \GuzzleHttp\Psr7\Response(401, [], '{"error":"not_authorized"}'));
        }

        $timestamp = time();
        $sign = $this->signAdminShop($path, $timestamp, $token, $shopId);

        $baseQuery = [
            'partner_id' => (int) ($this->adminOAuthConfig()['partner_id'] ?? 0),
            'timestamp' => $timestamp,
            'access_token' => $token,
            'shop_id' => $shopId,
            'sign' => $sign,
        ];

        $url = $this->adminApiBaseUrl().$path;
        $request = Http::timeout(30);

        if ($method === 'get') {
            if ($repeatedQuery === []) {
                return $request->get($url, array_merge($baseQuery, $query));
            }

            return $request->get($url.'?'.$this->encodeShopQuery(array_merge($baseQuery, $query), $repeatedQuery));
        }

        return $request->asJson()->post($url.'?'.http_build_query($baseQuery), $body);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, list<string>>  $repeatedQuery
     */
    private function encodeShopQuery(array $query, array $repeatedQuery): string
    {
        $parts = [];
        foreach ($query as $key => $value) {
            if (is_array($value)) {
                continue;
            }
            $parts[] = rawurlencode((string) $key).'='.rawurlencode((string) $value);
        }

        foreach ($repeatedQuery as $key => $values) {
            foreach ($values as $value) {
                $parts[] = rawurlencode((string) $key).'='.rawurlencode((string) $value);
            }
        }

        return implode('&', $parts);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function postPublic(string $path, int $timestamp, array $body): Response
    {
        $sign = $this->signAdminPublic($path, $timestamp);
        $url = $this->adminApiBaseUrl().$path;

        return Http::timeout(30)->asJson()->post($url.'?'.http_build_query([
            'partner_id' => (int) ($this->adminOAuthConfig()['partner_id'] ?? 0),
            'timestamp' => $timestamp,
            'sign' => $sign,
        ]), $body);
    }

    private function recordOAuthError(string $message): void
    {
        $oauth = $this->getOAuthPayload();
        $oauth['last_error'] = $message;
        $this->persistOAuth($oauth);
        Log::error('Shopee Stock OAuth error: '.$message);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseShopeeResponse(Response $response, string $context): ?array
    {
        if (! $response->successful()) {
            $this->recordOAuthError($context.' failed (HTTP '.$response->status().'): '.$response->body());

            return null;
        }

        $data = $response->json();
        if (! is_array($data)) {
            $this->recordOAuthError($context.' returned invalid JSON: '.$response->body());

            return null;
        }

        if (isset($data[0]) && is_array($data[0]) && array_key_exists('error', $data[0])) {
            $data = $data[0];
        }

        $error = trim((string) ($data['error'] ?? ''));
        if ($error !== '') {
            $message = trim((string) ($data['message'] ?? ''));
            $detail = $message !== '' ? "{$error} — {$message}" : $error;
            $requestId = trim((string) ($data['request_id'] ?? ''));
            if ($requestId !== '') {
                $detail .= " (request_id: {$requestId})";
            }
            $this->recordOAuthError($context.' Shopee API error: '.$detail);

            return null;
        }

        $this->clearOAuthLastError();

        return $data;
    }

    private function clearOAuthLastError(): void
    {
        $oauth = $this->getOAuthPayload();
        if (! array_key_exists('last_error', $oauth) || $oauth['last_error'] === null || $oauth['last_error'] === '') {
            return;
        }

        $oauth['last_error'] = null;
        $this->persistOAuth($oauth);
    }
}
