# Native marketplace SELL posting

Phase 1 fulfillment cutover: post SELL transactions from `marketplace_channel_orders` instead of `jubelio:order-jubelio-to-aria`.

**Maintainer decision (2026-11-30):** effective gate = **platform shipped** (`post_sell_gate = shipped`), not AWB printed in Aria. Ready-to-ship / AWB tabs remain ops-only. Project note: `docs/fulfillment-native-sell-shipped-decision.md` in the Omnichannel store.

## Command

`php artisan omnichannel:post-shipped-orders`

Options: `--channel=shopee`, `--dry-run`, `--limit=N` (per-iteration batch size), `--drain` (backlog / maintainer drain), `--max-per-run=N` (explicit processed-row cap), `--order-ref={ordersn}` (single eligible row).

**Default (Cron Manager, no flags):** Jubelio-style throughput — each scheduled run posts up to **2** successful native SELLs (hardcoded; not configurable). An internal processed-row safety cap prevents runaway loops on repeated skips.

**`--drain` or `--max-per-run`:** Maintainer backlog mode — drains until the queue is empty or `post_sell.max_per_run` (default **500**, or the explicit `--max-per-run`) is hit.

Batch candidates match **Eligible** scope: shipped gate, mapped gudang, no existing SELL invoice, no pending **non-native** Jubelio SELL queue row (native-prefix pending rows ignored after cutover) — not merely oldest unposted blocked rows. CLI totals aggregate all iterations; when `posted=0` and rows were skipped, a per-reason skip breakdown is shown.

**RETURN stock (ops):** **Omnichannel → Returns → Verify** only (always posts RETURN when eligible). CLI `--returns` is **dry-run shadow only**; RETURN cron row is **deprecated**.

Registered in Cron Manager as **Omnichannel post shipped marketplace sells** (`everyFiveMinutes`, **inactive** by default).

## Environment (deploy / safety only)

| Variable | Default | Meaning |
|----------|---------|---------|
| `OMNICHANNEL_POST_SELLS` | `true` | Master enable for real posts; set `false` in env to disable |
| `OMNICHANNEL_POST_SELL_DRY_RUN` | `false` | **Ignored when POST_SELLS=true** — scheduled cron posts live. Maintainer shadow: `omnichannel:post-shipped-orders --dry-run`. |
| `OMNICHANNEL_POST_SELL_MAX_PER_RUN` | `500` | Maintainer `--drain` / high-volume cap |

Batch size and channels live in `config/marketplace.php` (`post_sell.batch_size`, `channels` — default `shopee` + `tiktok`).

**No age limit (ari, 2027-01-02):** an order without a SELL stays a candidate until it is sold, returned or cancelled. `post_sell.max_age_days` (30) no longer stops a post; it is only the window of the dashboard cards below and of a few maintenance scans. A SELL for an order from a month that is closed for entry is dated the day it is posted. Details: `doc/omnichannel.md` ("No age limit on a SELL").

**Tokopedia ingress:** rows use `marketplace_channel_orders.channel = tiktok` with `commerce_platform = TOKOPEDIA`. Posting, eligibility allowlist, and item match all use the **TikTok** path (`tiktok` channel string), not Jubelio `jubelio_item_id`.

### Gate (fixed)

Runtime gate is always **platform shipped**: `OmnichannelSettingStore::resolvePostSellGate()` returns `shipped`. Legacy `post_sell_gate = awb_printed` in `omnichannel_settings` is normalized to `shipped` on read. AWB print / `awb_printed_at` is ops-only.

`OmnichannelSettingSeeder` seeds `post_sell_gate = shipped` when unset or non-shipped.

## Gate: shipped

Uses ops buckets from `MarketplaceChannelOrderOpsBucket` / webhook status map:

- **Shopee:** `SHIPPED`, `TO_CONFIRM_RECEIVE`, `COMPLETED` (in transit + completed).
- **TikTok / Tokopedia:** `PARTIALLY_SHIPPING`, `IN_TRANSIT`, `DELIVERED`, `COMPLETED`.

Since 2027-01-02 (ari: "sell should not be blocked, unless if it's cancelled before leaving the warehouse") an AWB scan on Aria Mobile or **Sudah diserahkan kurir** opens the gate too, before the marketplace says shipped, and any one of the three is enough. A cancelled order posts only when it left before the cancel. Rule and code: `doc/omnichannel.md`, "A SELL is only stopped by a cancel before the parcel left".

## Lines & mapping

- **Shopee:** `marketplace_order_shadows.line_summary` / stored compare detail (`item_list` on the shadow row). If detail is loaded but `item_list` is empty, the resolver still falls through to `marketplace_on_order_reservations` and open `marketplace_on_order_pending_lines`. **Ambil data terbaru** / **Load API JSON** (POST force refresh) and **Perbarui status native post** (when the block cites missing lines) refresh Shopee shadow from `get_order_detail` so `line_summary` is stored. Without any line source, native post dry-run skips with *Baris item tidak ditemukan*.
- **TikTok / Tokopedia:** newest webhook payload is often status-only; the poster scans recent `marketplace_webhook_events` (including rows written by prefetch), then `marketplace_on_order_reservations`, then optional **Get Order Detail** when `OMNICHANNEL_POST_SELL_FETCH_TIKTOK_LINES=true` (default). Before each batch, `OMNICHANNEL_POST_SELL_PREFETCH_LINES=true` (default) warms Shopee shadow detail and TikTok API detail once per order; maintainer CLI: `omnichannel:prefetch-post-sell-lines`.
  - **Line price:** `TikTokOrderLineSummary` sets each line’s `amount` from marketplace **`sale_price`** (buyer-facing unit after discounts) × qty — not `original_price` and not Aria `items.price`. `OmnichannelPostSellItemMatcher` uses that `amount` when present (same pattern as Shopee `model_discounted_price`).
- Rows that pass warehouse/shipped gates but fail poster gates (lines, SKU link, stock) count under **Post errors**, not Eligible — run `omnichannel:backfill-post-sell-flags` after enriching shadow/reservasi lines.
- **Item resolution (fail closed):** load lines → `OmnichannelPostSellItemMatcher` → linked `items` row → SELL (same shape as Jubelio match-by-link-id, different id columns). **No** silent match on bare `code` / `legacy_code` when marketplace ids are missing or the row is unlinked.
  - **Shopee:** `items.shopee_item_id` + `items.shopee_model_id` from line `item_id` / `model_id` (Shopee `item_list` or stored `line_summary`). When seller SKU and a linked row both exist, SKU must agree with `items.code` (or `legacy_code`).
  - **TikTok Shop & Tokopedia:** `items.tiktok_shop_product_id` + `items.tiktok_shop_sku_id` from line `product_id` / `sku_id` (Tokopedia orders still post with `channel = tiktok`).
  - **On-order reservations** carry `item_id`; the matcher still requires Shopee/TikTok link columns on that row.
  - If marketplace IDs are present but no linked item → post the whole order fails (e.g. `SKU belum terhubung Shopee: model_id …`, `Item tidak ditemukan untuk tiktok_shop_sku_id …`).
  - Seller SKU alone with an **unlinked** catalog row → error (never silent code match).
- Warehouse: `aria_warehouse_id` on the channel order row. Shopee cron re-applies pickup from stored shadow (and `get_order_detail` when shadow detail is missing/stale) in `OmnichannelPostSellShopeeWarehouseRefresher` immediately before post — so a WTC→Citos pickup change after on_order reserve does not post from the old gudang. Config: `OMNICHANNEL_POST_SELL_REFRESH_SHOPEE_WAREHOUSE` (default on), `OMNICHANNEL_POST_SELL_REFRESH_SHOPEE_WAREHOUSE_API` (default on).
- Customer: `jubeliosyncs.customer_id` for that warehouse (same pattern as FLEXI prefill).
- Invoice: `ShopeeSyncInvoicePrefix` (`SP-{ordersn}`, flexi prefixes); TikTok Shop `TT-{order_ref}` and Tokopedia (same channel row) `TP-{order_ref}`, each with optional `-{jubelio_store_id}` when `jubeliosyncs` maps the order's `aria_warehouse_id` — same rule as Jubelio inbound / mobile resi scan (`MarketplaceSellPostGuard::resolveCanonicalSellInvoice`, `config/jubelio_resi_scan`). Legacy bare prefixes still match for duplicate detection; new native posts use the suffixed form when store id is known.
- `submit_type` = `Transaction::SUBMIT_TYPE_MARKETPLACE` (3).

### Stock check before native SELL (`validateWarehouseStock`)

`OmnichannelShippedOrderPoster::validateWarehouseStock` (mirrored in `OmnichannelPostSellBlockEvaluator` for KPI block reasons) compares each post line’s qty to **`warehouse_item.quantity`** in the order’s `aria_warehouse_id` only.

| Checked | Not checked |
|---------|-------------|
| Physical on-hand (`quantity`) | `warehouse_item.on_order` (commitments on other marketplace orders) |
| | Marketplace listing **sellable** (fisik − on_order − buffer) |
| | Stock reserved “elsewhere” in Aria — on_order does **not** reduce the physical amount available for this gate |

**Maintainer note (intentional product rule):** an order can show healthy sellable/listing qty or hold on_order on other invoices while native post still fails with *Stok tidak cukup* when **physical** qty is low. Fixing that is operational (buy, move, or adjust stock) — not by changing the post gate to net-of-on_order unless product explicitly requests it.

Panel **Stock & post** on Current orders repeats this (column **Fisik**); full ops copy: `resources/views/omnichannel/pdf/stock-post-panel-panduan.blade.php`.

## Cutover runbook

Maintainer checklist for production-like validation (dry-run → limited live → post-sell audits): Grok Build Project Context → `docs/native-post-reconcile-aria3-checklist.md`.

1. Enable shadow: `OMNICHANNEL_POST_SELL_DRY_RUN=true`, run cron or manual command; compare logs to Jubelio cron output.
2. Confirm `OMNICHANNEL_POST_SELLS` is enabled (config default `true`; unset env is on), activate scheduled task in Cron Manager.
3. Disable Jubelio order posting for that channel (maintainer: pause `jubelio:order-jubelio-to-aria` or channel-specific flag).
4. Do not remove Jubelio stock/listing sync in this phase.

## Dashboard (ops)

**Omnichannel → Current orders** and **Omnichannel index** (when the user has `omnichannel-orders`) show native fulfillment KPIs from `marketplace_channel_orders` + `config('marketplace.post_sell')` (shipped gate):

| Card | Meaning |
|------|---------|
| Native SELL posted | Rows with `posted_transaction_id > 0` in the last `post_sell.max_age_days` days (the cards count recent orders only; the cron also posts older ones) and post-sell gate |
| Eligible to post | In-window, shipped gate, not posted — `OmnichannelPostSellBlockEvaluator::primaryBlockReason()` is **null** (cron can post now: lines, linked SKUs, stock, channel customer). |
| Post errors | Same scope, not posted, `post_sell_kpi_error` / blocked list — block reason set (missing lines, unlinked SKU, insufficient stock, duplicate invoice with stale flags, etc.). Ops must fix before native cron posts. |
| Jubelio sell pending | Secondary when `JUBELIO_ACTIVE` — legacy queue `status = 0` |

Counts are served from `omnichannel_post_sell_stats` (incremental on webhook upserts + optional `omnichannel:refresh-post-sell-stats`). See **`doc/omnichannel-dashboard-cache.md`**.

List/detail show **submit source** via `Transaction::submitTypeLabel()` on the linked SELL (`SUBMIT_TYPE_JUBELIO` = Jubelio cron, `SUBMIT_TYPE_MARKETPLACE` = omnichannel cron).

**Current orders — SELL column:** **Posted** / **Linked** only when a row exists in `transactions` (badge + invoice line link to SELL). **Jubelio queue** = `jubelioorders` SELL placeholder (e.g. after AWB precreate) with **no** Aria sell yet — not “Linked”. Invoice in Aria is `SP-{order_sn}` or `TT-{order_ref}`, not bare marketplace `order_ref`.

**Finding native posted sells in the UI:** On **Omnichannel → Current orders**, click the green **Posted (native omnichannel)** KPI — it applies `sell_post=native_posted` and lists only rows whose linked SELL has `submit_type = SUBMIT_TYPE_MARKETPLACE` (not Jubelio-backfilled links). On **Transactions**, filter with `submit_source=marketplace` (option **Omnichannel cron**); combine with `type=2` (Sell) to see marketplace cron sells only. Sell rows show a small **Omni** badge when `submit_type` is marketplace.

**AWB vs native post:** Cetak AWB does **not** create a native SELL. Native posting runs on **platform shipped** (`SHIPPED` / in transit) via `omnichannel:post-shipped-orders` when `OMNICHANNEL_POST_SELLS=true`. **Unduh AWB** does not insert `jubelioorders` (omnichannel never feeds Jubelio queue). When `OMNICHANNEL_POST_SELLS=true`, native posting also skips AWB-triggered legacy paths.

### Jubelio queue cutover (always on)

`OmnichannelJubelioCutoverGate` is fixed: omnichannel ingress never creates `jubelioorders`; Jubelio cron defers `SP-*` / `TT-*` SELL rows to native posting (`error_type = ERROR_SKIPPED`, message *Native omnichannel posting*, no transaction). Native cron must not treat that row as “already posted”. No env toggle. Readout: Omnichannel → Settings → **Fulfillment**.

## Duplicate invoice → finished (not ERROR_DUPLICATE)

When either cron would create a duplicate SELL for the same marketplace invoice (`SP-…` / `TT-…`):

| Path | Behaviour |
|------|-----------|
| `ProcessJubelioOrder` (SELL) | `MarketplaceSellPostGuard::finishJubelioSellOnExistingInvoice()` — `jubelioorders.status = 2`, `error_type = SUCCESS`, message links existing txn id; backfill `posted_transaction_id` on matching `marketplace_channel_orders` when found |
| `OmnichannelShippedOrderPoster` skip | `reconcileNativeSkipBecauseInvoiceExists()` — sets `posted_transaction_id` from existing txn; marks pending/error-duplicate Jubelio SELL rows SUCCESS for same invoice |

Operators should still pause Jubelio order posting per channel once native post is trusted; reconciliation is a cutover safety net.

### Stuck “Eligible to post” KPI (invoice already in `transactions`)

Each `omnichannel:post-shipped-orders` run (including scheduled cron) starts with **`MarketplaceSellPostGuard::reconcileNativeChannelOrdersWithExistingTransactions(500)`**: in-scope rows with `posted_transaction_id` empty but a SELL invoice already in `transactions` (any known Shopee prefix via `ShopeeSyncInvoicePrefix::allKnownPrefixes()`, plus `TT-`) get `posted_transaction_id` backfilled via `reconcileNativeSkipBecauseInvoiceExists`. The Current orders **eligible** filter uses the same prefix list in SQL. After reconcile, refresh post-sell stats (`omnichannel:refresh-post-sell-stats` or wait for the scheduled stats job) so dashboard eligible counts drop.

After omnichannel cutover (`stopFeedingJubelioQueue()`), **pending** (`status=0`) `jubelioorders` SELL rows for **native** invoices (`SP-*`, `TT-*`, `TP-*`, known Shopee prefixes) **do not** block native posting via **`jubelioQueueBlocksNative`** — external Jubelio webhooks/poll may still insert those rows. Duplicate safety remains: successful queue rows with a matching SELL in `transactions` still block. **`jubelio:order-jubelio-to-aria`** still defers native invoices through the cutover gate (`finishJubelioSellDeferredToOmnichannel`) so the Jubelio pending tab clears. **Maintainer (web):** on **Jubelio order detail** (`/jubelio/{id}`), users with `jubelio-view` + `omnichannel-tools` (or superadmin) may **Hand off ke native omnichannel** for pending native SELL rows (queue hygiene; native cron no longer requires it). Advanced form can edit `status` / `error_type` / `error`. There is no batch defer CLI.

## Mutual exclusion

During Jubelio → native cutover, **both** `jubelio:order-jubelio-to-aria` and `omnichannel:post-shipped-orders` may run temporarily. `MarketplaceSellPostGuard` keeps a single SELL per marketplace invoice:

| Check | Native cron skips when… | Jubelio cron skips when… |
|-------|-------------------------|---------------------------|
| Invoice | SELL already in `transactions` | Same |
| Channel order | `posted_transaction_id` on `marketplace_channel_orders` | Matching row has `posted_transaction_id > 0` |
| Jubelio queue | **Non-native** pending (`status=0`), or **success with a real sell txn** for same `invoice` (not native-defer Skipped). Native-prefix pending rows do **not** block after cutover. | Another successful queue row with txn (via `invoiceTaken`) |
| Race | `lockForUpdate` on channel order row + re-check inside DB transaction before insert | Re-check in `ProcessJubelioOrder::createTransaction` before insert |

**Maintainer:** still disable Jubelio order posting per channel once native post is trusted (`OMNICHANNEL_POST_SELLS=true`). Mutual exclusion is a safety net, not a substitute for turning off duplicate pipelines.

At the start of each `jubelio:order-jubelio-to-aria` run, a bounded reconcile pass (no Jubelio API) finishes pending `jubelioorders` SELL rows—and upgrades legacy `ERROR_DUPLICATE` rows—when the invoice already exists in `transactions` (Jubelio, manual, marketplace, or native `submit_type`), so the queue does not stay on the pending tab after cutover.

## Native marketplace RETURN posting

| Variable | Default | Meaning |
|----------|---------|---------|
| `OMNICHANNEL_POST_RETURNS` | `false` | Legacy maintainer flag — **does not** gate Verify stock post |
| `OMNICHANNEL_POST_RETURN_DRY_RUN` | `false` | Shadow harness / poster dry-run when no live override |

Shadow: `php artisan omnichannel:post-shipped-orders --returns --dry-run`. **No batch live posting.**

Return channels and `require_physical_verify` (default `true`) are in `config/marketplace.php` → `post_return`. Marketplace returns have **no rolling age window**, and since January 2027 neither has native SELL posting. Full ops flow: `doc/omnichannel-marketplace-returns.md`.

### Physical verify (Shopee / TikTok / Tokopedia)

Marketplace webhooks may report return **before** goods arrive. **Verify** on `/omnichannel/returns` confirms physical receipt and **always** posts RETURN when eligibility passes.

| Column | Meaning |
|--------|---------|
| `return_verified_at` | Physical receipt confirmed |
| `return_verified_by` | `users.id` |
| `return_verify_note` | Optional note |

`post_return.require_physical_verify` in config (default `true`) — when set `false` in code, legacy auto-post from signal only (not recommended for the three native channels).

Workflow: **pending_verification** → **Verify** (`return_verified_*` + RETURN) → **posted** (`posted_return_transaction_id`).

**Listing sync pilot** (Shopee webhook listing correct + verify multi-channel push) — see `doc/omnichannel-marketplace-returns.md`.

Jubelio RETURN cron for other channels is unchanged; `MarketplaceReturnPostGuard` prevents double post with native for the same sell invoice.

### Return gate

Uses `MarketplaceChannelOrderOpsBucket::BUCKET_CANCELLED` and explicit statuses (`TO_RETURN` on Shopee). Requires a linked **SELL** in `transactions` with invoice matching `OmnichannelPostSellEligibility::resolveInvoice()` (same rules as Jubelio RETURN `salesorder_no` linkage). No warehouse stock shortage check on RETURN.

- Return invoice: `RT-{sell_invoice}` (e.g. `RT-SP-241128ABC`).
- Return txn: `description` = sell invoice; parties customer → warehouse; `submit_type` = `SUBMIT_TYPE_MARKETPLACE` (3).
- Channel order columns: `posted_return_transaction_id`, `posted_return_at`.

### RETURN mutual exclusion

`MarketplaceReturnPostGuard` mirrors SELL cutover:

| Check | Native RETURN skips when… | Jubelio RETURN skips when… |
|-------|---------------------------|----------------------------|
| Sell linkage | No SELL txn for resolved sell invoice | Same (existing guard) |
| Already returned | RETURN on sell via description / `RT-` invoice / `posted_return_transaction_id` | `jubelioBlockedByNativeReturn()` |
| Jubelio queue | Pending RETURN on `source_sell_invoice` | Native row or marketplace RETURN txn exists |

### Dashboard

Post-return KPI cards are **not** added in this phase (post-sell incremental stats unchanged). Revisit when RETURN volume is live.

### Production checklist (RETURN)

1. Migrate return verify + `posted_return_*` columns as needed.
2. Optional shadow: `omnichannel:post-shipped-orders --returns --dry-run` (eligibility only).
3. Confirm linked SELL exists for return rows; compare line SKUs to shadow.
4. Ops use **Returns → Verify** for stock (no RETURN batch cron).
5. Return marketplace listing: **manual** row push on Returns only (no auto listing after Verify).
6. Per-line Jubelio exclusions: **not built** — follow-up if needed.
6. Pause Jubelio RETURN queue for the channel once native returns are trusted.