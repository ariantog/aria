<?php

namespace App\Services\Marketplace\Contracts;

interface MissedPushChannelReconciler
{
    public function channel(): string;

    public function enabled(): bool;

    /**
     * Compare the marketplace's own order list with marketplace_channel_orders.
     *
     * @param  string|null  $onlyShopRef  One shop only (Shopee shop_id / TikTok shop id); null = every mapped shop.
     * @param  int|null  $days  How far back to look; null = the configured default.
     * @param  bool  $ingestGaps  False = only list what is missing.
     * @return array{
     *   shops: int,
     *   shop_refs: list<string>,
     *   orders_seen: int,
     *   gaps_queued: int,
     *   ingested: int,
     *   skipped: int,
     *   ignored: int,
     *   ingest_tried: int,
     *   deferred: int,
     *   errors: list<string>,
     *   found: list<array{shop_ref: string, order_ref: string, order_status: string, outcome: string}>
     * }
     */
    public function reconcile(?string $onlyShopRef = null, ?int $days = null, bool $ingestGaps = true): array;
}
