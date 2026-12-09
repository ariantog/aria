# Omnichannel marketplace returns

Native returns: **`marketplace_channel_orders`** + **Omnichannel → Returns** (`/omnichannel/returns`).

## Product flow (ops)

| # | Step | Toggle? | Effect |
|---|------|---------|--------|
| 1 | Marketplace return/cancel signal | No | Queue row only — no stock, no listing API (default) |
| 2 | Auto marketplace listing push after Verify | **Yes — UI only, default off** | Post-verify listing push only (not `warehouse_item`; no Shopee return webhook deduct) |
| 3 | **Verify** (physical receipt) | No — always | **RETURN transaction** — stock back in Aria |
| — | Manual listing row actions | Manual | Push Shopee / semua channel anytime |

**No cron** and no CLI batch for live RETURN stock. `omnichannel:post-shipped-orders --returns` requires `--dry-run` (shadow). Cron row `… --returns` is deprecated/inactive.

## Stock (Verify)

**Verify** always attempts a native RETURN when eligibility passes (`OmnichannelReturnVerifyPostFollowUp` → `postOrder(..., false)`). **Not** gated on `OMNICHANNEL_POST_RETURNS` for ops.

Env (maintainer / shadow only):

| Variable | Default | Purpose |
|----------|---------|---------|
| `OMNICHANNEL_POST_RETURNS` | `false` | Legacy; does **not** block Verify stock post |
| `OMNICHANNEL_POST_RETURN_DRY_RUN` | `false` | Shadow when calling poster without explicit live override |

Break-glass: `OmnichannelReturnsController@post` (not in Returns UI).

### Per-line exclusions (Jubelio-handled lines)

On **Omnichannel → Returns**, before **Verify**, ops can **exclude** individual line items from the native RETURN post. Use this when part of the return is processed in **Jubelio** (Verify / RETURN in Aria should not include those lines).

| Piece | Behavior |
|-------|----------|
| Storage | `marketplace_channel_orders.return_excluded_line_keys` — JSON array of stable line keys (`shopee:item:model`, `tiktok:product:sku`, or `sku:…`) |
| UI | Pending-verify rows with resolvable lines: check **Exclude (Jubelio)**, then **Save line exclusions** (English labels). At least one line must stay included. |
| Verify / poster | `OmnichannelReturnOrderPoster` filters excluded lines before `OmnichannelPostSellItemMatcher`; warehouse stock moves only for included lines. |
| Listing push | Manual / auto listing pushes still use full shadow lines (not filtered by exclusions) unless changed in a later task. |

Service: `OmnichannelReturnLineExclusions`. Route: `POST …/line-exclusions` (`OmnichannelReturnsController@updateLineExclusions`).

## Listing auto-sync (UI switch only)

**Settings → Fulfillment → Return auto listing — marketplace deduct** (`return_verify_bundle_post_and_listing`, default **off**).

When **on**:

- After **Verify**: all-channel listing push (`OmnichannelReturnVerifyBundleFollowUp`)

Shopee return/cancel webhooks **do not** push listing (Shopee does not auto-restock on return; `OmnichannelReturnShopeeListingCorrector` is disabled).

When **off** (aria3 default): manual row pushes only. Keep **`OMNICHANNEL_RETURN_LISTING_SYNC` unset or `false`** and this Fulfillment switch off; use **Push Shopee listing** / **Push semua channel listing** on the Returns row. **Verify still posts RETURN stock** — listing auto-sync is separate.

Ops must **not** use `.env` `OMNICHANNEL_RETURN_LISTING_SYNC` for cutover — legacy code fallback when UI toggle is off.

Sellable formula, audit, read-back: `doc/omnichannel-return-listing-readback.md`.

## Fetch order (maintainer)

**Omnichannel → Fetch order** (`MarketplaceOrderRefPullService` / `ShopeeOrderPollService`) always calls Shopee `get_order_detail`. When the pull snapshot is already in unified storage (`skipped_duplicate`), Aria still **refreshes** the Shopee shadow and runs the Current orders refresh pipeline (no duplicate webhook row). That re-runs **post-ship return detection** for `COMPLETED` orders using stored detail fields (`return_request_due_date`, `item_list.return_requested_qty` / `returned_qty`) via `ShopeePostShipReturnDetector`.

## Code map

- `OmnichannelReturnVerifyPostFollowUp` — RETURN on Verify
- `OmnichannelReturnVerifyBundleSettings::postVerifyListingEnabled()` — UI toggle OR legacy env (`OMNICHANNEL_RETURN_LISTING_SYNC`) for post-verify only; webhooks always off
- `OmnichannelReturnOrderPoster::postOrder` — single-order post; `runBatch` for dry-run harness
- `ShopeePostShipReturnDetector` — COMPLETED + detail return qty / due date → return gate without overwriting `order_status`
- `doc/omnichannel-native-sell-post.md` — SELL posting + RETURN env legacy notes