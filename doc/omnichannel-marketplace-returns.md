# Omnichannel marketplace returns

Native returns: **`marketplace_channel_orders`** + **Omnichannel → Returns** (`/omnichannel/returns`).

**Age / rolling window:** Marketplace returns are **not** limited by a 30-day (or any) cutoff on `marketplace_ordered_at` / `last_event_at`. List scope, **Partial**, **Verify**, and native RETURN posting use return/cancel signals, warehouse mapping, and linked SELL only. Optional **date_from** / **date_to** on the returns list filter rows by those columns when ops set them. Native **SELL** posting has no age limit either (January 2027), so Verify can post the missing SELL of an old order first; see `doc/omnichannel.md` ("No age limit on a SELL").

## Product flow (ops)

| # | Step | Toggle? | Effect |
|---|------|---------|--------|
| 1 | Marketplace return/cancel signal | No | Queue row only — no stock, no listing API (default) |
| 2 | **Verify** (physical receipt) | No — always | **RETURN transaction** — stock back in Aria |
| — | Manual listing row actions | Manual | **Push Shopee listing** / **Push semua channel listing** on Returns (only path for marketplace deduct) |

**No cron** and no CLI batch for live RETURN stock. `omnichannel:post-shipped-orders --returns` requires `--dry-run` (shadow). Cron row `… --returns` is deprecated/inactive.

## Stock (Verify)

**Verify** always attempts a native RETURN when eligibility passes (`OmnichannelReturnVerifyPostFollowUp` → `postOrder(..., false)`). **Not** gated on `OMNICHANNEL_POST_RETURNS` for ops.

Env (maintainer / shadow only):

| Variable | Default | Purpose |
|----------|---------|---------|
| `OMNICHANNEL_POST_RETURNS` | `false` | Legacy; does **not** block Verify stock post |
| `OMNICHANNEL_POST_RETURN_DRY_RUN` | `false` | Shadow when calling poster without explicit live override |

**Verified but not posted** rows (Verify succeeded but RETURN failed): **Post RETURN** on the Verified tab calls the same path as Verify follow-up (`OmnichannelReturnVerifyPostFollowUp` → sell backfill + `postOrder`).

### Per-line exclusions (Jubelio-handled lines)

On **Omnichannel → Returns**, before **Verify**, ops can **exclude** individual line items from the native RETURN post. Use this when part of the return is processed in **Jubelio** (Verify / RETURN in Aria should not include those lines).

| Piece | Behavior |
|-------|----------|
| Storage | `marketplace_channel_orders.return_excluded_line_keys` — JSON array of stable line keys (`shopee:item:model`, `tiktok:product:sku`, or `sku:…`) |
| UI | Pending-verify rows with resolvable lines: check **Exclude (Jubelio)**, then **Save line exclusions** (English labels). At least one line must stay included. |
| Verify / poster | `OmnichannelReturnOrderPoster` filters excluded lines before `OmnichannelPostSellItemMatcher`; warehouse stock moves only for included lines. |
| Listing push | Manual listing pushes use full shadow lines (not filtered by exclusions) unless changed in a later task. |

Service: `OmnichannelReturnLineExclusions`. Route: `POST …/line-exclusions` (`OmnichannelReturnsController@updateLineExclusions`).

## Listing marketplace deduct (manual only)

Automatic return listing was removed. **Verify** posts RETURN stock in Aria only; it does **not** push marketplace sellable.

- **Manual:** **Push Shopee listing** / **Push semua channel listing** on each Returns row.
- Shopee return/cancel webhooks **do not** push listing (`OmnichannelReturnShopeeListingCorrector` is permanently off).

Legacy `omnichannel_settings.return_verify_bundle_post_and_listing` and `OMNICHANNEL_RETURN_LISTING_SYNC` are ignored.

Sellable formula, audit, read-back: `doc/omnichannel-return-listing-readback.md`.

## Fetch order (maintainer)

**Omnichannel → Fetch order** (`MarketplaceOrderRefPullService` / `ShopeeOrderPollService`) always calls Shopee `get_order_detail`. When the pull snapshot is already in unified storage (`skipped_duplicate`), Aria still **refreshes** the Shopee shadow and runs the Current orders refresh pipeline (no duplicate webhook row). That re-runs **post-ship return detection** for `COMPLETED` orders using stored detail fields (`return_request_due_date`, `item_list.return_requested_qty` / `returned_qty`) via `ShopeePostShipReturnDetector`.

## Code map

- `OmnichannelReturnVerifyPostFollowUp` — RETURN on Verify
- `OmnichannelReturnVerifyBundleSettings` — auto listing gates always off (manual Returns actions only)
- `OmnichannelReturnOrderPoster::postOrder` — single-order post; `runBatch` for dry-run harness
- `ShopeePostShipReturnDetector` — COMPLETED + detail return qty / due date → return gate without overwriting `order_status`
- `TikTokPostShipReturnDetector` — COMPLETED + stored webhook/API `order_detail` cancel fields (`cancel_reason`, `cancel_user`, nested `return_line_items` / `return_items`, line `display_status` return/cancel markers, `return_quantity`) or prior CANCEL webhooks → return gate (TikTok often ends full post-ship refunds on **COMPLETED**, not `CANCEL`). When detector + status gate fail but ops still has physical return on **IN_TRANSIT** / in-flight headers or **COMPLETED**, **Verify** with checkbox `confirm_completed_return` stamps verify and persists `return_verify_note` prefix `[completed_tiktok_ops_confirm]` so the verify follow-up may post RETURN; list/cron SQL gates unchanged (fail-closed without that stamp).
- `doc/omnichannel-native-sell-post.md` — SELL posting + RETURN env legacy notes