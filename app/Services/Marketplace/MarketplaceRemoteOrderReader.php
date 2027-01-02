<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use Carbon\CarbonImmutable;

/**
 * What the marketplace itself says about one order right now: its status, and when the courier took the
 * parcel. Reads only, saves nothing.
 */
class MarketplaceRemoteOrderReader
{
    public const NO_ANSWER = ['answered' => false, 'status' => null, 'tiktok_order' => null, 'picked_up_at' => null];

    /** Unix times that exist only once the courier has (had) the parcel. Shopee gives its one only when asked. */
    private const PICKUP_TIME_KEYS = [
        MarketplaceWebhookRecorder::CHANNEL_SHOPEE => ['pickup_done_time'],
        MarketplaceWebhookRecorder::CHANNEL_TIKTOK => ['collection_time', 'delivery_time'],
    ];

    public function __construct(
        private ShopeeAdminOpenApiService $shopeeAdmin,
        private TikTokShopOpenApiService $tikTokShop,
    ) {}

    /**
     * @return array{answered: bool, status: ?string, tiktok_order: ?array<string, mixed>, picked_up_at: ?CarbonImmutable}
     *
     * @throws \Throwable The marketplace could not be reached
     */
    public function read(MarketplaceChannelOrder $order): array
    {
        $channel = strtolower((string) $order->channel);
        $row = match ($channel) {
            MarketplaceWebhookRecorder::CHANNEL_SHOPEE => $this->shopeeRow($order),
            MarketplaceWebhookRecorder::CHANNEL_TIKTOK => $this->tikTokRow($order),
            default => null,
        };
        if ($row === null) {
            return self::NO_ANSWER;
        }

        $isTikTok = $channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
        $status = $row[$isTikTok ? 'status' : 'order_status'] ?? null;

        return [
            'answered' => true,
            'status' => is_scalar($status) && trim((string) $status) !== '' ? trim((string) $status) : null,
            'tiktok_order' => $isTikTok ? $row : null,
            'picked_up_at' => self::pickedUpAt($channel, $row),
        ];
    }

    /** @param  array<string, mixed>  $row  The order as the marketplace returns it */
    private static function pickedUpAt(string $channel, array $row): ?CarbonImmutable
    {
        foreach (self::PICKUP_TIME_KEYS[$channel] as $key) {
            $time = is_numeric($row[$key] ?? null) ? (int) $row[$key] : 0;
            if ($time > 0) {
                return CarbonImmutable::createFromTimestamp($time, config('app.timezone'));
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function shopeeRow(MarketplaceChannelOrder $order): ?array
    {
        if (! $this->shopeeAdmin->isConfigured()) {
            return null;
        }

        $payload = $this->shopeeAdmin->getOrderDetail(
            trim((string) $order->order_ref),
            (int) ($order->shop_ref ?? 0) ?: null,
            'order_status,pickup_done_time',
        );
        $row = $payload['response']['order_list'][0] ?? $payload['order_list'][0] ?? null;

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function tikTokRow(MarketplaceChannelOrder $order): ?array
    {
        $detail = $this->tikTokShop->getOrderDetail(
            trim((string) $order->order_ref),
            shopRef: $order->shop_ref,
            ariaWarehouseId: (int) ($order->aria_warehouse_id ?? 0) ?: null,
        );
        $row = $detail !== null ? $this->tikTokShop->extractFirstOrder($detail) : null;

        return is_array($row) ? $row : null;
    }
}
