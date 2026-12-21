<?php

namespace App\Services\Marketplace;

/**
 * Extract and normalize marketplace courier / shipping agent labels for list filters.
 */
class MarketplaceShippingAgentResolver
{
    public function __construct(
        private OmnichannelKurirShippingAgentCanonical $kurirCanonical,
    ) {}
    /** @var list<string> */
    private const GENERIC_SERVICE_TOKENS = [
        'reguler', 'regular', 'reg', 'standar', 'standard', 'economy', 'ekonomis', 'eco',
        'hemat', 'yes', 'kargo', 'cargo',
    ];

    /** @var list<string> */
    private const INCOMPLETE_STORED_LABELS = [
        'reguler', 'regular', 'instant', 'jne', 'jnt', 'j&t', 'spx', 'anteraja', 'sicepat', 'ninja', 'idx', 'jtr', 'paxel',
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
        $allocated = $this->firstShopeeAllocatedCarrier($orderRow);
        if ($allocated !== null) {
            return $this->normalizeForDisplay($allocated);
        }

        $checkout = $this->stringFromKeys($orderRow, [
            'shipping_carrier',
            'shipping_carrier_name',
            'checkout_shipping_carrier',
            'shipping_provider',
            'logistics_channel_name',
        ]);
        if ($checkout === null) {
            return null;
        }

        if ($this->isShopeeCheckoutPlaceholder($checkout)) {
            $service = $this->shopeeCheckoutServiceHint($checkout);

            return $this->normalizeForDisplay($service.' (Belum alokasi)');
        }

        return $this->normalizeForDisplay($checkout);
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
     * TikTok courier label — combines shipping_provider with delivery_option_name when needed.
     *
     * @param  array<string, mixed>  $orderPayload
     */
    public function extractDisplayFromTikTokDetail(array $orderPayload): ?string
    {
        $order = $this->unwrapTikTokOrder($orderPayload);
        if ($order === null) {
            return null;
        }

        $provider = $this->stringFromKeys($order, ['shipping_provider_name', 'shipping_provider']);
        $option = $this->stringFromKeys($order, ['delivery_option_name']);

        if ($provider === null) {
            $provider = $this->tikTokProviderFromPackages($order);
        }

        $composed = $this->composeProviderAndOption($provider, $option);
        if ($composed !== null) {
            return $this->normalizeForDisplay($composed);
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

        if (str_contains(strtolower($raw), 'belum alokasi')) {
            return $this->kurirCanonical->canonicalLabel($this->titleCaseCourierLabel($raw));
        }

        $parsed = $this->parseCourierParts($raw);
        if ($parsed['carrier'] === 'SPX Instant / Sameday') {
            return $this->kurirCanonical->canonicalLabel('SPX Instant / Sameday');
        }

        if ($parsed['carrier'] !== null && $parsed['service'] !== null) {
            return $this->kurirCanonical->canonicalLabel(
                $this->titleCaseCourierLabel($parsed['carrier'].' '.$parsed['service']),
            );
        }

        if ($parsed['carrier'] !== null) {
            return $this->kurirCanonical->canonicalLabel($this->titleCaseCourierLabel($parsed['carrier']));
        }

        if ($this->looksLikeCompleteOpsLabel($raw)) {
            return $this->kurirCanonical->canonicalLabel($this->titleCaseCourierLabel($raw));
        }

        if ($parsed['service'] !== null && $this->isGenericServiceToken($parsed['service'])) {
            return $this->kurirCanonical->canonicalLabel($this->titleCaseCourierLabel($parsed['service']));
        }

        return $this->kurirCanonical->canonicalLabel($this->titleCaseCourierLabel($raw));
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

        $lower = strtolower($raw);
        if (str_contains($lower, 'instant') || str_contains($lower, 'sameday') || str_contains($lower, 'same day')) {
            return true;
        }

        return $this->normalizeForFilter($raw) === 'Instant';
    }

    public function storedLabelLooksIncomplete(?string $label): bool
    {
        $trimmed = strtolower(trim((string) $label));
        if ($trimmed === '') {
            return true;
        }

        if (in_array($trimmed, self::INCOMPLETE_STORED_LABELS, true)) {
            return true;
        }

        return $this->labelCompletenessScore($label) <= 1;
    }

    public function shouldReplaceStoredAgent(?string $existing, ?string $candidate): bool
    {
        $existing = trim((string) $existing);
        $candidate = trim((string) $candidate);
        if ($candidate === '') {
            return false;
        }

        if ($existing === '') {
            return true;
        }

        if (strcasecmp($existing, $candidate) === 0) {
            return false;
        }

        $existingScore = $this->labelCompletenessScore($existing);
        $candidateScore = $this->labelCompletenessScore($candidate);

        if ($candidateScore > $existingScore) {
            return true;
        }

        return $this->storedLabelLooksIncomplete($existing) && $candidateScore >= 2;
    }

    public function labelCompletenessScore(?string $label): int
    {
        $label = trim((string) $label);
        if ($label === '') {
            return 0;
        }

        $lower = strtolower($label);
        if (in_array($lower, self::INCOMPLETE_STORED_LABELS, true)) {
            return 1;
        }

        if ($this->looksLikeCompleteOpsLabel($label)) {
            return 3;
        }

        $parts = preg_split('/\s+/u', $label) ?: [];
        if (count($parts) >= 2) {
            return 3;
        }

        return 2;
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

    /**
     * @param  array<string, mixed>  $orderRow
     */
    private function firstShopeeAllocatedCarrier(array $orderRow): ?string
    {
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
                if ($fromPkg !== null && ! $this->isShopeeCheckoutPlaceholder($fromPkg)) {
                    return $fromPkg;
                }
            }
        }

        $fromRow = $this->stringFromKeys($orderRow, [
            'shipping_carrier',
            'shipping_carrier_name',
            'logistics_channel_name',
            'shipping_provider',
        ]);
        if ($fromRow !== null && ! $this->isShopeeCheckoutPlaceholder($fromRow)) {
            return $fromRow;
        }

        return null;
    }

    private function isShopeeCheckoutPlaceholder(string $raw): bool
    {
        $lower = strtolower(trim($raw));
        if ($lower === '') {
            return true;
        }

        if (str_contains($lower, 'cashless') || str_contains($lower, 'belum alokasi')) {
            return true;
        }

        if (preg_match('/^(reguler|hemat kargo|hemat|instant|same day|sameday|eco|economy)(\s|\(|$)/i', $raw)) {
            return ! preg_match('/\b(jne|jnt|j&t|spx|sicepat|anteraja|ninja|paxel|idx|jtr|gosend|grab)\b/i', $raw);
        }

        return false;
    }

    private function shopeeCheckoutServiceHint(string $checkout): string
    {
        $lower = strtolower($checkout);
        if (str_contains($lower, 'instant') || str_contains($lower, 'same day') || str_contains($lower, 'sameday')) {
            return 'Instant';
        }
        if (str_contains($lower, 'hemat') || str_contains($lower, 'economy') || str_contains($lower, 'eco')) {
            return 'Hemat';
        }

        return 'Reguler';
    }

    /**
     * @param  array<string, mixed>  $order
     */
    private function tikTokProviderFromPackages(array $order): ?string
    {
        $packages = $order['packages'] ?? null;
        if (! is_array($packages)) {
            return null;
        }

        foreach ($packages as $package) {
            if (! is_array($package)) {
                continue;
            }
            $provider = $this->stringFromKeys($package, [
                'shipping_provider_name',
                'shipping_provider',
            ]);
            if ($provider !== null) {
                return $provider;
            }
        }

        return null;
    }

    private function composeProviderAndOption(?string $provider, ?string $option): ?string
    {
        $provider = $provider !== null ? trim($provider) : '';
        $option = $option !== null ? trim($option) : '';

        if ($provider !== '' && $this->looksLikeCompleteOpsLabel($provider)) {
            return $provider;
        }

        if ($provider !== '' && $option !== '' && $this->isGenericServiceToken($option)) {
            $carrier = $this->parseCourierParts($provider)['carrier'] ?? $provider;

            return trim($carrier.' '.$option);
        }

        if ($provider !== '') {
            return $provider;
        }

        if ($option !== '' && ! $this->isGenericServiceToken($option)) {
            return $option;
        }

        if ($option !== '' && $this->isGenericServiceToken($option)) {
            return $option;
        }

        return null;
    }

    private function isGenericServiceToken(string $token): bool
    {
        $lower = strtolower(trim($token));

        return in_array($lower, self::GENERIC_SERVICE_TOKENS, true);
    }

    /**
     * @return array{carrier: ?string, service: ?string}
     */
    private function parseCourierParts(string $raw): array
    {
        $raw = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
        $lower = strtolower($raw);

        $carrier = null;
        $service = null;

        $patterns = [
            '/\bj\s*&\s*t\s+express\s+hemat\b/i' => ['J&T Express Hemat', null],
            '/\bj\s*&\s*t\s+cargo\b/i' => ['J&T Cargo', null],
            '/\bj\s*&\s*t\s+express\b/i' => ['J&T Express', null],
            '/\bspx\s+instant(?:\s*\/\s*sameday)?\b/i' => ['SPX Instant / Sameday', null],
            '/\bspx\s+express\b/i' => ['SPX Express', null],
            '/\bspx\b/i' => ['SPX', null],
            '/\banteraja\s+sameday\b/i' => ['Anteraja Sameday', null],
            '/\banteraja\s+economy\b/i' => ['Anteraja Economy', null],
            '/\banteraja\s+reg(?:uler)?\b/i' => ['Anteraja Reguler', null],
            '/\banteraja\b/i' => ['Anteraja', null],
            '/\bsicepat\s+ekonomis\b/i' => ['SiCepat Ekonomis', null],
            '/\bsicepat\s+reg(?:uler)?\b/i' => ['SiCepat Reg', null],
            '/\bsicepat\b/i' => ['SiCepat', null],
            '/\bjne\s+expres(?:s)?\b/i' => ['JNE Express', null],
            '/\bjne\s+reg(?:ular|uler)?\b/i' => ['JNE Reguler', null],
            '/\bjne\s+yes\b/i' => ['JNE YES', null],
            '/\bjne\s+cargo\b/i' => ['JNE Cargo', null],
            '/\bjne\b/i' => ['JNE', null],
            '/\bj\s*&\s*t\s+reg(?:ular|uler)?\b/i' => ['J&T Reguler', null],
            '/\bjnt\s+reg(?:ular|uler)?\b/i' => ['J&T Reguler', null],
            '/\bjnt\s+express\b/i' => ['J&T Express', null],
            '/\bjnt\s+cargo\b/i' => ['J&T Cargo', null],
            '/\bjnt\b/i' => ['JNT', null],
            '/\bgrabexpress\s+instant\b/i' => ['GrabExpress Instant', null],
            '/\bgosend\s+instant\b/i' => ['GoSend Instant', null],
            '/\bpaxel\b/i' => ['Paxel', null],
            '/\bidx\b/i' => ['IDX', null],
            '/\bjtr\b/i' => ['JTR', null],
            '/\bninja\s+van\b/i' => ['Ninja Van', null],
        ];

        foreach ($patterns as $pattern => [$carrierLabel, $serviceLabel]) {
            if (preg_match($pattern, $raw)) {
                $carrier = $carrierLabel;
                $service = $serviceLabel;
                break;
            }
        }

        if ($carrier === null) {
            foreach (['instant', 'sameday', 'same day'] as $instantToken) {
                if (str_contains($lower, $instantToken)) {
                    $carrier = 'Instant';
                    break;
                }
            }
        }

        if ($service === null) {
            foreach (['reguler', 'regular', 'cargo', 'ekonomis', 'economy', 'hemat', 'expres', 'express', 'sameday', 'instant'] as $token) {
                if (preg_match('/\b'.preg_quote($token, '/').'\b/i', $lower)) {
                    $service = $this->titleCaseServiceToken($token);
                    break;
                }
            }
        }

        if ($carrier !== null && $service !== null
            && str_contains(strtolower($carrier), strtolower($service))) {
            $service = null;
        }

        return ['carrier' => $carrier, 'service' => $service];
    }

    private function looksLikeCompleteOpsLabel(string $raw): bool
    {
        $lower = strtolower(trim($raw));
        if ($lower === '') {
            return false;
        }

        if (str_contains($lower, 'belum alokasi')) {
            return true;
        }

        $needles = [
            'j&t cargo', 'j&t express', 'spx instant', 'anteraja sameday', 'anteraja economy',
            'sicepat ekonomis', 'jne express', 'jne reguler', 'j&t reguler',
            'grabexpress', 'gosend', 'ninja van', 'paxel', '/ sameday',
        ];
        foreach ($needles as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function titleCaseServiceToken(string $token): string
    {
        $lower = strtolower(trim($token));
        if ($lower === 'sameday' || $lower === 'same day') {
            return 'Sameday';
        }
        if ($lower === 'instant') {
            return 'Instant';
        }
        if ($lower === 'expres') {
            return 'Expres';
        }
        if ($lower === 'reg' || $lower === 'regular') {
            return 'Reguler';
        }

        return mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8');
    }

    private function titleCaseCourierLabel(string $label): string
    {
        $replacements = [
            'j&t' => 'J&T',
            'jne' => 'JNE',
            'jnt' => 'JNT',
            'spx' => 'SPX',
            'sicepat' => 'SiCepat',
            'gosend' => 'GoSend',
            'grabexpress' => 'GrabExpress',
            'idx' => 'IDX',
            'jtr' => 'JTR',
            'paxel' => 'Paxel',
        ];
        $out = mb_convert_case($label, MB_CASE_TITLE, 'UTF-8');
        foreach ($replacements as $from => $to) {
            $out = (string) preg_replace('/\b'.preg_quote(ucfirst($from), '/').'\b/i', $to, $out);
        }

        $out = (string) preg_replace('/\bJ&T Express Hemat\b/i', 'J&T Express Hemat', $out);
        $out = (string) preg_replace('/\bSpx\b/', 'SPX', $out);

        return trim($out);
    }
}