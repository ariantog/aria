# Transaction show — marketplace listing qty push (pilot)

Manual **Aria submit** transactions can push **computed listing sellable** to mapped Shopee / TikTok / Tokopedia warehouses from **`/transactions/{id}`**. This does **not** change `warehouse_item` — only marketplace listing APIs (same stack as returns pilot).

## When the UI appears

| Gate | Rule |
|------|------|
| Submit source | `submit_type = 1` (manual). Hidden for Jubelio cron (`2`) and omnichannel cron (`3`). |
| Type | Buy, Sell, Return, Return supplier, Move — same warehouse sides as Jubelio stock sync. |
| Mapping | At least one `marketplace_warehouse_syncs` row (or legacy `shopee_syncs` / `tiktok_shop_syncs`) on the relevant gudang. |
| Permission | `omnichannel-listing-push`, or `omnichannel-settings`, or `transactions-transaction-sync`, or `transactions-show`; superadmin bypass. |

**Move** shows **one push per gudang side** (sender and receiver when both mapped). Each push runs **Shopee + TikTok Shop** together for linkable line SKUs.

## SKU coverage

**Manual push** sends **every line item** on the transaction that has marketplace mapping; SKUs without Shopee item/model or TikTok product/sku link are reported as errors in the flash. Return listing is manual only on **Omnichannel → Returns** (no automatic post-verify or webhook listing sync).

Audit:

- Per location API call: `marketplace_listing_stock_pushes` with `trigger = transaction_manual` (failed rows store **`error_message`**).
- Per user sync attempt: `transaction_marketplace_listing_sync_runs` + `transaction_marketplace_listing_sync_run_lines` (skipped-not-linked, per-channel success/failure).

The show page displays **aggregate status** per warehouse side, per-channel sub-status, skipped unlinked SKUs, and **Re-sync baris gagal saja** when the last run had failures.

**TikTok / Tokopedia** uses Partner `POST /product/{version}/products/{product_id}/inventory/update` via `TikTokListingStockWriter` (same OAuth as omnichannel TikTok reads). Path `{version}` defaults to **`202309`** (`TIKTOK_SHOP_INVENTORY_API_VERSION`), not product search `202502`. Tokopedia rows use `commerce_platform=TOKOPEDIA` on warehouse sync mapping; API path is the same Partner stack.

## Routes

- `POST /transactions/{transaction}/marketplace-listing-sync` — body `side`: `1` = sender, `2` = receiver (Jubelio convention); optional `mode`: `all` (default) | `failed_only`; legacy optional `channel` for maintainer tooling only.

## Jubelio warehouse stock push (same transaction show)

Manual transactions with mapped `jubeliosyncs` also show **Sinkron Jubelio** (`transactions/partials/jubelio-sync.blade.php`). Each push attempt is audited in `transaction_jubelio_stock_pushes` (per `transaction_id` + side). Failed or warning pushes surface **last error message** and **Retry Jubelio stock** on the show page. **Move** uses separate sender (side 1) and receiver (side 2) controls — two independent Jubelio adjustments.

Deploy migration:

```bash
php artisan migrate --path=database/migrations/2026_12_09_150000_install_transaction_jubelio_stock_pushes_table.php
```

## Related docs

- `doc/omnichannel-marketplace-returns.md` — returns listing loop.
- Project Context: `docs/marketplace-listing-sync-pilot.md` (Phase 0 manual push).