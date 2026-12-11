<?php

namespace App\Services\Marketplace;

/**
 * Extract and normalize marketplace courier / shipping agent labels for list filters.
 */
class MarketplaceShippingAgentResolver
{
    /** @var array<string, string> */
    private const LOWERCASE_CANONICAL = [
        'jne' => 'JNE',
        'jnt' => 'JNT',
        'j&t' => 'J&T',
        'spx' => 'SPX',
        'spx express' => 'SPX Express',
        'instant' => 'Instant',
        'grabexpress' => 'GrabExpress',
        'grab express' => 'GrabExpress',
        'gojek' => 'Gojek',
        'gosend' => 'GoSend',
        'anteraja' => 'AnterAja',
        'sicepat' => 'SiCepat',
        'ninja' => 'Ninja',
        'ninja van' => 'Ninja Van',
        'pos indonesia' => 'Pos Indonesia',
    ];

    /**
     * @param  array<string, mixed>  $orderRow  Shopee get_order_detail order_list[0].
     */
    public function extractFromShopeeDetail(array $orderRow): ?string
    {
        $display = $this->extractDisplayFromShopeeDetail($orderRow);
        if ($display === null) {
            return null;
        }

        return $this->normalizeForFilter($display);
    }

    /**
     * Shopee courier label for export / human display — keeps marketplace wording (e.g. SPX Instant).
     *
     * @param  array<string, mixed>  $orderRow
     */
    public function extractDisplayFromShopeeDetail(array $orderRow): ?string
    {
        $fromRow = $this->stringFromKeys($orderRow, [
            'shipping_carrier',
            'shipping_carrier_name',
            'checkout_shipping_carrier',
            'shipping_provider',
            'logistics_channel_name',
        ]);
        if ($fromRow !== null) {
            return $this->normalizeForDisplay($fromRow);
        }

        $packages = $orderRow['package_list'] ?? null;
        if (is_array($packages)) {
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                $fromPkg = $this->stringFromKeys($package, [
                    'shipping_carrier',
                    'shipping_carrier_name',
                    'logistics_channel',
                    'logistics_channel_name',
                    'shipping_provider',
                ]);
                if ($fromPkg !== null) {
                    return $this->normalizeForDisplay($fromPkg);
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload  Webhook or partial detail payload.
     */
    public function extractFromShopeeWebhook(array $payload): ?string
    {
        $data = $payload['data'] ?? null;
        if (is_array($data)) {
            $fromData = $this->stringFromKeys($data, [
                'shipping_carrier',
                'shipping_carrier_name',
            ]);
            if ($fromData !== null) {
                return $this->normalizeForFilter($fromData);
            }

            $orderDetail = $data['order_detail'] ?? null;
            if (is_array($orderDetail)) {
                $fromDetail = $this->extractFromShopeeDetail($orderDetail);
                if ($fromDetail !== null) {
                    return $fromDetail;
                }
            }
        }

        return $this->extractFromShopeePayload($payload);
    }

    /**
     * @param  array<string, mixed>  $payload  Full or partial Shopee JSON.
     */
    public function extractFromShopeePayload(array $payload): ?string
    {
        if (isset($payload['shipping_carrier']) && filled($payload['shipping_carrier'])) {
            return $this->normalizeForFilter((string) $payload['shipping_carrier']);
        }

        $orderList = $payload['response']['order_list'] ?? $payload['order_list'] ?? null;
        if (is_array($orderList) && isset($orderList[0]) && is_array($orderList[0])) {
            return $this->extractFromShopeeDetail($orderList[0]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $orderPayload  TikTok order object or wrapped API JSON.
     */
    public function extractFromTikTokDetail(array $orderPayload): ?string
    {
        $display = $this->extractDisplayFromTikTokDetail($orderPayload);
        if ($display === null) {
            return null;
        }

        return $this->normalizeForFilter($display);
    }

    /**
     * TikTok courier label for export / human display — prefers provider name over generic instant bucket.
     *
     * @param  array<string, mixed>  $orderPayload
     */
    public function extractDisplayFromTikTokDetail(array $orderPayload): ?string
    {
        $order = $this->unwrapTikTokOrder($orderPayload);
        if ($order === null) {
            return null;
        }

        foreach (['delivery_option_name', 'shipping_provider_name', 'shipping_provider'] as $key) {
            $value = $this->stringFromKeys($order, [$key]);
            if ($value !== null) {
                return $this->normalizeForDisplay($value);
            }
        }

        $deliveryOption = strtolower(trim((string) ($order['delivery_option'] ?? '')));
        $deliveryType = strtolower(trim((string) ($order['delivery_type'] ?? '')));
        if ($deliveryOption !== '' && (str_contains($deliveryOption, 'instant') || str_contains($deliveryOption, 'same_day'))) {
            return $this->normalizeForDisplay('Instant');
        }
        if ($deliveryType !== '' && (str_contains($deliveryType, 'instant') || str_contains($deliveryType, 'same_day'))) {
            return $this->normalizeForDisplay('Instant');
        }

        $providerId = trim((string) ($order['shipping_provider_id'] ?? ''));
        if ($providerId !== '') {
            return $this->normalizeForDisplay($providerId);
        }

        return null;
    }

    /**
     * Kurir column for CTS export: full marketplace label when detail payload is available.
     *
     * @param  array<string, mixed>|null  $shopeeOrderRow
     * @param  array<string, mixed>|null  $tiktokOrderRow
     */
    public function resolveKurirForExport(
        string $channel,
        ?array $shopeeOrderRow,
        ?array $tiktokOrderRow,
        ?string $storedShippingAgent,
    ): string {
        $channel = strtolower(trim($channel));

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && is_array($shopeeOrderRow)) {
            $fromDetail = $this->extractDisplayFromShopeeDetail($shopeeOrderRow);
            if (filled($fromDetail)) {
                return $fromDetail;
            }
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK && is_array($tiktokOrderRow)) {
            $fromDetail = $this->extractDisplayFromTikTokDetail($tiktokOrderRow);
            if (filled($fromDetail)) {
                return $fromDetail;
            }
        }

        return trim((string) ($storedShippingAgent ?? ''));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function extractFromChannelPayload(string $channel, array $payload): ?string
    {
        $channel = strtolower(trim($channel));

        return match ($channel) {
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE => $this->extractFromShopeeWebhook($payload)
                ?? $this->extractFromShopeePayload($payload),
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK => $this->extractFromTikTokDetail($payload),
            default => null,
        };
    }

    public function normalizeForDisplay(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');

        return $raw === '' ? null : $raw;
    }

    public function normalizeForFilter(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        if ($raw === '') {
            return null;
        }

        $lower = strtolower($raw);
        if (isset(self::LOWERCASE_CANONICAL[$lower])) {
            return self::LOWERCASE_CANONICAL[$lower];
        }

        if (preg_match('/\b(instant|sameday|same day)\b/i', $raw)) {
            return 'Instant';
        }

        if (preg_match('/\bspx\b/i', $raw)) {
            return str_contains($lower, 'express') ? 'SPX Express' : 'SPX';
        }

        if (preg_match('/\bjnt\b/i', $raw) || preg_match('/j\s*&\s*t/i', $raw)) {
            return 'JNT';
        }

        if (preg_match('/\bjne\b/i', $raw)) {
            return 'JNE';
        }

        return mb_convert_case($raw, MB_CASE_TITLE, 'UTF-8');
    }

    public function normalizeFilterParam(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return $this->normalizeForFilter($value);
    }

    public function isInstantOrSameDay(?string $raw): bool
    {
        if ($raw === null || trim($raw) === '') {
            return false;
        }

        if ($this->normalizeForFilter($raw) === 'Instant') {
            return true;
        }

        return (bool) preg_match('/\b(instant|sameday|same day)\b/i', $raw);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $keys
     */
    private function stringFromKeys(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (! array_key_exists($key, $row)) {
                continue;
            }
            $value = $row[$key];
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            if (is_numeric($value) && (string) $value !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function unwrapTikTokOrder(array $payload): ?array
    {
        if (isset($payload['data']['orders'][0]) && is_array($payload['data']['orders'][0])) {
            return $payload['data']['orders'][0];
        }

        if (isset($payload['data']['order']) && is_array($payload['data']['order'])) {
            return $payload['data']['order'];
        }

        if (isset($payload['orders'][0]) && is_array($payload['orders'][0])) {
            return $payload['orders'][0];
        }

        if ($this->looksLikeTikTokOrderRow($payload)) {
            return $payload;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function looksLikeTikTokOrderRow(array $row): bool
    {
        foreach (['id', 'order_id', 'shipping_provider', 'shipping_provider_name', 'delivery_option'] as $key) {
            if (array_key_exists($key, $row)) {
                return true;
            }
        }

        return false;
    }
}