# Omnichannel marketplace returns — verify, post, listing sync

Native returns live in **`marketplace_channel_orders`** and the **Omnichannel → Returns** queue (`/omnichannel/returns`). Physical stock still changes only when a RETURN transaction is posted (`OmnichannelReturnOrderPoster`).

## Workflow (ops)

| Step | UI / trigger | Stock |
|------|----------------|-------|
| Return signal | Webhook updates order status (`TO_RETURN`, cancel family, TikTok cancel) | No `warehouse_item` change |
| Physical verify | **Verify** on Returns queue | No stock change |
| Post RETURN | Cron `app:omnichannel-post-orders --returns` or **Post** button | `warehouse_item.quantity` increases via `TransactionService` |
| Listing sync (pilot) | See below | Listing APIs only — not physical |

## Listing sync loop (pilot)

Maintainer flow when Shopee bumps listing sellable on buyer return:

1. Shopee return webhook → Aria (`marketplace_channel_orders` / returns queue) — existing.
2. **Shopee listing correct** (optional): Aria pushes Shopee listing qty down to Aria-computed sellable — **no** `warehouse_item` change on webhook.
3. Ops **Verify** physical receipt.
4. **Verify listing push** (optional): push sellable to **mapped** Shopee + TikTok/Tokopedia warehouses for allowlisted SKUs (physical RETURN still posted separately).
5. **Manual Push Shopee listing** (Returns row action): push Aria sellable for **every line SKU** on that Shopee return to mapped Shopee locations — **bypasses** `MARKETPLACE_STOCK_PUSH_ITEM_IDS`; still skips SKUs without Shopee item/model link or missing warehouse mapping. Available **before or after Verify** (not gated on workflow status). Does not post RETURN or change `warehouse_item`. Audit trigger: `return_manual_shopee`.

Sellable formula (pilot): `max(0, physical − on_order − promo_lock − safety_buffer)` with safety buffer from **Omnichannel → Settings → Low stock (Shopee)** (`omnichannel_settings.shopee_low_stock_threshold`). Promo lock = `0` until Grok locks ship.

Audit rows: `marketplace_listing_stock_pushes` (idempotent per trigger × SKU × location × qty). Shopee pushes record **`marketplace_qty_before` → `requested_qty` → `marketplace_qty_after`** via Stock Open API read-back (`ShopeeListingStockReader`) plus **`shopee_push_code`** when triggered from webhook code 3. UI: Omnichannel → Settings → **Listing sync audit**. Console push types: `doc/omnichannel-return-listing-readback.md`.

TikTok/Tokopedia listing writes use Partner **Update Inventory** (`TikTokShopOpenApiService::updateProductInventory` → `TikTokListingStockWriter`); routed through `MarketplaceListingStockPusher` on verify multi-channel push and transaction show manual push when mapping + SKU link exist.

## Maintainer flags (`.env`)

| Variable | Default | Purpose |
|----------|---------|---------|
| `OMNICHANNEL_POST_RETURNS` | `false` | Master gate for native RETURN posting |
| `OMNICHANNEL_POST_RETURN_REQUIRE_PHYSICAL_VERIFY` | `true` | Cron/post button require verify |
| `OMNICHANNEL_RETURN_LISTING_SYNC` | `false` | Step 2 + 4: Shopee return webhook listing correct **and** post-verify multi-channel listing push |
| `MARKETPLACE_STOCK_PUSH_ITEM_IDS` | *(empty)* | Optional pilot allowlist for **automatic** return listing sync (webhook correct + post-verify push only). Manual **Push Shopee listing** and transaction show push ignore this list. |
| `MARKETPLACE_LISTING_PUSH_IDEMPOTENCY_TTL_MINUTES` | `120` | Skip duplicate successful pushes with same idempotency key |

**Verify behaviour**

- Flag off (default): **Verify** only sets `return_verified_*`; user posts RETURN separately; no listing API on returns.
- `OMNICHANNEL_RETURN_LISTING_SYNC=true`: Shopee `TO_RETURN` / cancel webhooks run listing correct; **Verify** runs `OmnichannelReturnVerifyListingPush::afterVerify` (listing push only) for line SKUs on `aria_warehouse_id` mapped shops. RETURN stock still requires `OMNICHANNEL_POST_RETURNS` + manual Post / cron.

## Behaviour table

| Signal | Shopee listing correct | Verify + listing push |
|--------|------------------------|------------------------|
| Shopee `TO_RETURN` / cancel webhook | Yes, if `OMNICHANNEL_RETURN_LISTING_SYNC` + SKU allowlist | — |
| Returns **Verify** | — | Yes, if `OMNICHANNEL_RETURN_LISTING_SYNC` + allowlist |
| Returns **Push Shopee listing** (manual) | — | Yes, all line SKUs (no pilot allowlist); Shopee v1 only |
| Physical stock | Never on webhook/listing push | Only when RETURN transaction posts |

## Transaction show (manual push)

For **manual** inventory transactions, ops can push listing sellable from **`/transactions/{id}`** (Move = two sides). See **`doc/transaction-marketplace-listing-sync.md`**.

## Code map

- `OmnichannelReturnShopeeListingCorrector` — hook from `PersistShopeePushInboxJob` (push code 3).
- `OmnichannelReturnVerifyListingPush` — chained from `OmnichannelReturnsController@verify`.
- `OmnichannelReturnManualShopeeListingPush` — `OmnichannelReturnsController@pushShopeeListing` (POST `omnichannel.returns.push-shopee-listing`).
- `MarketplaceListingStockPusher`, `ShopeeListingStockWriter`, `TikTokListingStockWriter`.
- `doc/omnichannel-native-sell-post.md` — native SELL/RETURN posting flags (complementary).

See also: `/cursor/stores/bc-b6977350-8be3-4a36-a966-943b4d89cf77/docs/marketplace-listing-sync-pilot.md` (phase 0 pilot plan).