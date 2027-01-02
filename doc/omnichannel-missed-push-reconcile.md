# Omnichannel missed-order check (Shopee, TikTok Shop, Tokopedia)

## Goal

Find orders the marketplace has and Aria never stored, because the push / webhook for a **new** order
never arrived, and bring them in. ari, 2027-01-02: "build the daily check for missed
tiktok/tokopedia/shopee orders". Shopee was built in November 2026; TikTok Shop and Tokopedia were
added in January 2027.

The check **does not** replay status changes of orders Aria already has. Those are covered by the
rechecks in `app:reconcile-omnichannel-buyer-cancel` (see `doc/omnichannel.md`, "A lost push: what
repairs the order afterwards").

## Command

```bash
php artisan marketplace:reconcile-missed-orders
  [--channel=all|shopee|tiktok] [--shop-id=] [--days=] [--max-ingest=] [--detect-only]
```

- **On/off (scheduled runs):** Cron Manager → task `marketplace:reconcile-missed-orders` → **Active**.
  No env flag. Shopee, TikTok Shop, and Tokopedia run together when the task runs.
- **Manual runs:** `php artisan marketplace:reconcile-missed-orders` works without Cron Manager;
  use `--channel=` to limit to one marketplace.
- **Default channel is `all`** (Shopee, then TikTok Shop with Tokopedia). `--channel=tiktok` covers
  both TikTok Shop and Tokopedia; there is no separate Tokopedia run.
- **Window:** `missed_push_reconcile.days` (14), at most `missed_push_reconcile.max_days` (30).
- **`--detect-only`:** lists the missing orders and stores them as open gaps; brings nothing in.
- **Limit per run:** one run brings in at most `missed_push_reconcile.max_ingest_per_run` (200)
  orders per marketplace, so a run that finds a long list cannot keep the cron pass busy (each
  order costs a detail read). The rest stay open on the Missed push page ("ditunda ke pengecekan
  berikutnya") and are taken by the next run. `--max-ingest=` raises it for a run by hand.
- **Output:** one summary line per channel, then one line per missing order (first 50) with what
  happened to it, then the errors.
- **Cron:** scheduled task `marketplace:reconcile-missed-orders`, `frequency` = daily, inactive by
  default. The same task covers both marketplaces, so a server where it already runs needs no change
  in Cron Manager and no migration.
- **Exit code:** Cron Manager starts a daily task again every minute until it exits with success.
  A run started by Cron Manager therefore always exits with success, also when a marketplace did not
  answer: the errors are logged and shown on the Missed push page, and the next day's run looks back
  far enough to catch up. A run by hand exits with failure when a channel had errors and brought
  nothing in.
- One marketplace (or one shop) that throws or does not answer does not stop the others.

## Shopee

- **Shops:** every Shopee shop Aria takes orders from, each **once**: shops with a mapped gudang in
  `shopee_syncs` or `marketplace_warehouse_syncs` (one shop can have several rows, one per gudang)
  and the **FLEXI** export shops in `shopee_flexi_shops`, which have no row of their own in the
  warehouse map. Each needs Shopee Admin OAuth.
- **List:** `get_order_list` by `update_time`, per status, in pieces of at most 15 days (Shopee's
  limit for one request).
- **Statuses** (`missed_push_reconcile.shopee.order_statuses`):

| Status | Action |
|--------|--------|
| `UNPAID`, `READY_TO_SHIP`, `PROCESSED`, `SHIPPED` | Listed; brought in when missing from Aria |
| `COMPLETED` | Not listed: a daily run finds the order while it is still on its way |
| `CANCELLED` / `IN_CANCEL` | Not listed: nothing to do for an order Aria never had |
| `RETRY_SHIP` | Valid on push, rejected by the `order_status` filter of `get_order_list` |

- **Ingest path:** `ShopeeOrderPollService::pullAndIngestOrder()` → `ShopeeOrderStatusIngest` →
  `MarketplaceWebhookRecorder::recordShopee()` (same as poll / manual pull). A FLEXI order reserves
  nothing, as always.

## TikTok Shop and Tokopedia

- **Shops:** every TikTok shop with at least one platform warehouse mapped to an Aria gudang
  (`marketplace_warehouse_syncs` channel `tiktok`, or legacy `tiktok_shop_syncs`). Tokopedia orders
  are in the same shop's order list (`commerce_platform = TOKOPEDIA`), so one list covers both.
- **List:** Get Order List (`POST /order/{version}/orders/search`, version
  `tiktok_shop.order_search_api_version`, default `202309`), filtered by **creation time**, oldest
  first, `missed_push_reconcile.tiktok.page_size` (50) per page, all statuses in one list.
  Orders placed in the last `min_age_minutes` (30) are left out: their webhook may still be on its way.
- **Compare:** one query per page against `marketplace_channel_orders`. An order Aria has is left
  alone (no detail read, nothing written).
- **A missing order** is brought in with `TikTokOrderPullService::pullAndIngestOrder()`, the same
  steps as a webhook: event row, order row, detail read, and the reservation when the order is one
  that reserves:

| Status of the missing order | What happens |
|-----------------------------|--------------|
| `UNPAID`, `ON_HOLD`, `AWAITING_SHIPMENT`, `AWAITING_COLLECTION` | Brought in; reserves like any new order (quantity → on_order) |
| `PARTIALLY_SHIPPING`, `IN_TRANSIT`, `DELIVERED`, `COMPLETED` | Brought in; **no reservation** (the parcel left without Aria). The cron posts its SELL at its next tick (ari, 2027-01-02: a SELL is only stopped by a cancel before the parcel left); it is in the Error tab only for a real block, such as short stock |
| `CANCELLED` (`missed_push_reconcile.tiktok.ignored_statuses`) | Not brought in, no gap: it holds no stock and needs no work |

- **Never twice:** the order row and the reservation are unique per order, and a second run finds the
  order in Aria and skips it. A webhook that arrives late is handled like any later webhook.
- **Not confirmed against the real TikTok API** when this was written (the sandbox cannot reach it
  and the official documentation pages could not be opened): the request shape follows two
  independent client libraries. If TikTok rejects the request, the run reports
  `Get Order List gagal` with TikTok's message, brings nothing in and changes nothing.

## Gap queue + UI

- Table: `marketplace_missed_push_gaps` (open rows: `ingested_at` null), one row per channel + order.
  An order that could not be brought in stays open and is tried again on the next run.
- Table: `marketplace_reconciled_orders` — audit log when a missed order is **successfully ingested**
  (cron, CLI reconcile, or manual **Ingest** on the page). **One row per `channel` + `order_ref`**
  (`UNIQUE`); a later successful ingest **updates** that row (latest wins), it does not append a
  second row. Fields include `platform_created_at` (Shopee/TikTok `create_time` from the list when
  present, else `marketplace_channel_orders.marketplace_ordered_at`), `platform_update_at`,
  `detected_at` / gap status from `marketplace_missed_push_gaps`, `ingested_at`, `ingest_via`
  (`scheduled` | `cli` | `manual`), optional `reconcile_run_id` (UUID per batch
  `marketplace:reconcile-missed-orders` run that ingests), `aria_channel_order_id`, and
  `aria_order_first_received_at` (`marketplace_channel_orders.first_received_at` — there is no
  `created_at` on that table). Rows are written from
  `MarketplaceReconciledOrderRecorder` after a successful pull in
  `ShopeeMissedPushReconcileService` / `TikTokMissedPushReconcileService` (including manual
  `ingestGap`). Closing a gap because the order already existed in Aria does **not** create a row.
- **Page:** `GET /omnichannel/missed-push` (`omnichannel.missed-push.index`), same permission as
  omnichannel orders (`Omnichannel::userCanOrders`). Shows the **last run per channel** (time, shops,
  orders compared, missing, brought in, errors; stored in `omnichannel_settings` under
  `missed_push_reconcile_last_run`), tabs **Gap terbuka** vs **Sudah di-reconcile**, and an
  **Ingest** button per open gap (Shopee and TikTok / Tokopedia). Ingest POST:
  `omnichannel.orders.missed-push.ingest`.
- Legacy `GET /omnichannel/orders?view=missed_push` redirects to the page (query preserved except `view`).

## Related

- FLEXI direct poll: `shopee:poll-orders` / `ShopeeOrderPollService` (optional, for
  `direct_order_ingest` FLEXI shops; also re-reads known orders).
- Jubelio catch-up pattern: `JubelioGetOrdersService::pollRecentDays()` (different domain — Jubelio
  queue, not marketplace unified storage).
- CDN relay: `doc/marketplace-webhook-cdn-relay.md`.
- Tests: `tests/Feature/MissedOrderDailyCheckTest.php`, `tests/Feature/MissedPushOrderReconcileTest.php`.
