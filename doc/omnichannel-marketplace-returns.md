# Omnichannel marketplace returns — verify, post, listing sync

Native returns live in **`marketplace_channel_orders`** and the **Omnichannel → Returns** queue (`/omnichannel/returns`).

## Stock (warehouse_item)

| Step | UI / trigger | Stock |
|------|----------------|-------|
| Return signal | Webhook updates order status (`TO_RETURN`, cancel family, TikTok cancel) | No change |
| **Verify** | **Returns → Verify** (physical receipt) | **Only ops path:** creates RETURN when `OMNICHANNEL_POST_RETURNS=true` (`OmnichannelReturnVerifyPostFollowUp` → `OmnichannelReturnOrderPoster::postOrder`) |

There is **no** cron or CLI batch that posts RETURN for ops. `omnichannel:post-shipped-orders --returns` runs **dry-run shadow only** (`--dry-run` required). The Cron Manager row `omnichannel:post-shipped-orders --returns` stays **inactive** (deprecated).

Maintainer break-glass: `OmnichannelReturnsController@post` and `postOrder()` remain for rare recovery; not exposed in the Returns UI.

## Listing (marketplace APIs only — not physical stock)

| Step | Trigger | Stock |
|------|---------|-------|
| Shopee listing correct | Shopee return webhook when auto listing on | No `warehouse_item` change |
| After Verify listing push | Settings auto-listing toggle **on** | No stock change |
| Manual row actions | Push Shopee / Push semua channel | No stock change |

### Ops toggle (authoritative)

**Settings → Fulfillment → Return auto listing (ops)** — key `return_verify_bundle_post_and_listing` (default **off**).

When **on**:

- Shopee `TO_RETURN` / cancel webhooks run listing correct (`OmnichannelReturnShopeeListingCorrector`).
- After **Verify**, push sellable to all mapped channels for every linked line SKU (`OmnichannelReturnVerifyBundleFollowUp`).

When **off** (aria3 default): listing is **manual** only (row actions or transaction show).

Do **not** use `.env` for ops cutover. Legacy `OMNICHANNEL_RETURN_LISTING_SYNC` remains a code fallback for maintainer/tests when the UI toggle is off.

Sellable formula: `max(0, physical − on_order − promo_lock − safety_buffer)` (safety buffer from **Omnichannel → Settings → Low stock (Shopee)**). Audit: `marketplace_listing_stock_pushes`. See `doc/omnichannel-return-listing-readback.md`.

## Maintainer flags (`.env`)

| Variable | Default | Purpose |
|----------|---------|---------|
| `OMNICHANNEL_POST_RETURNS` | `false` | Master gate: **Verify** may create RETURN transactions (stock). When `false`, Verify only sets `return_verified_*`. |
| `OMNICHANNEL_POST_RETURN_DRY_RUN` | `false` | Legacy dry-run for direct `postOrder` callers in code paths that still read it |
| `OMNICHANNEL_RETURN_LISTING_SYNC` | `false` | Legacy fallback for auto listing when UI toggle is off |

Config (`config/marketplace.php` → `post_return`): `require_physical_verify` default `true` (batch dry-run harness respects verified rows only).

## Behaviour summary

| Action | Physical stock | Listing APIs |
|--------|----------------|--------------|
| Return webhook / signal | No | Webhook correct only if **Settings auto listing** on |
| **Returns Verify** | Yes when `OMNICHANNEL_POST_RETURNS=true` | After-verify push only if **Settings auto listing** on |
| Manual Push Shopee / semua channel | No | Yes (manual) |
| `app:omnichannel-post-orders --returns` without `--dry-run` | **Blocked** | — |
| `app:omnichannel-post-orders --returns --dry-run` | No (shadow) | — |

## Code map

- `OmnichannelReturnVerifyPostFollowUp` — post RETURN after Verify when master gate on.
- `OmnichannelReturnVerifyBundleFollowUp` — all-channel listing after Verify when UI toggle on.
- `OmnichannelReturnVerifyBundleSettings::autoListingEnabled()` — UI toggle OR legacy env for webhook/verify listing gates.
- `OmnichannelReturnOrderPoster` — `postOrder()` (Verify, break-glass `@post`); `runBatch()` for dry-run harness only in practice.
- `OmnichannelReturnShopeeListingCorrector`, `OmnichannelReturnVerifyListingPush`, manual listing push controllers.
- `doc/omnichannel-native-sell-post.md` — native SELL/RETURN env flags (complementary).