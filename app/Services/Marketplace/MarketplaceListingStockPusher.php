<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\MarketplaceListingStockPush;
use App\Models\MarketplaceWarehouseSync;
use App\Services\Shopee\ShopeeListingStockReader;
use App\Services\Shopee\ShopeeListingStockWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class MarketplaceListingStockPusher
{
    public const TRIGGER_RETURN_WEBHOPEE_CORRECT = 'return_webhook_shopee_correct';

    public const TRIGGER_RETURN_VERIFY_ALL_CHANNELS = 'return_verify_all_channels';

    public const TRIGGER_RETURN_MANUAL_SHOPEE = 'return_manual_shopee';

    public const TRIGGER_RETURN_MANUAL_ALL_CHANNELS = 'return_manual_all_channels';

    public const TRIGGER_RETURN_MANUAL_MARKETPLACE = 'return_manual_marketplace';

    public const TRIGGER_TRANSACTION_MANUAL = 'transaction_manual';

    public const TRIGGER_SETTINGS_PILOT = 'settings_pilot_test';

    public const TRIGGER_ITEM_MANUAL = 'item_manual_push';

    public const TRIGGER_FLEXI_ON_ORDER_RESERVE = 'flexi_on_order_reserve';

    public const TRIGGER_FLEXI_STAGING_MOVE = 'flexi_staging_move';

    /** Own trigger: the way back may carry a number the way in already sent (idempotency key). */
    public const TRIGGER_FLEXI_STAGING_MOVE_BACK = 'flexi_staging_move_back';

    public const TRIGGER_ON_ORDER_CROSS_CHANNEL_RESERVE = 'on_order_cross_channel_reserve';

    /** Automatic retry of a failed on_order cross-channel push ({@see OmnichannelOnOrderListingPushRetry}). */
    public const TRIGGER_ON_ORDER_CROSS_CHANNEL_RETRY = 'on_order_cross_channel_retry';

    public function __construct(
        private MarketplaceListingSellableCalculator $sellable,
        private MarketplaceListingPushTargetResolver $targets,
        private ShopeeListingStockWriter $shopeeWriter,
        private ShopeeListingStockReader $shopeeReader,
        private TikTokListingStockWriter $tiktokWriter,
    ) {}

    /**
     * Push Shopee listing qty for one SKU on all mapped locations for the shop (no warehouse write).
     *
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushShopeeShopSellableForItem(
        Item $item,
        ?int $shopId,
        string $trigger,
        ?string $orderRef = null,
        ?int $shopeePushCode = null,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];

        foreach ($this->targets->shopeeTargetsForShop($shopId) as $target) {
            $result = $this->pushOne(
                $item,
                $target,
                $trigger,
                $orderRef,
                channels: [MarketplaceWarehouseSync::CHANNEL_SHOPEE],
                shopeePushCode: $shopeePushCode,
            );
            $stats['pushed'] += $result['pushed'];
            $stats['skipped'] += $result['skipped'];
            $stats['errors'] = array_merge($stats['errors'], $result['errors']);
        }

        return $stats;
    }

    /**
     * Push sellable to every mapped channel for one SKU at one Aria gudang (transaction show pilot).
     *
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushAllChannelsForItemAtWarehouse(
        Item $item,
        int $warehouseId,
        string $trigger,
        ?string $orderRef = null,
        ?string $channelOnly = null,
        bool $bypassIdempotency = false,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];

        if ($warehouseId <= 0) {
            $stats['errors'][] = 'Warehouse tidak valid.';

            return $stats;
        }

        $channelFilter = $channelOnly !== null && $channelOnly !== ''
            ? [strtolower($channelOnly)]
            : null;

        foreach ($this->targets->targetsForWarehouse($warehouseId) as $target) {
            $result = $this->pushOne(
                $item,
                $target,
                $trigger,
                $orderRef,
                channels: $channelFilter,
                bypassIdempotency: $bypassIdempotency,
            );
            $stats['pushed'] += $result['pushed'];
            $stats['skipped'] += $result['skipped'];
            $stats['errors'] = array_merge($stats['errors'], $result['errors']);
        }

        return $stats;
    }

    /**
     * Maintainer test UI: push explicit listing qty (no warehouse_item writes).
     *
     * @return array{pushed: int, skipped: int, errors: list<string>, audit_ids: list<int>}
     */
    public function pushPilotQtyAtWarehouse(
        Item $item,
        int $warehouseId,
        int $targetQty,
        ?string $channelOnly = null,
        string $trigger = self::TRIGGER_SETTINGS_PILOT,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => [], 'audit_ids' => []];

        if ($warehouseId <= 0) {
            $stats['errors'][] = 'Gudang tidak valid.';

            return $stats;
        }

        $targetQty = max(0, $targetQty);

        $channelFilter = $channelOnly !== null && $channelOnly !== ''
            ? [strtolower($channelOnly)]
            : null;

        foreach ($this->targets->targetsForWarehouse($warehouseId) as $target) {
            $result = $this->pushOne(
                $item,
                $target,
                $trigger,
                orderRef: null,
                channels: $channelFilter,
                qtyOverride: $targetQty,
            );
            $stats['pushed'] += $result['pushed'];
            $stats['skipped'] += $result['skipped'];
            $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            if (isset($result['audit_id']) && $result['audit_id'] > 0) {
                $stats['audit_ids'][] = (int) $result['audit_id'];
            }
        }

        if ($stats['pushed'] === 0 && $stats['errors'] === []) {
            if ($stats['skipped'] > 0) {
                $stats['errors'][] = 'Tidak ada lokasi ter-push — '.$stats['skipped'].' mapping dilewati (lihat pesan di atas).';
            } else {
                $stats['errors'][] = 'Tidak ada mapping marketplace untuk gudang ini'.($channelOnly ? ' / channel '.$channelOnly : '').'.';
            }
        }

        return $stats;
    }

    /**
     * FLEXI on_order reserve — one pre-filtered target (ShopeeFlexiOnOrderListingSync excludes domestic ID).
     *
     * @param  array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}  $target
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushFlexiOnOrderReserveTarget(Item $item, array $target, ?string $orderRef): array
    {
        return $this->pushOne(
            $item,
            $target,
            self::TRIGGER_FLEXI_ON_ORDER_RESERVE,
            $orderRef,
        );
    }

    /**
     * Domestic Shopee / TikTok on_order reserve — one pre-filtered target.
     *
     * @param  array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}  $target
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushOnOrderCrossChannelTarget(Item $item, array $target, ?string $orderRef): array
    {
        return $this->pushOne(
            $item,
            $target,
            self::TRIGGER_ON_ORDER_CROSS_CHANNEL_RESERVE,
            $orderRef,
        );
    }

    /**
     * Retry of a failed cross-channel push. Sends the sellable qty as it is NOW, never the old number.
     *
     * @param  array{channel: string, shop_ref: string, shop_cipher: string, platform_location_id: string, platform_warehouse_id: string, warehouse_id: int, commerce_platform: string}  $target
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushOnOrderCrossChannelRetryTarget(Item $item, array $target, ?string $orderRef): array
    {
        return $this->pushOne(
            $item,
            $target,
            self::TRIGGER_ON_ORDER_CROSS_CHANNEL_RETRY,
            $orderRef,
            bypassIdempotency: true,
        );
    }

    /**
     * After verify (+ post): push sellable to every mapped marketplace warehouse for line SKUs.
     *
     * @param  list<array{sku: string, qty: float}>  $lines
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushAllChannelsForReturnLines(
        array $lines,
        int $ariaWarehouseId,
        ?string $orderRef = null,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];
        $targets = $this->targets->targetsForWarehouse($ariaWarehouseId);

        foreach ($lines as $line) {
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            if ($sku === '') {
                continue;
            }

            $item = Item::query()->whereRaw('UPPER(code) = ?', [$sku])->first();
            if ($item === null) {
                $stats['skipped']++;
                $stats['errors'][] = 'SKU '.$sku.' tidak ditemukan.';

                continue;
            }

            foreach ($targets as $target) {
                $result = $this->pushOne(
                    $item,
                    $target,
                    self::TRIGGER_RETURN_VERIFY_ALL_CHANNELS,
                    $orderRef,
                );
                $stats['pushed'] += $result['pushed'];
                $stats['skipped'] += $result['skipped'];
                $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            }
        }

        return $stats;
    }

    /**
     * Manual Returns UI: push Shopee listing sellable for every line SKU.
     *
     * @param  list<array{sku: string, qty: float}>  $lines
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushManualShopeeForReturnLines(
        array $lines,
        int $ariaWarehouseId,
        ?string $orderRef = null,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];

        $targets = array_values(array_filter(
            $this->targets->targetsForWarehouse($ariaWarehouseId),
            static fn (array $target): bool => strtolower((string) ($target['channel'] ?? '')) === MarketplaceWarehouseSync::CHANNEL_SHOPEE,
        ));

        if ($targets === []) {
            $stats['errors'][] = 'No Shopee warehouse mapping for this gudang.';

            return $stats;
        }

        foreach ($lines as $line) {
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            if ($sku === '') {
                continue;
            }

            $item = Item::query()->whereRaw('UPPER(code) = ?', [$sku])->first();
            if ($item === null) {
                $stats['skipped']++;
                $stats['errors'][] = 'SKU '.$sku.' not found.';

                continue;
            }

            foreach ($targets as $target) {
                $result = $this->pushOne(
                    $item,
                    $target,
                    self::TRIGGER_RETURN_MANUAL_SHOPEE,
                    $orderRef,
                    channels: [MarketplaceWarehouseSync::CHANNEL_SHOPEE],
                );
                $stats['pushed'] += $result['pushed'];
                $stats['skipped'] += $result['skipped'];
                $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            }
        }

        return $stats;
    }

    /**
     * Manual Returns UI: push sellable on every mapped channel for line SKUs (no pilot allowlist).
     *
     * @param  list<array{sku: string, qty: float}>  $lines
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushManualAllChannelsForReturnLines(
        array $lines,
        int $ariaWarehouseId,
        ?string $orderRef = null,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];
        $targets = $this->targets->targetsForWarehouse($ariaWarehouseId);

        if ($targets === []) {
            $stats['errors'][] = 'No marketplace warehouse mapping for this gudang.';

            return $stats;
        }

        foreach ($lines as $line) {
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            if ($sku === '') {
                continue;
            }

            $item = Item::query()->whereRaw('UPPER(code) = ?', [$sku])->first();
            if ($item === null) {
                $stats['skipped']++;
                $stats['errors'][] = 'SKU '.$sku.' not found.';

                continue;
            }

            foreach ($targets as $target) {
                $result = $this->pushOne(
                    $item,
                    $target,
                    self::TRIGGER_RETURN_MANUAL_ALL_CHANNELS,
                    $orderRef,
                );
                $stats['pushed'] += $result['pushed'];
                $stats['skipped'] += $result['skipped'];
                $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            }
        }

        return $stats;
    }

    /**
     * Manual Returns UI: push sellable to Shopee + TikTok mapped locations only.
     *
     * @param  list<array{sku: string, qty: float}>  $lines
     * @return array{pushed: int, skipped: int, errors: list<string>}
     */
    public function pushManualMarketplaceListingForReturnLines(
        array $lines,
        int $ariaWarehouseId,
        ?string $orderRef = null,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];

        $targets = array_values(array_filter(
            $this->targets->targetsForWarehouse($ariaWarehouseId),
            static fn (array $target): bool => in_array(
                strtolower((string) ($target['channel'] ?? '')),
                [MarketplaceWarehouseSync::CHANNEL_SHOPEE, MarketplaceWarehouseSync::CHANNEL_TIKTOK],
                true,
            ),
        ));

        if ($targets === []) {
            $stats['errors'][] = 'No Shopee or TikTok warehouse mapping for this gudang.';

            return $stats;
        }

        foreach ($lines as $line) {
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            if ($sku === '') {
                continue;
            }

            $item = Item::query()->whereRaw('UPPER(code) = ?', [$sku])->first();
            if ($item === null) {
                $stats['skipped']++;
                $stats['errors'][] = 'SKU '.$sku.' not found.';

                continue;
            }

            foreach ($targets as $target) {
                $channel = strtolower((string) ($target['channel'] ?? ''));
                $channels = $channel === MarketplaceWarehouseSync::CHANNEL_SHOPEE
                    ? [MarketplaceWarehouseSync::CHANNEL_SHOPEE]
                    : ($channel === MarketplaceWarehouseSync::CHANNEL_TIKTOK
                        ? [MarketplaceWarehouseSync::CHANNEL_TIKTOK]
                        : null);

                $result = $this->pushOne(
                    $item,
                    $target,
                    self::TRIGGER_RETURN_MANUAL_MARKETPLACE,
                    $orderRef,
                    channels: $channels,
                );
                $stats['pushed'] += $result['pushed'];
                $stats['skipped'] += $result['skipped'];
                $stats['errors'] = array_merge($stats['errors'], $result['errors']);
            }
        }

        return $stats;
    }

    /**
     * @param  list<string>|null  $channels  null = infer from target
     * @return array{pushed: int, skipped: int, errors: list<string>, audit_id?: int}
     */
    private function pushOne(
        Item $item,
        array $target,
        string $trigger,
        ?string $orderRef,
        ?array $channels = null,
        ?int $shopeePushCode = null,
        ?int $qtyOverride = null,
        bool $bypassIdempotency = false,
    ): array {
        $stats = ['pushed' => 0, 'skipped' => 0, 'errors' => []];
        $channel = strtolower((string) ($target['channel'] ?? ''));
        if ($channels !== null && ! in_array($channel, $channels, true)) {
            $stats['skipped']++;
            if ($trigger === self::TRIGGER_SETTINGS_PILOT) {
                $stats['errors'][] = 'Channel '.$channel.' dilewati (filter hanya '.implode(', ', $channels).').';
            }

            return $stats;
        }

        $warehouseId = (int) ($target['warehouse_id'] ?? 0);
        $qty = $qtyOverride !== null
            ? max(0, $qtyOverride)
            : $this->sellable->listingQtyForWarehouseItem((int) $item->id, $warehouseId);
        $shopRef = (string) ($target['shop_ref'] ?? '');
        $locationId = (string) ($target['platform_location_id'] ?? '');

        $idempotencyKey = $this->idempotencyKey(
            (int) $item->id,
            $channel,
            $shopRef,
            $locationId,
            $trigger,
            $orderRef,
            $qty,
        );

        if (! $bypassIdempotency && $this->shouldSkipIdempotent($idempotencyKey, $trigger)) {
            $stats['skipped']++;
            $stats['errors'][] = 'Lokasi '.$channel
                .($locationId !== '' ? ' / '.$locationId : '')
                .' dilewati (push idempoten untuk qty '.$qty.').';

            return $stats;
        }

        $outcome = 'failed';
        $httpStatus = 0;
        $snippet = null;
        $error = null;
        $qtyBefore = null;
        $qtyAfter = null;
        $readAt = null;

        if ($channel === MarketplaceWarehouseSync::CHANNEL_SHOPEE) {
            if ($locationId !== '') {
                $qtyBefore = $this->shopeeReader->locationSellable($item, $locationId);
                $readAt = $qtyBefore !== null ? now() : null;
            }

            $write = $this->shopeeWriter->pushLocationStock($item, $locationId, $qty);
            $httpStatus = (int) ($write['http_status'] ?? 0);
            $snippet = $write['snippet'] ?? null;
            $error = $write['error'] ?? null;
            if ($write['ok'] ?? false) {
                $outcome = 'success';
                $stats['pushed']++;
                if ($locationId !== '') {
                    $qtyAfter = $this->shopeeReader->locationSellable($item, $locationId);
                    $readAt = now();
                }
            } else {
                $stats['errors'][] = trim(($error ?? 'Shopee push failed').' item='.$item->id);
            }
        } elseif ($channel === MarketplaceWarehouseSync::CHANNEL_TIKTOK) {
            $write = $this->tiktokWriter->pushSellable(
                $item,
                $shopRef,
                (string) ($target['shop_cipher'] ?? ''),
                (string) ($target['platform_warehouse_id'] ?? ''),
                $qty,
                (string) ($target['commerce_platform'] ?? ''),
            );
            $httpStatus = (int) ($write['http_status'] ?? 0);
            $snippet = $write['snippet'] ?? null;
            $error = $write['error'] ?? null;
            if ($write['ok'] ?? false) {
                $outcome = 'success';
                $stats['pushed']++;
            } else {
                $stats['errors'][] = trim(($error ?? 'TikTok push failed').' item='.$item->id);
            }
        } else {
            $outcome = 'skipped';
            $stats['skipped']++;
            $stats['errors'][] = 'Channel tidak dikenali untuk listing push: '.$channel.'.';
        }

        $auditId = $this->recordAudit(
            $item,
            $channel,
            $shopRef,
            $locationId,
            $trigger,
            $idempotencyKey,
            $orderRef,
            $qty,
            $httpStatus,
            $outcome,
            $snippet,
            $qtyBefore,
            $qtyAfter,
            $readAt,
            $shopeePushCode,
            $error,
        );

        if ($auditId !== null && $auditId > 0) {
            $stats['audit_id'] = $auditId;
        }

        return $stats;
    }

    private function idempotencyKey(
        int $itemId,
        string $channel,
        string $shopRef,
        string $locationId,
        string $trigger,
        ?string $orderRef,
        int $qty,
    ): string {
        $orderPart = filled($orderRef) ? $orderRef : '_';

        return substr(hash('sha256', implode('|', [
            $trigger,
            $channel,
            $shopRef,
            $locationId,
            (string) $itemId,
            $orderPart,
            (string) $qty,
        ])), 0, 64);
    }

    private function shouldSkipIdempotent(string $idempotencyKey, string $trigger): bool
    {
        if ($trigger === self::TRIGGER_SETTINGS_PILOT) {
            return false;
        }

        if (! Schema::hasTable('marketplace_listing_stock_pushes')) {
            return false;
        }

        $ttlMinutes = max(5, (int) config('marketplace.listing_push.idempotency_ttl_minutes', 120));
        $since = Carbon::now()->subMinutes($ttlMinutes);

        return MarketplaceListingStockPush::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('outcome', 'success')
            ->where(function ($q) use ($since) {
                $q->where('pushed_at', '>=', $since)
                    ->orWhere('created_at', '>=', $since);
            })
            ->exists();
    }

    private function recordAudit(
        Item $item,
        string $channel,
        string $shopRef,
        string $locationId,
        string $trigger,
        string $idempotencyKey,
        ?string $orderRef,
        int $qty,
        int $httpStatus,
        string $outcome,
        ?string $snippet,
        ?int $marketplaceQtyBefore = null,
        ?int $marketplaceQtyAfter = null,
        $readAt = null,
        ?int $shopeePushCode = null,
        ?string $errorMessage = null,
    ): ?int {
        if (! Schema::hasTable('marketplace_listing_stock_pushes')) {
            return null;
        }

        $attributes = [
            'item_id' => (int) $item->id,
            'channel' => $channel,
            'shop_ref' => $shopRef,
            'platform_location_id' => $locationId,
            'trigger' => $trigger,
            'order_ref' => $orderRef,
            'requested_qty' => $qty,
            'http_status' => $httpStatus > 0 ? $httpStatus : null,
            'outcome' => $outcome,
            'response_snippet' => $snippet,
            'pushed_at' => $outcome === 'success' ? now() : null,
        ];

        if (Schema::hasColumn('marketplace_listing_stock_pushes', 'error_message')) {
            if ($outcome === 'failed' && filled($errorMessage)) {
                $attributes['error_message'] = mb_substr((string) $errorMessage, 0, 2000);
            } elseif ($outcome === 'failed' && filled($snippet)) {
                $attributes['error_message'] = mb_substr((string) $snippet, 0, 500);
            }
        }

        if (Schema::hasColumn('marketplace_listing_stock_pushes', 'marketplace_qty_before')) {
            $attributes['marketplace_qty_before'] = $marketplaceQtyBefore;
        }
        if (Schema::hasColumn('marketplace_listing_stock_pushes', 'marketplace_qty_after')) {
            $attributes['marketplace_qty_after'] = $marketplaceQtyAfter;
        }
        if (Schema::hasColumn('marketplace_listing_stock_pushes', 'read_at')) {
            $attributes['read_at'] = $readAt;
        }
        if (Schema::hasColumn('marketplace_listing_stock_pushes', 'shopee_push_code')) {
            $attributes['shopee_push_code'] = $shopeePushCode;
        }

        $row = MarketplaceListingStockPush::query()->updateOrCreate(
            ['idempotency_key' => $idempotencyKey],
            $attributes,
        );

        return (int) $row->id;
    }
}
