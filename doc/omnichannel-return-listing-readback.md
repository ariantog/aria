# Return listing observability — Shopee read-back & push types

**Pilot flag:** `OMNICHANNEL_RETURN_LISTING_SYNC` (default off)  
**SKU gate (automatic paths only):** `MARKETPLACE_STOCK_PUSH_ITEM_IDS` — manual Returns **Push Shopee listing** (`return_manual_shopee`) and transaction show (`transaction_manual`) push all linked SKUs without this allowlist.

## What Aria records

On Shopee listing **write** (return webhook correct + verify multi-channel push), `MarketplaceListingStockPusher`:

1. **Read** marketplace sellable at `platform_location_id` via Stock Open API `get_model_list` → `marketplace_qty_before`
2. **Write** `update_stock` with Aria-computed sellable → `requested_qty`
3. **Read again** after success → `marketplace_qty_after`, `read_at`
4. Stores triggering Shopee webhook **`shopee_push_code`** when the write came from push code 3 ingest

Audit table: `marketplace_listing_stock_pushes`. UI: **Omnichannel → Settings → Listing sync audit**.

## Shopee Console — Push Mechanism subscriptions

`PersistShopeePushInboxJob` **persists every accepted push code** to `shopee_push_inbox` when `SHOPEE_PUSH_STORE_INBOX=true` (default). Side effects differ:

| Push code | Console name (typical) | Inbox | Order ingest / shadow | on_order | Return listing correct |
|-----------|------------------------|-------|------------------------|----------|-------------------------|
| **0** | URL verify | Yes | No | No | No |
| **1** | Shop authorization | Yes | No | No | No |
| **3** | **Order status update** | Yes | Yes | If `SHOPEE_PUSH_ON_ORDER_ENABLED` | If `OMNICHANNEL_RETURN_LISTING_SYNC` + return status |
| **4** | Tracking number | Yes | No | No | No |
| **7** | Reserved stock | Yes | No | No | No (observability — correlate with listing bumps) |
| **8** | Item promotion / stock-related* | Yes | No | No | No |
| **30** | Package fulfillment | Yes | No | No | No |

\* Enable **7** and **8** if your Console lists them — they help answer “when did Shopee change listing qty?” without inferring only from order status.

**Minimum for return listing pilot:** **3** (order status).  
**Recommended for step-3 timeline:** **3 + 7** (and **8** if shown in your app's Push Mechanism checklist).  
Reference: [Shopee Push Mechanism guide](https://open.shopee.com/developer-guide/18).

Only **code 3** runs `ShopeeOrderStatusIngest`, `ShopeePushWebhookOnOrderApplicator`, and `OmnichannelReturnShopeeListingCorrector` inside `PersistShopeePushInboxJob`.

## Migration (prod)

```bash
php artisan migrate --path=database/migrations/2026_11_28_250000_add_listing_push_readback_columns.php
```

## Related docs

- `doc/omnichannel-marketplace-returns.md` — return listing sync overview
- `doc/omnichannel.md` — push code 0 vs 3 vs 30
- Project store `docs/omnichannel-return-listing-target-flow.md` — maintainer target flow steps 3–8