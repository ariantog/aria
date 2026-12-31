<?php

namespace App\Services\Marketplace;

use App\Services\TikTokShop\TikTokShopOpenApiService;

/**
 * Human-readable payment method from Shopee order_list rows, TikTok order detail, or webhook data slices.
 */
class MarketplaceChannelOrderPaymentMethodResolver
{
    /** @var list<string> */
    private const STRING_KEYS = [
        'payment_method',
        'payment_method_name',
        'method_pay',
        'pay_method',
        'buyer_payment_method',
    ];

    public function __construct(
        private TikTokShopOpenApiService $tikTokOpenApi,
        private MarketplaceWebhookStatusPresenter $statusPresenter,
    ) {}

    /**
     * @param  array<string, mixed>|null  $orderRow  Shopee get_order_detail order_list[0]
     */
    public function fromShopeeOrderRow(?array $orderRow): ?string
    {
        if (! is_array($orderRow)) {
            return null;
        }

        $bags = [$orderRow];
        if (is_array($orderRow['payment_info'] ?? null)) {
            $bags[] = $orderRow['payment_info'];
        }
        if (is_array($orderRow['buyer_payment_info'] ?? null)) {
            $bags[] = $orderRow['buyer_payment_info'];
        }

        $method = $this->firstStringFromBags($bags);
        if ($method !== null) {
            return $this->normalizeDisplay($method);
        }

        if ($this->rowIndicatesCod($orderRow)) {
            return 'COD';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $apiResponse  TikTok get_order_detail body
     */
    public function fromTikTokApiResponse(?array $apiResponse): ?string
    {
        return $this->fromTikTokOrderRow($this->tikTokOpenApi->extractFirstOrder($apiResponse));
    }

    /**
     * @param  array<string, mixed>|null  $orderRow  TikTok order object
     */
    public function fromTikTokOrderRow(?array $orderRow): ?string
    {
        if (! is_array($orderRow)) {
            return null;
        }

        $bags = [$orderRow];
        if (is_array($orderRow['payment'] ?? null)) {
            $bags[] = $orderRow['payment'];
        }

        $method = $this->firstStringFromBags($bags);
        if ($method !== null) {
            return $this->normalizeDisplay($method, MarketplaceWebhookRecorder::CHANNEL_TIKTOK);
        }

        if ($this->rowIndicatesCod($orderRow)) {
            return 'COD';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data  Webhook {@code data} object
     */
    public function fromWebhookData(string $channel, array $data): ?string
    {
        $method = $this->firstStringFromBags([$data]);
        if ($method !== null) {
            return $this->normalizeDisplay($method, strtolower($channel));
        }

        if ($this->statusPresenter->isCodWebhookPayload($channel, ['data' => $data])) {
            return 'COD';
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $bags
     */
    private function firstStringFromBags(array $bags): ?string
    {
        foreach ($bags as $bag) {
            foreach (self::STRING_KEYS as $key) {
                if (! isset($bag[$key]) || $bag[$key] === '' || $bag[$key] === null) {
                    continue;
                }

                $value = trim((string) $bag[$key]);
                if ($value !== '' && $value !== '0') {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function rowIndicatesCod(array $row): bool
    {
        if (! empty($row['cod']) || ! empty($row['is_cod'])) {
            return true;
        }

        foreach (['payment_info', 'buyer_payment_info'] as $nestedKey) {
            $nested = $row[$nestedKey] ?? null;
            if (is_array($nested) && (! empty($nested['cod']) || ! empty($nested['is_cod']))) {
                return true;
            }
        }

        return false;
    }

    private function normalizeDisplay(string $method, ?string $channel = null): string
    {
        $trimmed = trim($method);
        if ($trimmed === '') {
            return $trimmed;
        }

        $upper = strtoupper($trimmed);
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK && $upper === '5') {
            return 'COD';
        }

        return mb_strlen($trimmed) > 64 ? mb_substr($trimmed, 0, 64) : $trimmed;
    }
}