# Transaction show — marketplace listing qty push (pilot)

Manual **Aria submit** transactions can push **computed listing sellable** to mapped Shopee / TikTok / Tokopedia warehouses from **`/transactions/{id}`**. This does **not** change `warehouse_item` — only marketplace listing APIs (same stack as returns pilot).

## When the UI appears

| Gate | Rule |
|------|------|
| Submit source | `submit_type = 1` (manual). Hidden for Jubelio cron (`2`) and omnichannel cron (`3`). |
| Type | Buy, Sell, Return, Return supplier, Move — same warehouse sides as Jubelio stock sync. |
| Mapping | At least one `marketplace_warehouse_syncs` row (or legacy `shopee_syncs` / `tiktok_shop_syncs`) on the relevant gudang. |
| Permission | `omnichannel-listing-push`, or `omnichannel-settings`, or `transactions-transaction-sync`, or `transactions-show`; superadmin bypass. |

**Move** shows **per marketplace** push/retry for sender and receiver gudang (Shopee and TikTok independently), analogous to Jubelio A/B sides.

## SKU coverage

**Manual push** sends **every line item** on the transaction that has marketplace mapping; SKUs without Shopee item/model or TikTok product/sku link are reported as errors in the flash. **`MARKETPLACE_STOCK_PUSH_ITEM_IDS` does not apply** — that allowlist gates only automatic return listing sync (`OMNICHANNEL_RETURN_LISTING_SYNC` webhook / verify paths).

Audit: `marketplace_listing_stock_pushes` with `trigger = transaction_manual`. Failed rows store **`error_message`** (plus `response_snippet` / HTTP status when present).

The show page displays **last status per channel** on each warehouse side. After a failure, use **Retry Shopee** or **Retry TikTok Shop** (not one combined retry).

**TikTok / Tokopedia** uses Partner `POST /product/{version}/products/{product_id}/inventory/update` via `TikTokListingStockWriter` (same OAuth as omnichannel TikTok reads). Path `{version}` defaults to **`202309`** (`TIKTOK_SHOP_INVENTORY_API_VERSION`), not product search `202502`. Tokopedia rows use `commerce_platform=TOKOPEDIA` on warehouse sync mapping; API path is the same Partner stack.

## Routes

- `POST /transactions/{transaction}/marketplace-listing-sync` — body `side`: `1` = sender, `2` = receiver (Jubelio convention); optional `channel`: `shopee` | `tiktok` (omit = all mapped channels on that side).

## Related docs

- `doc/omnichannel-marketplace-returns.md` — returns listing loop.
- Project Context: `docs/marketplace-listing-sync-pilot.md` (Phase 0 manual push).