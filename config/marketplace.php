<?php

return [

    /**
     * Increment warehouse_item.on_order on paid/awaiting-shipment marketplace signals (Shopee push + TikTok webhooks).
     * Unified gate (not per-channel). Default on; set MARKETPLACE_ON_ORDER_ENABLED=false to disable.
     */
    /**
     * Hourly cron + manual batch on Shopee/TikTok Auto Link pages.
     * Default off — enable per channel when ops want automatic SKU matching; manual link tabs stay available.
     */
    'item_auto_link' => [
        'shopee' => filter_var(
            env('MARKETPLACE_SHOPEE_ITEM_AUTO_LINK_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'tiktok' => filter_var(
            env('MARKETPLACE_TIKTOK_ITEM_AUTO_LINK_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    'on_order' => [
        'enabled' => filter_var(
            env('MARKETPLACE_ON_ORDER_ENABLED', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        /** Domestic Shopee ID + TikTok cross-channel listing after reserve (UI toggle overrides when set). */
        'cross_channel_listing_sync' => filter_var(
            env('MARKETPLACE_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /**
         * An unpaid order reserves stock on arrival. One that has had no news for this many hours is read
         * again from the marketplace, in case the "payment expired" or "paid" push was missed
         * (app:reconcile-omnichannel-buyer-cancel, MarketplaceUnpaidOrderRecheck).
         */
        'unpaid_recheck_after_hours' => (int) env('MARKETPLACE_UNPAID_RECHECK_AFTER_HOURS', 24),
        /**
         * A paid order that still waits to be shipped and has had no news for this many hours is read again
         * from the marketplace, in case the "cancelled" or "shipped" push was lost
         * (app:reconcile-omnichannel-buyer-cancel, MarketplacePaidOrderRecheck).
         */
        'paid_recheck_after_hours' => (int) env('MARKETPLACE_PAID_RECHECK_AFTER_HOURS', 24),
    ],

    /**
     * Shopee FLEXI export (MY/SG/…) — on_order reserve, staging MOVE, listing sync, escrow SELL.
     */
    'flexi' => [
        'auto_staging_move' => filter_var(
            env('SHOPEE_FLEXI_AUTO_STAGING_MOVE', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        'on_order_listing_sync' => filter_var(
            env('SHOPEE_FLEXI_ON_ORDER_LISTING_SYNC', true),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    /**
     * Detect platform orders missing from marketplace_channel_orders (missed push / relay gap).
     * Does not replay status churn for orders already in Aria.
     */
    'missed_push_reconcile' => [
        'enabled' => filter_var(
            env('MARKETPLACE_MISSED_PUSH_RECONCILE_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'days' => 14,
        'max_days' => 30,
        // Orders brought in per marketplace in one run; the rest wait for the next run (keeps the cron pass short).
        'max_ingest_per_run' => 200,
        'shopee' => [
            // UNPAID..SHIPPED only — no COMPLETED/CANCEL churn; RETRY_SHIP invalid for get_order_list filter.
            'order_statuses' => [
                'UNPAID',
                'READY_TO_SHIP',
                'PROCESSED',
                'SHIPPED',
            ],
        ],
        /**
         * TikTok Shop + Tokopedia (one order list per shop). Every order created inside the window is
         * compared; a missing one is brought in whatever its status, except the ignored ones.
         */
        'tiktok' => [
            'enabled' => filter_var(
                env('MARKETPLACE_MISSED_PUSH_RECONCILE_TIKTOK_ENABLED', true),
                FILTER_VALIDATE_BOOLEAN
            ),
            // A cancelled order Aria never had holds no stock and needs no work.
            'ignored_statuses' => ['CANCELLED'],
            // An order placed a moment ago may still have its webhook on the way.
            'min_age_minutes' => 30,
            // Orders per Get Order List page.
            'page_size' => 50,
        ],
    ],

    'webhook' => [
        /**
         * Dual-write Shopee/TikTok deliveries to marketplace_webhook_events / marketplace_channel_orders
         * while legacy inbox tables remain authoritative for existing UIs (PR1).
         *
         * Env-only on aria3 for cutover safety; default true when unset (dual-write on).
         */
        'unified_storage' => filter_var(
            env('MARKETPLACE_WEBHOOK_UNIFIED_STORAGE', true),
            FILTER_VALIDATE_BOOLEAN
        ),

        /**
         * Default retention for marketplace:prune-webhook-events (days).
         * Also applies to legacy shopee_push_inbox and tiktok_shop_webhook_inbox (created_at).
         */
        'events_retention_days' => 90,
    ],

    /**
     * Maintainer Fetch order UI / marketplace:pull-order batch pacing.
     */
    'fetch_order' => [
        'batch_max_refs' => max(1, (int) env('MARKETPLACE_FETCH_ORDER_BATCH_MAX', 50)),
        'batch_delay_ms' => max(0, (int) env('MARKETPLACE_FETCH_ORDER_BATCH_DELAY_MS', 250)),
    ],

    /**
     * Map platform-native order_status strings to coarse ops buckets (UI chips).
     * Tokopedia rows use TikTok vocabulary via commerce_platform=TOKOPEDIA.
     */
    /**
     * Native marketplace SELL posting (replaces jubelio:order-jubelio-to-aria for enabled channels).
     *
     * Gate shipped: Shopee SHIPPED, TO_CONFIRM_RECEIVE, COMPLETED; TikTok/Tokopedia IN_TRANSIT family + COMPLETED.
     * Runtime gate is always shipped (AWB print in Aria is ops-only).
     */
    'post_sell' => [
        'enabled' => filter_var(
            env('OMNICHANNEL_POST_SELLS', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        'dry_run' => filter_var(
            env('OMNICHANNEL_POST_SELL_DRY_RUN', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'gate' => 'shipped',
        /**
         * NOT a limit on posting (ari, 2027-01-02): an order without a SELL is posted at any age. Only the
         * window of the dashboard numbers and of a few maintenance scans, and the age after which a FLEXI
         * order needs its own MOVE. See doc/omnichannel.md ("No age limit on a SELL").
         */
        'max_age_days' => 30,
        'batch_size' => 25,
        /** Maintainer drain: max rows processed per run (--drain or explicit --max-per-run). */
        'max_per_run' => (int) env('OMNICHANNEL_POST_SELL_MAX_PER_RUN', 500),
        'channels' => ['shopee', 'tiktok'],
        /** When true, post-sell customer resolution may fall back to jubeliosyncs (legacy cutover). Default false. */
        'fallback_jubelio_customer' => filter_var(
            env('OMNICHANNEL_POST_SELL_FALLBACK_JUBELIO_CUSTOMER', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        /** When webhook/reservation lines are empty, TikTok/Tokopedia post path may call get_order_detail once. */
        'fetch_tiktok_lines_on_post' => filter_var(
            env('OMNICHANNEL_POST_SELL_FETCH_TIKTOK_LINES', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        /** Fetch shadow / TikTok detail once per batch before attempting post (same cron tick). */
        'prefetch_lines_before_post' => filter_var(
            env('OMNICHANNEL_POST_SELL_PREFETCH_LINES', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        /** Re-apply Shopee pickup / aria gudang from shadow or API immediately before native SELL post. */
        'refresh_shopee_warehouse_before_post' => filter_var(
            env('OMNICHANNEL_POST_SELL_REFRESH_SHOPEE_WAREHOUSE', true),
            FILTER_VALIDATE_BOOLEAN
        ),
        /** When stored shadow detail is missing or stale, call get_order_detail during post-sell refresh. */
        'refresh_shopee_warehouse_api_on_post' => filter_var(
            env('OMNICHANNEL_POST_SELL_REFRESH_SHOPEE_WAREHOUSE_API', true),
            FILTER_VALIDATE_BOOLEAN
        ),

        /**
         * TikTok Get Order Detail only: when true, missing line_items quantity → qty 1 per row (202507 unit-row shape).
         * Webhook payloads never use this default (fail closed on missing qty). Default on; set env false only for strict debug.
         */
        'tiktok_unit_line_qty_default' => filter_var(
            env('OMNICHANNEL_POST_SELL_TIKTOK_UNIT_LINE_QTY', true),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    /**
     * Native marketplace RETURN posting (cancelled / buyer-return statuses; requires linked SELL).
     */
    /**
     * Statuses "Tandai selesai" closes outside the Error tab (no native RETURN post).
     */
    'ops_manual_finish' => [
        'shopee_statuses' => ['TO_RETURN'],
        'tiktok_statuses' => [],
        'tokopedia_statuses' => [],
    ],

    /**
     * @deprecated Kurir catalog and aliases live in omnichannel_courier_mappings (Settings → Kurir mapping)
     *
     * @var list<string>
     */
    'kurir_filter_catalog' => [],

    /** Synchronous Minta AWB POST must finish before Nginx/Cloudflare (~30–60s). */
    'awb_prepare' => [
        'max_request_seconds' => max(10, min(55, (int) env('MARKETPLACE_AWB_PREPARE_MAX_REQUEST_SECONDS', 28))),
    ],

    'ready_to_ship_clear' => [
        /** No AWB trail + age ≥ N days → allow Sudah diserahkan kurir outside Siap kirim tab. */
        'legacy_handoff_min_age_days' => (int) env('OMNICHANNEL_LEGACY_COURIER_HANDOFF_MIN_AGE_DAYS', 14),
        /** Return / request-batal without material AWB — skip min-age (e.g. Shopee TO_RETURN from order ref date). */
        'legacy_handoff_skip_age_shopee_statuses' => ['TO_RETURN', 'IN_CANCEL'],
        'legacy_handoff_skip_age_tiktok_statuses' => ['CANCEL', 'CANCELLED', 'CANCELED'],
    ],

    'post_return' => [
        'enabled' => filter_var(
            env('OMNICHANNEL_POST_RETURNS', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'dry_run' => filter_var(
            env('OMNICHANNEL_POST_RETURN_DRY_RUN', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'batch_size' => 25,
        'channels' => ['shopee', 'tiktok', 'tokopedia'],
        'require_physical_verify' => true,
        'shopee_statuses' => ['TO_RETURN', 'IN_CANCEL', 'CANCELLED', 'CANCELED'],
        'tiktok_statuses' => ['CANCEL', 'CANCELLED', 'CANCELED'],
    ],

    /**
     * Omnichannel hub / orders dashboard stat cards (post-sell snapshot, ops buckets, shadow compare).
     */
    'dashboard_cache' => [
        'post_sell_fresh_seconds' => 180,
        /** Ops tab counts read from omnichannel_stats; refresh cron every 5 min. */
        'ops_stats_fresh_seconds' => (int) env('OMNICHANNEL_OPS_STATS_FRESH_SECONDS', env('OMNICHANNEL_OPS_SNAPSHOT_FRESH_SECONDS', 300)),
        'ops_bucket_ttl_seconds' => 90,
        /** Max one ops tab version bump per window (webhook bursts share one invalidation). */
        'ops_bucket_bust_debounce_seconds' => (int) env('OMNICHANNEL_OPS_BUCKET_BUST_DEBOUNCE', 15),
        /** When true, HTTP cache miss runs aggregate inline (tests); default queues RefreshOmnichannelOpsBucketStatsJob on lock contention. */
        'ops_bucket_sync_warm' => filter_var(env('OMNICHANNEL_OPS_BUCKET_SYNC_WARM', false), FILTER_VALIDATE_BOOL),
        'compare_stats_ttl_seconds' => 120,
        'shop_warehouse_resolver_ttl_seconds' => 120,
    ],

    /**
     * Pilot: push Aria-computed listing sellable to marketplaces (no warehouse_item writes).
     */
    'listing_push' => [
        'idempotency_ttl_minutes' => 120,
    ],

    'webhook_status_buckets' => [
        'shopee' => [
            'UNPAID' => 'unpaid',
            'READY_TO_SHIP' => 'awaiting_shipment',
            'PROCESSED' => 'awaiting_shipment',
            'RETRY_SHIP' => 'awaiting_shipment',
            'SHIPPED' => 'in_transit',
            'TO_CONFIRM_RECEIVE' => 'in_transit',
            'IN_CANCEL' => 'cancelled',
            'CANCELLED' => 'cancelled',
            'CANCELED' => 'cancelled',
            'TO_RETURN' => 'other',
            'COMPLETED' => 'completed',
        ],
        'tiktok' => [
            'UNPAID' => 'unpaid',
            'ON_HOLD' => 'unpaid',
            'AWAITING_SHIPMENT' => 'awaiting_shipment',
            'AWAITING_COLLECTION' => 'awaiting_shipment',
            'PARTIALLY_SHIPPING' => 'in_transit',
            'IN_TRANSIT' => 'in_transit',
            'DELIVERED' => 'in_transit',
            'COMPLETED' => 'completed',
            'CANCEL' => 'cancelled',
            'CANCELLED' => 'cancelled',
            'CANCELED' => 'cancelled',
        ],
        'tokopedia' => [
            'UNPAID' => 'unpaid',
            'ON_HOLD' => 'unpaid',
            'AWAITING_SHIPMENT' => 'awaiting_shipment',
            'AWAITING_COLLECTION' => 'awaiting_shipment',
            'PARTIALLY_SHIPPING' => 'in_transit',
            'IN_TRANSIT' => 'in_transit',
            'DELIVERED' => 'in_transit',
            'COMPLETED' => 'completed',
            'CANCEL' => 'cancelled',
            'CANCELLED' => 'cancelled',
            'CANCELED' => 'cancelled',
        ],
    ],

];
