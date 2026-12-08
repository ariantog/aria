# Omnichannel dashboard stat cache

Performance model follows **Jubelio index** (`JubelioController@index`): one bounded SQL aggregate for tab cards + paginated list — no per-card COUNT loop and no full-table KPI scan on page load.

## Current orders (`/omnichannel/orders?view=orders`)

**Default URL (no query):** `ops_bucket=unprocessed` (Siap proses), **50** rows/page, **no** rolling 7-day date filter. **Semua** (`ops_bucket=all`) and explicit **From/To** dates use the 7-day default window unless the user sets dates. Order ref / resi search skips the date window as before.

| Piece | Behavior |
|-------|----------|
| **Ops tab cards** | `OmnichannelOpsBucketStatsCache::countBuckets()` reads flat **`omnichannel_stats`** rows for the normalized scope (`OmnichannelStatsScope`: channel, warehouse_id, shop/order ref, date window) and maps each `stat_code` to card counts. **HTTP cache miss:** DB rows when present; else legacy Redis stale; else **one synchronous aggregate** (UPSERT one row per `stat_code` + short Redis TTL) under a warm lock, or queue `RefreshOmnichannelOpsBucketStatsJob` + zeros only when another request holds the lock. Scheduled refresh every **5 minutes**: `omnichannel:refresh-dashboard-snapshots` (`OmnichannelRefreshOpsBucketStatsCommand` → `OmnichannelStatsRefreshCatalog` scopes). Aged stats (`ops_stats_fresh_seconds`, default **300s**) → last counts + stale hint + queue. Force sync on every hit: `ops_bucket_sync_warm` (tests). Aggregate uses indexed `ops_bucket_code` when present. The removed **`omnichannel_orders_dashboard_snapshots`** JSON table is not used. |
| **Ops cache invalidation** | `MarketplaceChannelOrderObserver` bumps `OmnichannelDashboardCacheBuster` ops version only when ops-bucket fields change (`order_status`, AWB columns, `posted_transaction_id`, … — not `last_event_at` alone). Bumps are **debounced** (`ops_bucket_bust_debounce_seconds`, default **15s**, `Cache::add` lock) so webhook bursts do not force a cold aggregate on every page view. |
| **Native posted** | Ops aggregate may count `posted_transaction_id > 0` as a lightweight hint; **post-sell KPI “Posted”** uses `OmnichannelSellPostOrderFilter::applyNativePosted` (linked txn `submit_type = marketplace` only — matches `sell_post=native_posted`). |
| **Post-sell KPI pills** | `sell_post=eligible` / `blocked` / `native_posted` use denormalized columns (`post_sell_kpi_*` or `post_sell_shipped` + `has_sell_invoice` + `expected_sell_invoice`) — no `constrainShippedGate` or correlated `transactions` exists on list. With `ops_bucket=all`, **no** `applyAllBucketSort` (simple `last_event_at` order). |
| **Status filter hints** | Static list from ops-bucket status maps (`knownOrderStatusHints`) — no `DISTINCT order_status` on each request. |
| **Shop / warehouse dropdowns** | Short TTL cache on `MarketplaceWebhookShopWarehouseResolver` (default **120s**): `warehouseOptions`, `shopRefToWarehouseMap`, `distinctMappedShopRefsForChannel` / webhook `distinctShopRefsForChannel`, and `MarketplaceWebhookInboxQuery::distinctShippingAgentOptions` (scoped by list date/channel filters). |
| **Orders list eager load** | `lastWebhookEvent` loads `id,channel,commerce_platform` only — no webhook `payload` on Current orders. Rows with `aria_warehouse_id`, denormalized platform keys, Shopee persisted pickup, or single-gudang TikTok shop map skip list payload fetch; others batch-load **one** payload per row via `last_webhook_event_id` (not full webhook history). Detail/hydration paths fetch full payload when needed. |
| **Ops aggregate / default sort** | When `ops_bucket_code` exists, `aggregateBucketCounts` and `applyAllBucketSort` use the indexed column instead of long status `CASE` SQL. |

## Native post-sell KPIs (eligible / errors / gate)

| Piece | Behavior |
|-------|----------|
| **Storage** | Row `omnichannel_post_sell_stats` (id `1`), incremental via `MarketplaceChannelOrderObserver`. |
| **Web read** | `OmnichannelPostSellStatsStore::countsForDashboard()` returns snapshot only; **never** `rebuildFull()` / `computeCountsFromDatabase()` on HTTP. Missing or stale → last snapshot or zeros + `stats_stale=true`; optional `RefreshOmnichannelPostSellStatsJob` (debounced). |
| **Reconcile** | `php artisan omnichannel:refresh-post-sell-stats` — full SQL recount (`posted` / `eligible` mirror list filters). Jubelio invoice backfill sets `posted_transaction_id` but does **not** count as native posted. `omnichannel:post-shipped-orders` rebuilds stats after invoice reconcile batch. Run refresh after deploy before relying on snapshot; optional hourly scheduled task. |
| **Flag columns** | `post_sell_shipped`, `has_sell_invoice`, `ops_bucket_code` (ops tab + list filter), `native_marketplace_posted`, `post_sell_kpi_eligible`, `post_sell_kpi_error`, `post_sell_block_reason` (optional, truncated primary gate text). **Eligible KPI** = cron can post now: shipped window + invoice + no duplicate SELL + mapped gudang + `OmnichannelPostSellBlockEvaluator::primaryBlockReason()` null (lines, SKU links, stock, customer — same as `omnichannel:post-shipped-orders`). **Post errors** (`post_sell_kpi_error`) = in scope, not posted, block reason set (ops must fix). Jubelio queue / `posted_transaction_id` / existing invoice exclude eligible. Maintained on order save (`MarketplaceChannelOrderPostSellFlags`), when `transactions` SELL rows change, when Shopee shadow `line_summary` updates, and when item marketplace link ids change (Shopee/TikTok fillable columns). Full diagnose is heavier (lines + stock); skipped for master-disabled rows at first gate. Backfill default re-evaluates only `post_sell_kpi_eligible=true` rows: `php artisan omnichannel:backfill-post-sell-flags --chunk=500` (rebuilds KPI snapshot when rows patch). Full rolling-window recompute: `--window`; entire table: `--all`. Maintainer sample: `php artisan omnichannel:diagnose-post-sell-stats`, read-only eligible audit: `omnichannel:diagnose-eligible-post-sell`. |

TTLs: `config/marketplace.php` → `dashboard_cache` (`post_sell_fresh_seconds` 180, `ops_bucket_ttl_seconds` 90, `ops_bucket_bust_debounce_seconds` 15 via `OMNICHANNEL_OPS_BUCKET_BUST_DEBOUNCE`, `compare_stats_ttl_seconds` 120, `shop_warehouse_resolver_ttl_seconds` 120).

## Deploy: `expected_sell_invoice` (PR #1263+)

Production ships the column and index in **two** migrations so a stuck combined `ALTER` does not block everything:

1. Run the column migration alone (fast metadata lock vs column+index+`AFTER`):
   `php artisan migrate --path=database/migrations/2026_12_02_120000_add_expected_sell_invoice_to_marketplace_channel_orders.php --force`
2. If a prior deploy hung on the old combined migration, stop overlapping **omnichannel** refresh crons (`omnichannel:refresh-post-sell-stats`, shadow sync) until the column migration finishes.
3. Backfill: `php artisan omnichannel:backfill-expected-sell-invoices` (not in migrations).
4. Optional off-peak index (can take minutes on a large table):
   `php artisan migrate --path=database/migrations/2026_12_03_100000_add_mco_exp_sell_inv_index.php --force`
5. Then run `omnichannel:refresh-post-sell-stats` before relying on KPI snapshots.

## Shadow compare index (`/omnichannel`)

| Piece | Behavior |
|-------|----------|
| **Compare counts** | One `selectRaw` CASE aggregate on `marketplace_order_shadows` (+ small Jubelio pending count), cached **120s** (`OmnichannelCompareDashboardStats`). |
| **Invalidation** | `OmnichannelDashboardCacheBuster::bustCompareStats()` after shadow upsert. |

## Related

- Eligibility and gates: `doc/omnichannel-native-sell-post.md`
- Ops bucket rules: `doc/omnichannel.md`