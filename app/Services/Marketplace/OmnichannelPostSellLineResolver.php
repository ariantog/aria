<?php

namespace App\Services\Marketplace;

use App\Models\Item;
use App\Models\ItemMarketplaceLink;
use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOnOrderPendingLine;
use App\Models\MarketplaceOnOrderReservation;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use App\Support\PageLookupMemo;
use Closure;
use Illuminate\Support\Facades\Schema;

/**
 * Resolve sell lines from shadow storage / on_order reservations (no new marketplace API).
 */
class OmnichannelPostSellLineResolver
{
    /** @var array<string, list<array<string, mixed>>>|null TikTok's lines per order ref; null = not remembering */
    private static ?array $tikTokDetailLines = null;

    public function __construct(
        private ShopeeOrderLineSummary $shopeeLineSummary,
        private TikTokOrderLineSummary $tikTokLineSummary,
        private TikTokShopOpenApiService $tikTokOpenApi,
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
    ) {}

    /**
     * While one order is brought in from TikTok's own answer, every save recomputes its stored flags, and
     * for an order that already left the warehouse each of those reads the lines from TikTok again. TikTok
     * was asked a moment ago: inside $work it is asked for an order's lines once, not once per save.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function askingTikTokOncePerOrder(Closure $work): mixed
    {
        $previous = self::$tikTokDetailLines;
        self::$tikTokDetailLines = [];

        try {
            return $work();
        } finally {
            self::$tikTokDetailLines = $previous;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function linesForOrder(
        MarketplaceChannelOrder $order,
        bool $allowLiveMarketplaceApi = true,
        bool $includeOnOrderFallbacks = true,
    ): array {
        $channel = strtolower((string) $order->channel);
        $orderRef = trim((string) $order->order_ref);

        // A list page asks for the same order's lines several times per row (return lines, stock push
        // buttons, partial return, manual sale): read them once while that page renders.
        $memoKey = 'order_lines:'.$channel.':'.$orderRef.':'.(int) $order->id
            .':'.(int) $allowLiveMarketplaceApi.':'.(int) $includeOnOrderFallbacks;

        return PageLookupMemo::remember($memoKey, function () use ($order, $channel, $orderRef, $allowLiveMarketplaceApi, $includeOnOrderFallbacks): array {
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
                return $this->linesForShopee($orderRef, $includeOnOrderFallbacks);
            }

            if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
                return $this->linesForTikTok($order, $allowLiveMarketplaceApi, $includeOnOrderFallbacks);
            }

            return [];
        });
    }

    /**
     * Whether {@see linesForOrder()} with the live option would ask the marketplace for this order's lines.
     * A list page that reads stored lines only uses it to tell "no lines" from "not asked yet".
     */
    public function liveLinesPossible(MarketplaceChannelOrder $order): bool
    {
        return strtolower((string) $order->channel) === MarketplaceWebhookRecorder::CHANNEL_TIKTOK
            && (bool) config('marketplace.post_sell.fetch_tiktok_lines_on_post', true);
    }

    /**
     * Shadow / webhook / reservation only — no live TikTok or Shopee API.
     */
    public function persistedLinesForOrder(
        MarketplaceChannelOrder $order,
        bool $includeOnOrderFallbacks = true,
    ): array {
        return $this->linesForOrder(
            $order,
            allowLiveMarketplaceApi: false,
            includeOnOrderFallbacks: $includeOnOrderFallbacks,
        );
    }

    /**
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function linesForShopee(string $orderRef, bool $includeOnOrderFallbacks = true): array
    {
        $merged = [];

        if (Schema::hasTable('marketplace_order_shadows')) {
            $shadow = MarketplaceOrderShadow::forOrder(MarketplaceOrderShadow::CHANNEL_SHOPEE, $orderRef);

            if ($shadow !== null) {
                if ($shadow->detailLoaded()) {
                    $orderRow = $shadow->channel_payload['response']['order_list'][0] ?? null;
                    $parsed = $this->shopeeLineSummary->fromOrderRow(is_array($orderRow) ? $orderRow : null);
                    $fromRow = $this->normalizeShopeeLines($parsed['lines'] ?? []);
                    $this->mergePostSellLines($merged, $fromRow, MarketplaceWebhookRecorder::CHANNEL_SHOPEE);
                }

                $fromSummary = $this->linesFromShadowSummary($shadow);
                $this->mergePostSellLines($merged, $fromSummary, MarketplaceWebhookRecorder::CHANNEL_SHOPEE);
            }
        }
        $channel = MarketplaceWebhookRecorder::CHANNEL_SHOPEE;
        if ($includeOnOrderFallbacks) {
            $this->mergeMarketplaceQtyFallbacksWhenNoMarketplaceLines($merged, $channel, $orderRef);
        }

        if ($merged === []) {
            return [];
        }

        $shopRef = $this->shopRefFromShopeeShadow($orderRef);

        return $this->finalizeCrossSourceMergedLines($merged, MarketplaceWebhookRecorder::CHANNEL_SHOPEE, $shopRef);
    }

    /**
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function linesForTikTok(
        MarketplaceChannelOrder $order,
        bool $allowLiveMarketplaceApi,
        bool $includeOnOrderFallbacks = true,
    ): array {
        $channel = MarketplaceWebhookRecorder::CHANNEL_TIKTOK;
        $orderRef = (string) $order->order_ref;

        $merged = [];

        if (Schema::hasTable('marketplace_order_shadows')) {
            $shadow = MarketplaceOrderShadow::forOrder(MarketplaceWebhookRecorder::CHANNEL_TIKTOK, $orderRef);

            if ($shadow !== null) {
                $this->mergePostSellLines(
                    $merged,
                    $this->linesFromTikTokShadowSummary($shadow),
                    $channel,
                );
            }
        }

        $this->mergePostSellLines($merged, $this->linesFromTikTokWebhookHistory($orderRef), $channel);

        if ($allowLiveMarketplaceApi && (bool) config('marketplace.post_sell.fetch_tiktok_lines_on_post', true)) {
            $this->mergePostSellLines($merged, $this->linesFromTikTokOrderDetail($order), $channel);
        }

        if ($includeOnOrderFallbacks) {
            $this->mergeMarketplaceQtyFallbacksWhenNoMarketplaceLines($merged, $channel, $orderRef);
        }

        if ($merged === []) {
            return [];
        }

        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;

        return $this->finalizeCrossSourceMergedLines($merged, $channel, $shopRef);
    }

    /**
     * Newest status-only webhooks often lack line_items; scan recent history for a payload with SKU rows.
     *
     * @return list<array<string, mixed>>
     */
    private function linesFromTikTokWebhookHistory(string $orderRef): array
    {
        if (! Schema::hasTable('marketplace_webhook_events') || $orderRef === '') {
            return [];
        }

        $events = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $orderRef)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        foreach ($events as $event) {
            if (! is_array($event->payload)) {
                continue;
            }
            $skuLines = $this->tikTokLineSummary->fromWebhookPayload($event->payload);
            if ($skuLines === []) {
                $skuLines = $this->tikTokLineSummary->fromOrderDetailResponse($event->payload);
            }
            if ($skuLines === []) {
                continue;
            }

            return array_map(static fn (array $row) => [
                'sku' => $row['sku'],
                'qty' => $row['qty'],
                'amount' => isset($row['amount']) ? (float) $row['amount'] : null,
                'tiktok_shop_product_id' => $row['tiktok_shop_product_id'] ?? null,
                'tiktok_shop_sku_id' => $row['tiktok_shop_sku_id'] ?? null,
            ], $skuLines);
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function linesFromTikTokOrderDetail(MarketplaceChannelOrder $order): array
    {
        $orderRef = trim((string) $order->order_ref);
        if ($orderRef === '') {
            return [];
        }

        if (self::$tikTokDetailLines === null) {
            return $this->fetchTikTokOrderDetailLines($order, $orderRef);
        }

        return self::$tikTokDetailLines[$orderRef] ??= $this->fetchTikTokOrderDetailLines($order, $orderRef);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchTikTokOrderDetailLines(MarketplaceChannelOrder $order, string $orderRef): array
    {
        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
        $ariaWarehouseId = (int) ($order->aria_warehouse_id ?? 0);
        $ariaWarehouseId = $ariaWarehouseId > 0 ? $ariaWarehouseId : null;

        $detail = $this->tikTokOpenApi->getOrderDetail($orderRef, null, $shopRef, $ariaWarehouseId);
        if ($detail === null) {
            return [];
        }

        $skuLines = $this->tikTokLineSummary->fromOrderDetailResponse($detail);
        if ($skuLines === []) {
            return [];
        }

        return array_map(static fn (array $row) => [
            'sku' => $row['sku'],
            'qty' => $row['qty'],
            'amount' => isset($row['amount']) ? (float) $row['amount'] : null,
            'tiktok_shop_product_id' => $row['tiktok_shop_product_id'] ?? null,
            'tiktok_shop_sku_id' => $row['tiktok_shop_sku_id'] ?? null,
        ], $skuLines);
    }

    /**
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function linesFromShadowSummary(MarketplaceOrderShadow $shadow): array
    {
        $summary = $shadow->line_summary;
        if (! is_array($summary)) {
            return [];
        }

        $lines = $summary['lines'] ?? $summary;
        if (! is_array($lines)) {
            return [];
        }

        return $this->normalizeShopeeLines($lines);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function linesFromTikTokShadowSummary(MarketplaceOrderShadow $shadow): array
    {
        $summary = $shadow->line_summary;
        if (! is_array($summary)) {
            return [];
        }

        $lines = $summary['lines'] ?? $summary;
        if (! is_array($lines)) {
            return [];
        }

        $out = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            $qty = (float) ($line['qty'] ?? 0);
            if ($sku === '' || $qty <= 0) {
                continue;
            }
            $amount = isset($line['amount']) ? (float) $line['amount'] : null;
            $row = ['sku' => $sku, 'qty' => $qty, 'amount' => $amount];
            $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
            $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));
            if ($productId !== '') {
                $row['tiktok_shop_product_id'] = $productId;
            }
            if ($skuId !== '') {
                $row['tiktok_shop_sku_id'] = $skuId;
            }
            $out[] = $row;
        }

        if ($out === []) {
            return [];
        }

        return $this->tikTokLineSummary->aggregateNormalizedLines($out);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function normalizeShopeeLines(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
            $qty = (float) ($line['qty'] ?? 0);
            if ($sku === '' || $qty <= 0) {
                continue;
            }
            $amount = isset($line['amount']) ? (float) $line['amount'] : null;
            $row = ['sku' => $sku, 'qty' => $qty, 'amount' => $amount];
            [$shopeeItemId, $shopeeModelId] = $this->shopeeCatalogIdsFromLine($line);
            if ($shopeeItemId > 0) {
                $row['shopee_item_id'] = $shopeeItemId;
            }
            if ($shopeeModelId > 0) {
                $row['shopee_model_id'] = $shopeeModelId;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @return list<array{sku: string, qty: float, amount: float|null}>
     */
    private function linesFromReservations(string $channel, string $orderRef): array
    {
        if (! Schema::hasTable('marketplace_on_order_reservations')) {
            return [];
        }

        $rows = MarketplaceOnOrderReservation::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $items = Item::query()
            ->whereIn('id', $rows->pluck('item_id')->map(fn ($id) => (int) $id)->unique()->all())
            ->get(['id', 'code', 'shopee_item_id', 'shopee_model_id', 'tiktok_shop_product_id', 'tiktok_shop_sku_id'])
            ->keyBy('id');

        $out = [];
        foreach ($rows as $row) {
            $item = $items->get((int) $row->item_id);
            $sku = strtoupper(trim((string) ($item?->code ?? '')));
            $qty = (float) $row->qty;
            if ($sku === '' || $qty <= 0) {
                continue;
            }
            // Keep Aria identity only — do not copy items.* marketplace catalog ids onto the line.
            // Those ids are often a legacy single-listing default and create a second tt:/sp: merge key
            // alongside webhook/API rows for the same physical unit (seller_sku may differ).
            $out[] = [
                'sku' => $sku,
                'qty' => $qty,
                'amount' => null,
                'item_id' => (int) $row->item_id,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{0: int, 1: int}
     */
    private function shopeeCatalogIdsFromLine(array $line): array
    {
        $shopeeItemId = isset($line['shopee_item_id']) ? (int) $line['shopee_item_id'] : 0;
        $shopeeModelId = isset($line['shopee_model_id']) ? (int) $line['shopee_model_id'] : 0;

        if ($shopeeItemId <= 0 && isset($line['item_id'])) {
            $candidate = (int) $line['item_id'];
            if ($candidate >= 100_000_000) {
                $shopeeItemId = $candidate;
            }
        }

        if ($shopeeModelId <= 0 && isset($line['model_id'])) {
            $candidate = (int) $line['model_id'];
            if ($candidate > 0) {
                $shopeeModelId = $candidate;
            }
        }

        return [$shopeeItemId, $shopeeModelId];
    }

    /**
     * Open on_order pending rows (unlinked marketplace ids queued for reserve after item link).
     *
     * @return list<array<string, mixed>>
     */
    private function linesFromOnOrderPendingLines(string $channel, string $orderRef): array
    {
        if (! Schema::hasTable('marketplace_on_order_pending_lines')) {
            return [];
        }

        $channel = strtolower(trim($channel));
        $orderRef = trim($orderRef);
        if ($orderRef === '') {
            return [];
        }

        $rows = MarketplaceOnOrderPendingLine::query()
            ->where('channel', $channel)
            ->where('order_ref', $orderRef)
            ->whereNull('resolved_at')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            $rows = MarketplaceOnOrderPendingLine::query()
                ->where('channel', $channel)
                ->where('order_ref', $orderRef)
                ->whereNotNull('resolved_at')
                ->orderByDesc('resolved_at')
                ->orderBy('id')
                ->get();
        }

        if ($rows->isEmpty()) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $qty = (float) $row->qty;
            if ($qty <= 0) {
                continue;
            }

            if (! $this->pendingLineHasResolvableIdentity($channel, $row)) {
                continue;
            }

            $line = [
                'sku' => strtoupper(trim((string) $row->seller_sku)),
                'qty' => $qty,
                'amount' => null,
            ];

            if ((int) $row->shopee_item_id > 0) {
                $line['shopee_item_id'] = (int) $row->shopee_item_id;
            }
            if ((int) $row->shopee_model_id > 0) {
                $line['shopee_model_id'] = (int) $row->shopee_model_id;
            }
            if (trim((string) $row->tiktok_shop_product_id) !== '') {
                $line['tiktok_shop_product_id'] = (string) $row->tiktok_shop_product_id;
            }
            if (trim((string) $row->tiktok_shop_sku_id) !== '') {
                $line['tiktok_shop_sku_id'] = (string) $row->tiktok_shop_sku_id;
            }

            $out[] = $line;
        }

        return $out;
    }

    private function pendingLineHasResolvableIdentity(string $channel, MarketplaceOnOrderPendingLine $row): bool
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return (int) $row->shopee_item_id > 0 && (int) $row->shopee_model_id > 0;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $productId = trim((string) $row->tiktok_shop_product_id);
            $skuId = trim((string) $row->tiktok_shop_sku_id);

            return $productId !== '' && $skuId !== '';
        }

        return false;
    }

    /**
     * @param  array<string, array<string, mixed>>  $merged
     * @param  list<array<string, mixed>>  $lines
     */
    /**
     * Pending ingest rows and on_order reservations are last-resort when shadow/webhook/detail produced zero lines.
     * Never union them on top of marketplace JSON (avoids duplicate units when multiple item_marketplace_links exist).
     *
     * @param  array<string, array<string, mixed>>  $merged
     */
    private function mergeMarketplaceQtyFallbacksWhenNoMarketplaceLines(
        array &$merged,
        string $channel,
        string $orderRef,
    ): void {
        if ($merged !== []) {
            return;
        }

        $this->mergePostSellLines(
            $merged,
            $this->linesFromOnOrderPendingLines($channel, $orderRef),
            $channel,
        );

        $this->mergePostSellLines(
            $merged,
            $this->linesFromReservations($channel, $orderRef),
            $channel,
        );
    }

    private function mergePostSellLines(array &$merged, array $lines, string $channel): void
    {
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $key = $this->postSellLineMergeKey($channel, $line);
            if ($key === '') {
                continue;
            }

            if (! isset($merged[$key])) {
                $merged[$key] = $line;

                continue;
            }

            if ($this->postSellLineIsRicher($line, $merged[$key])) {
                $merged[$key] = $this->combinePostSellLineRows($line, $merged[$key]);
            } else {
                $merged[$key] = $this->combinePostSellLineRows($merged[$key], $line);
            }
        }
    }

    /**
     * Collapse sku:-only (or aria item_id) aliases into catalog-id rows without summing duplicate-source qty.
     *
     * @param  array<string, array<string, mixed>>  $merged
     * @return list<array<string, mixed>>
     */
    private function finalizeCrossSourceMergedLines(array $merged, string $channel, ?string $shopRef): array
    {
        if ($merged === []) {
            return [];
        }

        $catalogKeys = [];
        $weakKeys = [];
        foreach (array_keys($merged) as $key) {
            if (str_starts_with($key, 'tt:') || str_starts_with($key, 'sp:')) {
                $catalogKeys[] = $key;
            } elseif (str_starts_with($key, 'sku:')) {
                $weakKeys[] = $key;
            }
        }

        $ariaIdByKey = [];
        foreach ($merged as $key => $line) {
            $ariaIdByKey[$key] = $this->resolveAriaItemIdForPostSellLine($channel, $line, $shopRef);
        }

        /** @var array<int, list<string>> $catalogKeysByAriaId */
        $catalogKeysByAriaId = [];
        foreach ($catalogKeys as $key) {
            $ariaId = $ariaIdByKey[$key] ?? 0;
            if ($ariaId > 0) {
                $catalogKeysByAriaId[$ariaId][] = $key;
            }
        }

        $keysToRemove = [];

        foreach ($weakKeys as $weakKey) {
            if (in_array($weakKey, $keysToRemove, true)) {
                continue;
            }

            $weakLine = $merged[$weakKey];
            $weakQty = (float) ($weakLine['qty'] ?? 0);
            $weakAriaId = $ariaIdByKey[$weakKey] ?? 0;
            $weakSku = strtoupper(trim((string) ($weakLine['sku'] ?? '')));

            $matchedCatalogKeys = [];
            foreach ($catalogKeys as $catalogKey) {
                if (in_array($catalogKey, $keysToRemove, true)) {
                    continue;
                }
                $catalogSku = strtoupper(trim((string) ($merged[$catalogKey]['sku'] ?? '')));
                if ($weakSku !== '' && $weakSku === $catalogSku) {
                    $matchedCatalogKeys[] = $catalogKey;
                }
            }

            if ($weakAriaId > 0 && isset($catalogKeysByAriaId[$weakAriaId])) {
                foreach ($catalogKeysByAriaId[$weakAriaId] as $catalogKey) {
                    if (! in_array($catalogKey, $matchedCatalogKeys, true)) {
                        $matchedCatalogKeys[] = $catalogKey;
                    }
                }
            }

            $matchedCatalogKeys = array_values(array_unique($matchedCatalogKeys));

            if ($matchedCatalogKeys === []) {
                continue;
            }

            $catalogQtySum = 0.0;
            foreach ($matchedCatalogKeys as $catalogKey) {
                $catalogQtySum += (float) ($merged[$catalogKey]['qty'] ?? 0);
            }

            if (count($matchedCatalogKeys) === 1) {
                $catalogKey = $matchedCatalogKeys[0];
                $merged[$catalogKey] = $this->combinePostSellLineRows($merged[$catalogKey], $weakLine);
                $keysToRemove[] = $weakKey;

                continue;
            }

            if ($catalogQtySum >= $weakQty && $weakQty > 0) {
                $keysToRemove[] = $weakKey;
            }
        }

        /** @var array<int, string> $keptWeakByAriaId */
        $keptWeakByAriaId = [];
        foreach ($weakKeys as $weakKey) {
            if (in_array($weakKey, $keysToRemove, true)) {
                continue;
            }

            $ariaId = $ariaIdByKey[$weakKey] ?? 0;
            if ($ariaId <= 0) {
                continue;
            }

            if (! isset($keptWeakByAriaId[$ariaId])) {
                $keptWeakByAriaId[$ariaId] = $weakKey;

                continue;
            }

            $keepKey = $keptWeakByAriaId[$ariaId];
            $merged[$keepKey] = $this->combinePostSellLineRows($merged[$keepKey], $merged[$weakKey]);
            $keysToRemove[] = $weakKey;
        }

        $this->collapseRedundantCatalogKeysForSameAriaItem(
            $merged,
            $channel,
            $shopRef,
            $catalogKeys,
            $ariaIdByKey,
            $keysToRemove,
        );

        foreach (array_unique($keysToRemove) as $removeKey) {
            unset($merged[$removeKey]);
        }

        return array_values($merged);
    }

    /**
     * Merge multiple tt:/sp: keys that resolve to the same Aria item but are not distinct linked listings.
     * Uses max qty per combine (never sum duplicate-source units).
     *
     * @param  array<string, array<string, mixed>>  $merged
     * @param  list<string>  $catalogKeys
     * @param  array<string, int>  $ariaIdByKey
     * @param  list<string>  $keysToRemove
     */
    private function collapseRedundantCatalogKeysForSameAriaItem(
        array &$merged,
        string $channel,
        ?string $shopRef,
        array $catalogKeys,
        array $ariaIdByKey,
        array &$keysToRemove,
    ): void {
        /** @var array<int, list<string>> $keysByAria */
        $keysByAria = [];
        foreach ($catalogKeys as $key) {
            if (in_array($key, $keysToRemove, true)) {
                continue;
            }
            $ariaId = $ariaIdByKey[$key] ?? 0;
            if ($ariaId <= 0) {
                continue;
            }
            $keysByAria[$ariaId][] = $key;
        }

        foreach ($keysByAria as $ariaItemId => $keys) {
            $keys = array_values(array_filter(
                $keys,
                fn (string $key) => ! in_array($key, $keysToRemove, true),
            ));
            if (count($keys) <= 1) {
                continue;
            }

            if ($this->catalogKeysAreDistinctLinkedListings($channel, $shopRef, $ariaItemId, $keys, $merged)) {
                continue;
            }

            $keepKey = $this->pickRichestMergedLineKey($keys, $merged);
            foreach ($keys as $key) {
                if ($key === $keepKey) {
                    continue;
                }
                $merged[$keepKey] = $this->combinePostSellLineRows($merged[$keepKey], $merged[$key]);
                $keysToRemove[] = $key;
            }
        }
    }

    /**
     * @param  list<string>  $catalogKeys
     * @param  array<string, array<string, mixed>>  $merged
     */
    private function catalogKeysAreDistinctLinkedListings(
        string $channel,
        ?string $shopRef,
        int $ariaItemId,
        array $catalogKeys,
        array $merged,
    ): bool {
        $pairKeys = [];
        foreach ($catalogKeys as $key) {
            $pair = $this->lineCatalogPairKey($channel, $merged[$key]);
            if ($pair !== '') {
                $pairKeys[$pair] = true;
            }
        }

        if (count($pairKeys) < 2) {
            return false;
        }

        if (! Schema::hasTable('item_marketplace_links')) {
            return count($pairKeys) >= 2;
        }

        $links = ItemMarketplaceLink::query()
            ->where('item_id', $ariaItemId)
            ->where('channel', $channel)
            ->get();

        if ($links->isEmpty()) {
            return false;
        }

        $matchedDistinctLinks = 0;
        foreach (array_keys($pairKeys) as $pairKey) {
            foreach ($links as $link) {
                if ($this->linkMatchesCatalogPairKey($channel, $link, $pairKey, $shopRef)) {
                    $matchedDistinctLinks++;

                    break;
                }
            }
        }

        return $matchedDistinctLinks >= 2 && $matchedDistinctLinks === count($pairKeys);
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function lineCatalogPairKey(string $channel, array $line): string
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
            $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));

            return $productId !== '' && $skuId !== '' ? $productId.':'.$skuId : '';
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $itemId = (int) ($line['shopee_item_id'] ?? 0);
            $modelId = (int) ($line['shopee_model_id'] ?? 0);

            return $itemId > 0 && $modelId > 0 ? $itemId.':'.$modelId : '';
        }

        return '';
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, array<string, mixed>>  $merged
     */
    private function pickRichestMergedLineKey(array $keys, array $merged): string
    {
        $keep = $keys[0];
        foreach ($keys as $key) {
            if ($this->postSellLineIsRicher($merged[$key], $merged[$keep])) {
                $keep = $key;
            }
        }

        return $keep;
    }

    private function linkMatchesCatalogPairKey(
        string $channel,
        ItemMarketplaceLink $link,
        string $pairKey,
        ?string $shopRef,
    ): bool {
        $shopRef = $shopRef ?? '';
        $linkShop = (string) ($link->shop_ref ?? '');
        if ($shopRef !== '' && $linkShop !== '' && $linkShop !== $shopRef) {
            return false;
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            [$productId, $skuId] = array_pad(explode(':', $pairKey, 2), 2, '');

            return trim((string) $link->tiktok_shop_product_id) === $productId
                && trim((string) $link->tiktok_shop_sku_id) === $skuId;
        }

        [$itemId, $modelId] = array_pad(explode(':', $pairKey, 2), 2, '');

        return (int) $link->shopee_item_id === (int) $itemId
            && (int) $link->shopee_model_id === (int) $modelId;
    }

    /**
     * @param  array<string, mixed>  $primary  Preferred row (catalog / amount-bearing)
     * @param  array<string, mixed>  $secondary
     * @return array<string, mixed>
     */
    private function combinePostSellLineRows(array $primary, array $secondary): array
    {
        $out = $primary;
        $out['qty'] = max((float) ($primary['qty'] ?? 0), (float) ($secondary['qty'] ?? 0));

        if (! array_key_exists('amount', $out) || $out['amount'] === null) {
            if (array_key_exists('amount', $secondary) && $secondary['amount'] !== null) {
                $out['amount'] = $secondary['amount'];
            }
        }

        if (isset($secondary['item_id']) && ! isset($out['item_id'])) {
            $out['item_id'] = $secondary['item_id'];
        }

        foreach (['tiktok_shop_product_id', 'tiktok_shop_sku_id', 'shopee_item_id', 'shopee_model_id', 'sku'] as $field) {
            if (filled($secondary[$field] ?? null) && ! filled($out[$field] ?? null)) {
                $out[$field] = $secondary[$field];
            }
        }

        $primarySku = strtoupper(trim((string) ($primary['sku'] ?? '')));
        $secondarySku = strtoupper(trim((string) ($secondary['sku'] ?? '')));
        if ($primarySku === '' && $secondarySku !== '') {
            $out['sku'] = $secondarySku;
        }

        return $out;
    }

    /**
     * Resolve Aria items.id for cross-source dedupe only (SKU lookup allowed here; native post matcher stays strict).
     *
     * @param  array<string, mixed>  $line
     */
    private function resolveAriaItemIdForPostSellLine(string $channel, array $line, ?string $shopRef): int
    {
        if (isset($line['item_id'])) {
            $candidate = (int) $line['item_id'];
            if ($candidate > 0 && $candidate < 100_000_000) {
                return $candidate;
            }
        }

        $item = $this->marketplaceLinkResolver->resolveItemForLine($channel, $line, $shopRef);
        if ($item !== null) {
            return (int) $item->id;
        }

        $sku = trim((string) ($line['sku'] ?? ''));
        if ($sku !== '') {
            return PageLookupMemo::remember('item_id_by_sku:'.$sku, static function () use ($sku): int {
                $bySku = Item::findBySku($sku);

                return $bySku !== null ? (int) $bySku->id : 0;
            });
        }

        return 0;
    }

    private function shopRefFromShopeeShadow(string $orderRef): ?string
    {
        if ($orderRef === '' || ! Schema::hasTable('marketplace_order_shadows')) {
            return null;
        }

        $shadow = MarketplaceOrderShadow::forOrder(MarketplaceOrderShadow::CHANNEL_SHOPEE, $orderRef);

        if ($shadow === null) {
            return null;
        }

        $shopId = (int) ($shadow->shop_id ?? 0);

        return $shopId > 0 ? (string) $shopId : null;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function postSellLineMergeKey(string $channel, array $line): string
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
            $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));
            if ($productId !== '' && $skuId !== '') {
                return 'tt:'.$productId.':'.$skuId;
            }
        }

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $itemId = (int) ($line['shopee_item_id'] ?? 0);
            $modelId = (int) ($line['shopee_model_id'] ?? 0);
            if ($itemId > 0 && $modelId > 0) {
                return 'sp:'.$itemId.':'.$modelId;
            }
        }

        $sku = strtoupper(trim((string) ($line['sku'] ?? '')));
        if ($sku === '') {
            return '';
        }

        return 'sku:'.$sku;
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $existing
     */
    private function postSellLineIsRicher(array $candidate, array $existing): bool
    {
        if (isset($candidate['item_id']) && ! isset($existing['item_id'])) {
            return true;
        }

        if (isset($candidate['amount']) && ! isset($existing['amount'])) {
            return true;
        }

        foreach (['tiktok_shop_product_id', 'tiktok_shop_sku_id', 'shopee_item_id', 'shopee_model_id'] as $field) {
            if (filled($candidate[$field] ?? null) && ! filled($existing[$field] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
