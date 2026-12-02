# Omnichannel dashboard stat cache

Performance model follows **Jubelio index** (`JubelioController@index`): one bounded SQL aggregate for tab cards + paginated list — no per-card COUNT loop and no full-table KPI scan on page load.

## Current orders (`/omnichannel/orders?view=orders`)

| Piece | Behavior |
|-------|----------|
| **Ops tab cards** | `OmnichannelOpsBucketStatsCache::countBuckets()` — cached per-filter counts on `ordersQueryForStats()`; cache miss runs **one** `aggregateBucketCounts()` scan (not per-bucket COUNT loops). TTL default **90s** (`ops_bucket_ttl_seconds`). Tab links only change list `ops_bucket`. |
| **Ops cache invalidation** | `MarketplaceChannelOrderObserver` bumps `OmnichannelDashboardCacheBuster` ops version only when ops-bucket fields change (`order_status`, AWB columns, `posted_transaction_id`, … — not `last_event_at` alone). Bumps are **debounced** (`ops_bucket_bust_debounce_seconds`, default **15s**, `Cache::add` lock) so webhook bursts do not force a cold aggregate on every page view. |
| **Native posted** | Ops aggregate may count `posted_transaction_id > 0` as a lightweight hint; **post-sell KPI “Posted”** uses `OmnichannelSellPostOrderFilter::applyNativePosted` (linked txn `submit_type = marketplace` only — matches `sell_post=native_posted`). |
| **Status filter hints** | Static list from ops-bucket status maps (`knownOrderStatusHints`) — no `DISTINCT order_status` on each request. |
| **Shop / warehouse dropdowns** | Short TTL cache on `MarketplaceWebhookShopWarehouseResolver` (default **120s**). |

## Native post-sell KPIs (eligible / errors / gate)

| Piece | Behavior |
|-------|----------|
| **Storage** | Row `omnichannel_post_sell_stats` (id `1`), incremental via `MarketplaceChannelOrderObserver`. |
| **Web read** | `OmnichannelPostSellStatsStore::countsForDashboard()` returns snapshot only; **never** `rebuildFull()` / `computeCountsFromDatabase()` on HTTP. Missing or stale → last snapshot or zeros + `stats_stale=true`; optional `RefreshOmnichannelPostSellStatsJob` (debounced). |
| **Reconcile** | `php artisan omnichannel:refresh-post-sell-stats` — full SQL recount (`posted` / `eligible` mirror list filters). Jubelio invoice backfill sets `posted_transaction_id` but does **not** count as native posted. `omnichannel:post-shipped-orders` rebuilds stats after invoice reconcile batch. Run refresh after deploy before relying on snapshot; optional hourly scheduled task. |
| **Flag columns** | `marketplace_channel_orders.post_sell_shipped` (native KPI rolling scope + in-transit/completed ops) and `has_sell_invoice` (any `TYPE_SELL` on `expected_sell_invoice`). Maintained on order save (`MarketplaceChannelOrderPostSellFlags`) and when `transactions` SELL rows change. `OmnichannelPostSellStatsChannelRecount` uses indexed `post_sell_shipped` instead of ops-bucket OR joins when columns exist; falls back to legacy SQL otherwise. Production backfill: `php artisan omnichannel:backfill-post-sell-flags --chunk=500`. |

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