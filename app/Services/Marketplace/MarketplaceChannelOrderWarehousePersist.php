<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWarehouseSync;
use App\Models\MarketplaceWebhookEvent;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Resolve and persist platform / Aria warehouse keys on marketplace_channel_orders.
 */
class MarketplaceChannelOrderWarehousePersist
{
    public function __construct(
        private MarketplaceWebhookShopWarehouseResolver $shopWarehouseResolver,
        private MarketplaceWarehouseSyncResolver $warehouseSyncResolver,
        private MarketplaceShippingAgentResolver $shippingAgentResolver,
        private ShopeeSyncWarehouseResolver $shopeeSyncWarehouseResolver,
        private MarketplaceChannelOrderWarehouseRelocation $warehouseRelocation,
        private MarketplaceShopeePickupOnOrderRealign $pickupOnOrderRealign,
    ) {}

    public function hasPersistedWarehouseSnapshot(MarketplaceChannelOrder $order): bool
    {
        if ($this->hasAriaWarehouseColumn() && (int) ($order->aria_warehouse_id ?? 0) > 0) {
            return true;
        }

        if ($this->hasPlatformLocationColumn() && filled($order->platform_location_id ?? null)) {
            return true;
        }

        if ($this->hasPlatformWarehouseColumn() && filled($order->platform_warehouse_id ?? null)) {
            return true;
        }

        return false;
    }

    public function persistFromWebhookEvent(MarketplaceChannelOrder $order, MarketplaceWebhookEvent $event): void
    {
        $payload = is_array($event->payload) ? $event->payload : null;
        if ($payload === null) {
            return;
        }

        $previousAriaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $this->applyResolvedFields($order, $payload, save: true);
        $this->realignOnOrderIfPickupWarehouseMoved($order, $previousAriaWarehouseId);
    }

    /**
     * Persist warehouse / platform keys from an in-memory API detail payload (never store raw JSON on the order row).
     *
     * @param  array<string, mixed>  $payload
     */
    public function persistFromDetail(
        MarketplaceChannelOrder $order,
        array $payload,
        ?string $commercePlatform = null,
    ): void {
        $previousAriaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $this->applyResolvedFields($order, $payload, save: true, includeWarehouseFields: true);
        $this->backfillAriaWarehouseFromPersistedPlatform($order);
        $this->realignOnOrderIfPickupWarehouseMoved($order, $previousAriaWarehouseId);

        if (filled($commercePlatform)
            && Schema::hasColumn('marketplace_channel_orders', 'commerce_platform')
            && ! filled($order->commerce_platform)) {
            $order->commerce_platform = strtoupper(trim((string) $commercePlatform));
            $order->save();
        }
    }

    public function markDetailEnrichAttempt(MarketplaceChannelOrder $order, bool $success, ?string $error = null): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        $dirty = false;

        if ($success && Schema::hasColumn('marketplace_channel_orders', 'detail_enriched_at')) {
            $order->detail_enriched_at = now();
            $order->detail_enrich_error = null;
            $dirty = true;
        }

        if (! $success && Schema::hasColumn('marketplace_channel_orders', 'detail_enrich_error')) {
            $order->detail_enrich_error = filled($error)
                ? mb_substr(trim((string) $error), 0, 255)
                : null;
            $dirty = true;
        }

        if ($dirty) {
            $order->save();
        }
    }

    /**
     * @param  EloquentCollection<int, MarketplaceChannelOrder>|Collection<int, MarketplaceChannelOrder>  $orders
     */
    public function orderNeedsWarehouseHydration(MarketplaceChannelOrder $order): bool
    {
        if ($this->hasAriaWarehouseColumn() && (int) ($order->aria_warehouse_id ?? 0) > 0) {
            return false;
        }

        return true;
    }

    /**
     * Whether the orders list must load webhook JSON for warehouse labels (vs denormalized columns + shop map).
     */
    public function orderNeedsWebhookPayloadHintsForList(MarketplaceChannelOrder $order): bool
    {
        if (! $this->orderNeedsWarehouseHydration($order)) {
            return false;
        }

        if ($this->hasPlatformLocationColumn() && filled($order->platform_location_id)) {
            return false;
        }

        if ($this->hasPlatformWarehouseColumn() && filled($order->platform_warehouse_id)) {
            return false;
        }

        $channel = strtolower((string) $order->channel);
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            && $this->shopWarehouseResolver->resolveShopeeAriaWarehouseFromPersistedPlatform($order) > 0) {
            return false;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
            && $this->tikTokListAriaWarehouseResolvableWithoutPayload($order)) {
            return false;
        }

        return true;
    }

    /**
     * Latest webhook payloads that carry warehouse hints for list rendering (read-only; no persist).
     *
     * @return array<string, array<string, mixed>>
     */
    public function webhookWarehousePayloadHintsForList(Collection $orders): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return [];
        }

        $needing = $orders->filter(
            fn (MarketplaceChannelOrder $order) => $this->orderNeedsWebhookPayloadHintsForList($order),
        );
        if ($needing->isEmpty()) {
            return [];
        }

        return $this->loadListWebhookPayloadsByLastEventId($needing);
    }

    public function hydrateListPage(EloquentCollection|Collection $orders): void
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return;
        }

        $needing = $orders->filter(fn (MarketplaceChannelOrder $order) => $this->orderNeedsWarehouseHydration($order));
        if ($needing->isEmpty()) {
            return;
        }

        $shadowPayloads = $this->loadShadowPushPayloads($needing);
        $webhookPayloads = $this->loadWebhookPayloadsWithWarehouseHint($needing);

        foreach ($needing as $order) {
            $channel = strtolower((string) $order->channel);
            $ref = (string) $order->order_ref;

            $payload = null;
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && isset($shadowPayloads[$ref])) {
                $payload = $shadowPayloads[$ref];
            }
            if ($payload === null && isset($webhookPayloads[$ref])) {
                $payload = $webhookPayloads[$ref];
            }
            if ($payload === null && $order->relationLoaded('lastWebhookEvent')) {
                $last = $order->lastWebhookEvent;
                if ($last !== null && is_array($last->payload)) {
                    $payload = $last->payload;
                }
            }

            if ($payload !== null) {
                $this->applyResolvedFields($order, $payload, save: true);
            }

            $this->resolveAndPersistAriaWarehouseFromAvailableContext($order);
        }
    }

    public function backfillAriaWarehouseFromPersistedPlatform(MarketplaceChannelOrder $order): void
    {
        if ($this->reconcileAriaWarehouseFromPlatformKeys($order, save: true)) {
            return;
        }

        if ($this->resolveAndPersistAriaWarehouseFromAvailableContext($order)) {
            return;
        }
    }

    /**
     * When Shopee pickup keys are persisted, realign aria_warehouse_id (e.g. wrong row before item_list arrived).
     */
    public function reconcileAriaWarehouseFromPlatformKeys(MarketplaceChannelOrder $order, bool $save = false): bool
    {
        if (! $this->hasAriaWarehouseColumn()) {
            return false;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        if ($this->shopeeFulfilmentWarehouseFrozenForIngest($order)) {
            return false;
        }

        if (! $this->orderHasPersistedShopeePickupKey($order)) {
            return false;
        }

        $resolved = $this->shopWarehouseResolver->resolveShopeeAriaWarehouseFromPersistedPlatform($order);
        if ($resolved <= 0) {
            return false;
        }

        $current = (int) ($order->aria_warehouse_id ?? 0);
        if ($resolved === $current) {
            return false;
        }

        $previousPlatformLocationId = $this->hasPlatformLocationColumn()
            ? (string) ($order->platform_location_id ?? '')
            : '';
        $previousPlatformWarehouseId = $this->hasPlatformWarehouseColumn()
            ? trim((string) ($order->platform_warehouse_id ?? ''))
            : '';
        $this->warehouseRelocation->recordPickupRelocation(
            $order,
            $current,
            $previousPlatformLocationId !== '' ? $previousPlatformLocationId : null,
            $resolved,
            $this->hasPlatformLocationColumn()
                ? $this->normalizePlatformLocationForLog($order->platform_location_id ?? null)
                : null,
            proofContext: [
                'prev_platform_warehouse_id' => $previousPlatformWarehouseId !== '' ? $previousPlatformWarehouseId : null,
                'new_platform_warehouse_id' => $previousPlatformWarehouseId !== '' ? $previousPlatformWarehouseId : null,
            ],
        );

        $order->aria_warehouse_id = $resolved;
        if ($save) {
            $order->save();
        }

        return true;
    }

    public function resolveAndPersistAriaWarehouseFromAvailableContext(MarketplaceChannelOrder $order): bool
    {
        if ($this->reconcileAriaWarehouseFromPlatformKeys($order, save: true)) {
            return true;
        }

        if (strtolower((string) $order->channel) === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        if (! $this->hasAriaWarehouseColumn() || (int) ($order->aria_warehouse_id ?? 0) > 0) {
            return false;
        }

        $warehouseId = $this->shopWarehouseResolver->resolveAriaWarehouseIdForListRow(
            $order,
            $this->shopWarehouseResolver->shopRefToWarehouseMap(),
        );

        if ($warehouseId <= 0) {
            return false;
        }

        $order->aria_warehouse_id = $warehouseId;
        $order->save();

        return true;
    }

    /**
     * Slice of Shopee get_order_detail order row used for warehouse + kurir persist (never store raw JSON on channel orders).
     *
     * @param  array<string, mixed>  $orderRow
     * @return array<string, mixed>
     */
    public function shopeePersistPayloadFromOrderRow(array $orderRow): array
    {
        $payload = [
            'item_list' => $orderRow['item_list'] ?? [],
        ];
        if (isset($orderRow['package_list'])) {
            $payload['package_list'] = $orderRow['package_list'];
        }
        if (isset($orderRow['shipping_carrier'])) {
            $payload['shipping_carrier'] = $orderRow['shipping_carrier'];
        }
        foreach (['shipping_carrier_name', 'checkout_shipping_carrier'] as $key) {
            if (isset($orderRow[$key]) && ! isset($payload['shipping_carrier'])) {
                $payload['shipping_carrier'] = $orderRow[$key];
            }
        }
        if (isset($orderRow['tracking_number'])) {
            $payload['tracking_number'] = $orderRow['tracking_number'];
        }

        return $payload;
    }

    /**
     * Shopee Minta AWB: backfill kurir + resi from get_order_detail only — never fulfilment gudang.
     *
     * @param  array<string, mixed>  $orderRow
     */
    public function persistShopeeAwbLogisticsMetadataFromOrderRow(
        MarketplaceChannelOrder $order,
        array $orderRow,
    ): void {
        $payload = $this->shopeePersistPayloadFromOrderRow($orderRow);
        $this->persistShopeeLogisticsOnlyFromDetailPayload($order, $payload);
    }

    /**
     * Kurir + resi from a Shopee detail slice — never fulfilment gudang (Minta AWB + locked enrich).
     *
     * @param  array<string, mixed>  $payload
     */
    public function persistShopeeLogisticsOnlyFromDetailPayload(
        MarketplaceChannelOrder $order,
        array $payload,
    ): void {
        $this->applyResolvedFields($order, $payload, save: true, includeWarehouseFields: false);
    }

    /**
     * Shopee order already has fulfilment gudang and ops started AWB — enrich must not relocate.
     *
     * Rule: after persistShopeeAwbLogisticsMetadataFromOrderRow / Minta AWB, lagging or
     * ship_order-distorted product_location_id on get_order_detail must not move aria_warehouse_id
     * or pickup keys via enrich. Genuine Shopee fulfilment changes before ship still arrive through
     * webhooks; after AWB, fix gudang in ops or Seller Center — not silent enrich.
     */
    public function shopeeFulfilmentWarehouseLockedForEnrich(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return false;
        }

        if ($this->shopeeFulfilmentWarehouseFrozenForIngest($order)) {
            return true;
        }

        foreach (['awb_document_requested_at', 'awb_document_ready_at', 'awb_printed_at'] as $column) {
            if (Schema::hasColumn('marketplace_channel_orders', $column)
                && filled($order->{$column} ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Shopee fulfilment gudang locked after first authoritative pickup map ({@see fulfilment_warehouse_frozen_at}).
     */
    public function shopeeFulfilmentWarehouseFrozenForIngest(MarketplaceChannelOrder $order): bool
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return false;
        }

        if (! $this->hasFulfilmentWarehouseFrozenColumn()) {
            return false;
        }

        return filled($order->fulfilment_warehouse_frozen_at ?? null);
    }

    /**
     * Full Shopee order_list[0] from stored shadow compare payload, when detail was loaded.
     *
     * @return array<string, mixed>|null
     */
    public function shopeeOrderRowFromShadow(MarketplaceChannelOrder $order): ?array
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return null;
        }

        if (! Schema::hasTable('marketplace_order_shadows')) {
            return null;
        }

        $ref = trim((string) $order->order_ref);
        if ($ref === '') {
            return null;
        }

        $shadow = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('external_order_sn', $ref)
            ->first();

        if ($shadow === null || ! is_array($shadow->channel_payload)) {
            return null;
        }

        $orderRow = $shadow->channel_payload['response']['order_list'][0] ?? null;

        return is_array($orderRow) ? $orderRow : null;
    }

    /**
     * Whether stored shadow/webhook slice is enough without another get_order_detail call.
     *
     * @param  array<string, mixed>  $payload
     */
    public function shopeeLocalPayloadSatisfiesEnrich(MarketplaceChannelOrder $order, array $payload): bool
    {
        $channel = MarketplaceWebhookRecorder::CHANNEL_SHOPEE;

        if ($this->orderNeedsWarehouseHydration($order)
            && ! $this->payloadHasWarehouseHint($channel, $payload)) {
            return false;
        }

        if ($this->hasShippingAgentColumn() && $this->orderNeedsShippingAgentHydration($order)) {
            $agent = $this->shippingAgentResolver->extractFromChannelPayload($channel, $payload);
            if (! filled($agent)) {
                return false;
            }
        }

        if ($this->hasTrackingNumberColumn() && ! filled($order->tracking_number ?? null)) {
            if ($this->extractTrackingFromChannelPayload($channel, $payload) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Warehouse hints from shadow snapshot or stored webhook — no Shopee/TikTok live API.
     *
     * @return array<string, mixed>|null
     */
    public function localWarehousePayloadForOrder(MarketplaceChannelOrder $order): ?array
    {
        $channel = strtolower((string) $order->channel);
        $ref = trim((string) $order->order_ref);
        if ($ref === '') {
            return null;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $shadowPayloads = $this->loadShadowPushPayloads(collect([$order]));
            if (isset($shadowPayloads[$ref])) {
                return $shadowPayloads[$ref];
            }

            $webhookPayloads = $this->loadWebhookPayloadsWithWarehouseHint(collect([$order]));
            if (isset($webhookPayloads[$ref])) {
                return $webhookPayloads[$ref];
            }

            if ($order->relationLoaded('lastWebhookEvent') || $order->last_webhook_event_id) {
                $order->loadMissing('lastWebhookEvent');
                $last = $order->lastWebhookEvent;
                if ($last !== null && is_array($last->payload)
                    && $this->payloadHasWarehouseHint($channel, $last->payload)) {
                    return $last->payload;
                }
            }
        }

        return null;
    }

    private function shopRefToPositiveInt(?string $shopRef): ?int
    {
        $shopRef = trim((string) $shopRef);
        if ($shopRef === '' || ! ctype_digit($shopRef)) {
            return null;
        }

        $id = (int) $shopRef;

        return $id > 0 ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function applyResolvedFields(
        MarketplaceChannelOrder $order,
        array $payload,
        bool $save = false,
        bool $includeWarehouseFields = true,
    ): bool {
        $channel = strtolower((string) $order->channel);
        $shopRef = $order->shop_ref;
        $commercePlatform = filled($order->commerce_platform) ? (string) $order->commerce_platform : null;

        $platformLocationId = null;
        $platformWarehouseId = null;
        $warehouseId = 0;
        $shopeePickupAuthoritative = false;
        $shopeeWarehouseIngestFrozen = $channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE
            && $this->shopeeFulfilmentWarehouseFrozenForIngest($order);

        if ($includeWarehouseFields) {
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                [$shopeePushData, $shopeeOrderRow] = ShopeeOrderPickupLocation::payloadSlices($payload);
                $pickup = app(ShopeeOrderPickupLocation::class)->extract($shopeePushData, $shopeeOrderRow);
                if ($pickup !== null) {
                    $shopeePickupAuthoritative = true;
                    $loc = strtoupper(trim((string) ($pickup['shopee_location_id'] ?? '')));
                    if ($loc !== '') {
                        $platformLocationId = $loc;
                    }
                    $wh = (int) ($pickup['shopee_warehouse_id'] ?? 0);
                    if ($wh > 0 && ! filled($platformLocationId)) {
                        $platformWarehouseId = (string) $wh;
                    }
                    $warehouseId = $this->shopeeSyncWarehouseResolver->ariaWarehouseIdFromPickupPayload(
                        $this->shopRefToPositiveInt($shopRef),
                        $shopeePushData,
                        $shopeeOrderRow,
                    );

                    if ($shopeeWarehouseIngestFrozen && $warehouseId > 0) {
                        $currentAria = (int) ($order->aria_warehouse_id ?? 0);
                        $currentLoc = strtoupper(trim((string) ($order->platform_location_id ?? '')));
                        if ($currentAria !== $warehouseId
                            || ($platformLocationId !== null && $currentLoc !== '' && $currentLoc !== $platformLocationId)) {
                            Log::debug('Shopee fulfilment gudang frozen — ignored marketplace pickup relocation', [
                                'order_ref' => $order->order_ref,
                                'aria_warehouse_id' => $currentAria,
                                'pickup_aria_warehouse_id' => $warehouseId,
                                'platform_location_id' => $currentLoc !== '' ? $currentLoc : null,
                                'pickup_platform_location_id' => $platformLocationId,
                            ]);
                        }
                    }
                }
            } else {
                $warehouseId = $this->shopWarehouseResolver->resolveAriaWarehouseId(
                    $shopRef,
                    $payload,
                    $commercePlatform,
                    $channel,
                );
                $platformWarehouseId = $this->shopWarehouseResolver->extractPlatformWarehouseIdFromPayload($payload);
            }
        }

        $dirty = false;
        $relocationPreviousCaptured = false;
        $relocationPrevAria = 0;
        $relocationPrevLoc = null;
        $relocationPrevPlatformWh = null;

        $applyShopeeWarehouseFields = $includeWarehouseFields
            && ! ($shopeeWarehouseIngestFrozen && $shopeePickupAuthoritative);

        if ($applyShopeeWarehouseFields && $warehouseId > 0 && $this->hasAriaWarehouseColumn()) {
            $currentAria = (int) ($order->aria_warehouse_id ?? 0);
            if ($shopeePickupAuthoritative || $currentAria <= 0) {
                if ($currentAria !== $warehouseId) {
                    if ($shopeePickupAuthoritative && ! $relocationPreviousCaptured) {
                        $relocationPrevAria = $currentAria;
                        $relocationPrevLoc = $this->normalizePlatformLocationForLog($order->platform_location_id ?? null);
                        $relocationPrevPlatformWh = $this->normalizePlatformWarehouseForLog($order->platform_warehouse_id ?? null);
                        $relocationPreviousCaptured = true;
                    }
                    $order->aria_warehouse_id = $warehouseId;
                    $dirty = true;
                }
            }
        }

        if ($applyShopeeWarehouseFields && filled($platformLocationId) && $this->hasPlatformLocationColumn()) {
            $currentLoc = strtoupper(trim((string) ($order->platform_location_id ?? '')));
            if ($shopeePickupAuthoritative || $currentLoc === '') {
                if ($currentLoc !== $platformLocationId) {
                    if ($shopeePickupAuthoritative && ! $relocationPreviousCaptured) {
                        $relocationPrevAria = (int) ($order->aria_warehouse_id ?? 0);
                        $relocationPrevLoc = $currentLoc !== '' ? $currentLoc : null;
                        $relocationPrevPlatformWh = $this->normalizePlatformWarehouseForLog($order->platform_warehouse_id ?? null);
                        $relocationPreviousCaptured = true;
                    }
                    $order->platform_location_id = $platformLocationId;
                    $dirty = true;
                }
            }
        }

        if ($applyShopeeWarehouseFields && $shopeePickupAuthoritative && $relocationPreviousCaptured) {
            $this->warehouseRelocation->recordPickupRelocation(
                $order,
                $relocationPrevAria,
                $relocationPrevLoc,
                (int) ($order->aria_warehouse_id ?? 0),
                $this->normalizePlatformLocationForLog($order->platform_location_id ?? null),
                proofContext: [
                    'ingest_payload' => $payload,
                    'prev_platform_warehouse_id' => $relocationPrevPlatformWh,
                    'new_platform_warehouse_id' => $this->normalizePlatformWarehouseForLog($order->platform_warehouse_id ?? null),
                ],
            );
        }

        if ($applyShopeeWarehouseFields && filled($platformWarehouseId) && $this->hasPlatformWarehouseColumn()) {
            $currentWh = trim((string) ($order->platform_warehouse_id ?? ''));
            if ($shopeePickupAuthoritative || $currentWh === '') {
                if ($currentWh !== $platformWarehouseId) {
                    $order->platform_warehouse_id = $platformWarehouseId;
                    $dirty = true;
                }
            }
        }

        if ($this->hasTrackingNumberColumn() && ! filled($order->tracking_number ?? null)) {
            $tracking = $this->extractTrackingFromChannelPayload($channel, $payload);
            if (filled($tracking)) {
                $order->tracking_number = mb_substr($tracking, 0, 128);
                $dirty = true;
            }
        }

        if ($this->hasShippingAgentColumn()) {
            $agent = $this->shippingAgentResolver->extractFromChannelPayload($channel, $payload);
            if (filled($agent) && $this->shippingAgentResolver->shouldReplaceStoredAgent(
                filled($order->shipping_agent ?? null) ? (string) $order->shipping_agent : null,
                $agent,
            )) {
                $order->shipping_agent = mb_substr($agent, 0, 64);
                $dirty = true;
            }
        }

        if ($applyShopeeWarehouseFields && $this->reconcileAriaWarehouseFromPlatformKeys($order, save: false)) {
            $dirty = true;
        }

        if ($applyShopeeWarehouseFields
            && $shopeePickupAuthoritative
            && $warehouseId > 0
            && $this->markShopeeFulfilmentWarehouseFrozenIfNeeded($order)) {
            $dirty = true;
        }

        if ($dirty && $save) {
            $order->save();
        }

        return $dirty;
    }

    private function hasFulfilmentWarehouseFrozenColumn(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'fulfilment_warehouse_frozen_at');
    }

    private function markShopeeFulfilmentWarehouseFrozenIfNeeded(MarketplaceChannelOrder $order): bool
    {
        if (! $this->hasFulfilmentWarehouseFrozenColumn()
            || filled($order->fulfilment_warehouse_frozen_at ?? null)) {
            return false;
        }

        if ((int) ($order->aria_warehouse_id ?? 0) <= 0) {
            return false;
        }

        $order->fulfilment_warehouse_frozen_at = now();

        return true;
    }

    private function realignOnOrderIfPickupWarehouseMoved(
        MarketplaceChannelOrder $order,
        int $previousAriaWarehouseId,
    ): void {
        if ($previousAriaWarehouseId <= 0) {
            return;
        }

        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return;
        }

        $order->refresh();
        $newAriaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($newAriaWarehouseId <= 0 || $newAriaWarehouseId === $previousAriaWarehouseId) {
            return;
        }

        $this->pickupOnOrderRealign->realignAfterPickupMove(
            $order,
            $previousAriaWarehouseId,
            $newAriaWarehouseId,
        );
    }

    private function normalizePlatformLocationForLog(mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $normalized = strtoupper(trim((string) $value));

        return $normalized !== '' ? $normalized : null;
    }

    private function normalizePlatformWarehouseForLog(mixed $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    private function orderHasPersistedShopeePickupKey(MarketplaceChannelOrder $order): bool
    {
        if ($this->hasPlatformLocationColumn() && filled($order->platform_location_id ?? null)) {
            return true;
        }

        if ($this->hasPlatformWarehouseColumn() && filled($order->platform_warehouse_id ?? null)) {
            return true;
        }

        return false;
    }

    /**
     * Same enrichment as /omnichannel/shopee/{ordersn} so list hydrate has warehouse keys without a manual shadow visit.
     *
     * @param  Collection<int, MarketplaceChannelOrder>  $orders
     */
    private function prefetchStaleShopeeShadowDetails(Collection $orders): void
    {
        if (! Schema::hasTable('marketplace_order_shadows')) {
            return;
        }

        $recorder = app(ShopeeOrderShadowRecorder::class);
        $shopeeOrders = $orders->filter(
            fn (MarketplaceChannelOrder $order) => strtolower((string) $order->channel) === MarketplaceWebhookRecorder::CHANNEL_SHOPEE,
        );

        foreach ($shopeeOrders as $order) {
            $orderRef = trim((string) $order->order_ref);
            if ($orderRef === '') {
                continue;
            }

            $shopId = $this->shopRefToPositiveInt($order->shop_ref);

            $shadow = MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', $orderRef)
                ->first();

            if ($shadow !== null && $shadow->detailFresh()) {
                continue;
            }

            $recorder->recordFromPush(
                $shopId ?? $shadow?->shop_id,
                $orderRef,
                $shadow?->channel_status ?? $order->order_status,
                (int) ($shadow?->last_push_code ?? 3),
            );
        }
    }

    /**
     * @param  Collection<int, MarketplaceChannelOrder>  $orders
     * @return array<string, array<string, mixed>>
     */
    private function loadShadowPushPayloads(Collection $orders): array
    {
        if (! Schema::hasTable('marketplace_order_shadows')) {
            return [];
        }

        $shopeeRefs = $orders
            ->filter(fn (MarketplaceChannelOrder $o) => strtolower((string) $o->channel) === MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
            ->pluck('order_ref')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($shopeeRefs === []) {
            return [];
        }

        $out = [];
        MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->whereIn('external_order_sn', $shopeeRefs)
            ->get(['external_order_sn', 'channel_payload'])
            ->each(function (MarketplaceOrderShadow $shadow) use (&$out): void {
                $sn = (string) $shadow->external_order_sn;
                if ($sn === '' || ! is_array($shadow->channel_payload)) {
                    return;
                }

                $orderRow = $shadow->channel_payload['response']['order_list'][0] ?? null;
                if (! is_array($orderRow)) {
                    return;
                }

                $payload = $this->shopeePersistPayloadFromOrderRow($orderRow);

                if ($this->payloadHasWarehouseHint(MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $payload)) {
                    $out[$sn] = $payload;
                }
            });

        return $out;
    }

    /**
     * Read-only list path: one webhook row per order via {@see MarketplaceChannelOrder::$last_webhook_event_id}
     * (matches pre–slim-payload eager load; avoids scanning full webhook history per order_ref).
     *
     * @param  Collection<int, MarketplaceChannelOrder>  $orders
     * @return array<string, array<string, mixed>>
     */
    private function loadListWebhookPayloadsByLastEventId(Collection $orders): array
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return [];
        }

        $eventIds = $orders
            ->map(fn (MarketplaceChannelOrder $order) => (int) ($order->last_webhook_event_id ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($eventIds === []) {
            return [];
        }

        $out = [];
        MarketplaceWebhookEvent::query()
            ->whereIn('id', $eventIds)
            ->where('signature_ok', true)
            ->get(['id', 'order_ref', 'payload'])
            ->each(function (MarketplaceWebhookEvent $event) use (&$out): void {
                $ref = (string) $event->order_ref;
                if ($ref === '' || isset($out[$ref])) {
                    return;
                }

                $payload = is_array($event->payload) ? $event->payload : null;
                if ($payload !== null) {
                    $out[$ref] = $payload;
                }
            });

        return $out;
    }

    private function tikTokListAriaWarehouseResolvableWithoutPayload(MarketplaceChannelOrder $order): bool
    {
        $shopRef = trim((string) ($order->shop_ref ?? ''));
        if ($shopRef === '') {
            return false;
        }

        if ($this->shopWarehouseResolver->warehouseIdForShopRef($shopRef) <= 0) {
            return false;
        }

        if (! Schema::hasTable('marketplace_warehouse_syncs')) {
            return true;
        }

        $mappedPlatformWarehouses = MarketplaceWarehouseSync::query()
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_TIKTOK)
            ->where('shop_ref', $shopRef)
            ->where('warehouse_id', '>', 0)
            ->where('platform_warehouse_id', '!=', '')
            ->distinct()
            ->count('platform_warehouse_id');

        return $mappedPlatformWarehouses <= 1;
    }

    /**
     * @param  Collection<int, MarketplaceChannelOrder>  $orders
     * @return array<string, array<string, mixed>>
     */
    private function loadWebhookPayloadsWithWarehouseHint(Collection $orders): array
    {
        if (! Schema::hasTable('marketplace_webhook_events')) {
            return [];
        }

        $byChannel = $orders->groupBy(fn (MarketplaceChannelOrder $o) => strtolower((string) $o->channel));
        $out = [];

        foreach ($byChannel as $channel => $group) {
            $refs = $group->pluck('order_ref')->filter()->unique()->values()->all();
            if ($refs === []) {
                continue;
            }

            MarketplaceWebhookEvent::query()
                ->where('channel', $channel)
                ->whereIn('order_ref', $refs)
                ->where('signature_ok', true)
                ->orderByDesc('id')
                ->get(['order_ref', 'payload'])
                ->each(function (MarketplaceWebhookEvent $event) use (&$out, $channel): void {
                    $ref = (string) $event->order_ref;
                    if ($ref === '' || isset($out[$ref])) {
                        return;
                    }
                    $payload = is_array($event->payload) ? $event->payload : null;
                    if ($payload === null || ! $this->payloadHasWarehouseHint($channel, $payload)) {
                        return;
                    }
                    $out[$ref] = $payload;
                });
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasWarehouseHint(string $channel, array $payload): bool
    {
        $channel = strtolower($channel);
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return $this->shopWarehouseResolver->extractShopeePlatformLocationKey($payload) !== null;
        }

        return $this->shopWarehouseResolver->extractPlatformWarehouseIdFromPayload($payload) !== null;
    }

    private function hasAriaWarehouseColumn(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'aria_warehouse_id');
    }

    private function hasPlatformLocationColumn(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'platform_location_id');
    }

    private function hasPlatformWarehouseColumn(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'platform_warehouse_id');
    }

    public function orderNeedsShippingAgentHydration(MarketplaceChannelOrder $order): bool
    {
        if (! $this->hasShippingAgentColumn()) {
            return false;
        }

        if (! filled($order->shipping_agent ?? null)) {
            return true;
        }

        return $this->shippingAgentResolver->storedLabelLooksIncomplete((string) $order->shipping_agent);
    }

    /**
     * Re-resolve kurir from stored shadow / webhook slice without a live API call.
     */
    public function resolveShippingAgentFromStoredPayload(MarketplaceChannelOrder $order): ?string
    {
        if (! $this->hasShippingAgentColumn()) {
            return null;
        }

        $channel = strtolower((string) $order->channel);
        $payload = $this->localWarehousePayloadForOrder($order);
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $shadowRow = $this->shopeeOrderRowFromShadow($order);
            if ($shadowRow !== null) {
                $slice = $this->shopeePersistPayloadFromOrderRow($shadowRow);
                $payload = $payload !== null ? array_replace($payload, $slice) : $slice;
            }
        }

        if ($payload === null) {
            return null;
        }

        return $this->shippingAgentResolver->extractFromChannelPayload($channel, $payload);
    }

    private function hasShippingAgentColumn(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'shipping_agent');
    }

    private function hasTrackingNumberColumn(): bool
    {
        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'tracking_number');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractTrackingFromChannelPayload(string $channel, array $payload): string
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            [$shopeePushData, $shopeeOrderRow] = ShopeeOrderPickupLocation::payloadSlices($payload);
            $rows = array_filter([$shopeeOrderRow, $shopeePushData], fn ($row) => is_array($row) && $row !== []);

            foreach ($rows as $row) {
                $tracking = trim((string) ($row['tracking_number'] ?? ''));
                if ($tracking !== '') {
                    return $tracking;
                }
            }

            $packages = [];
            foreach ($rows as $row) {
                if (is_array($row['package_list'] ?? null)) {
                    $packages = $row['package_list'];
                    break;
                }
            }
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                $pkgTracking = trim((string) ($package['tracking_number'] ?? ''));
                if ($pkgTracking !== '') {
                    return $pkgTracking;
                }
            }

            return '';
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $order = $this->tikTokOrderSliceFromPayload($payload);
            $tracking = trim((string) ($order['tracking_number'] ?? ''));
            if ($tracking !== '') {
                return $tracking;
            }

            $packages = is_array($order['packages'] ?? null) ? $order['packages'] : [];
            foreach ($packages as $package) {
                if (! is_array($package)) {
                    continue;
                }
                $pkgTracking = trim((string) ($package['tracking_number'] ?? ''));
                if ($pkgTracking !== '') {
                    return $pkgTracking;
                }
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function tikTokOrderSliceFromPayload(array $payload): array
    {
        if (is_array($payload['order'] ?? null)) {
            return $payload['order'];
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        if (is_array($data['order_detail'] ?? null)) {
            return $data['order_detail'];
        }

        $orders = $data['orders'] ?? $payload['data']['orders'] ?? null;
        if (is_array($orders)) {
            foreach ($orders as $row) {
                if (is_array($row)) {
                    return $row;
                }
            }
        }

        return $payload;
    }
}
