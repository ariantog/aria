# Omnichannel dashboard (phase 1)

## Sidebar navigation (v1 unified group)

Collapsible **Omnichannel** menu (like Transactions):

| Label | Route | Permission |
|-------|-------|------------|
| **Orders** | `GET /omnichannel/orders` | `omnichannel-orders`, `omnichannel-view`, or `tiktok-shop-view` |
| **On-order items** | `GET /omnichannel/on-order-items` | `Omnichannel::userCanOrders` (same as Current orders) |
| **Compare** | `GET /omnichannel` | `omnichannel-view` (shadow Shopee vs Jubelio — kept separate from Orders) |
| **Settings** | `GET /omnichannel/settings?tab=…` | `omnichannel-settings` or `omnichannel-view` |
| **Tools** | `GET /omnichannel/tools` | `omnichannel-tools` (superadmin bypass) |

**Legacy redirect:** `GET /marketplace/webhooks` and `GET /tiktok-shop/webhooks` redirect to **Omnichannel** (`/omnichannel/orders`) with the full query string preserved (including `view=events|orders`).

**Orders / Webhooks UI:** `GET /omnichannel/orders` defaults to **`view=orders`** (**Current orders** / **Siap Proses** workflow tab). Use **`view=events`** for the raw `marketplace_webhook_events` inbox (including non-order pushes). **Current orders** reads `marketplace_channel_orders` with an inline **workflow pill bar** (no overflow `…` dropdown): `Semua`, `Belum Dibayar`, `Error` (number), `Siap Proses` (number), `Request Batal` (number), `Siap Kirim`, `Dalam Pengiriman`, `Selesai`, `Dibatalkan`, `Total [N]`. Only **Siap Proses**, **Request Batal** and **Error** show a number (`OmnichannelOrdersWorkflowBadgeCounts`, not cached): the first two from one `COUNT(*) … GROUP BY ops_bucket_code` (ari, 2027-01-01: "only load db for unprocessed rows, and then only run count on unprocessed and request batal, no async"), **Error** from one count with the rule of its tab (ari, 2027-01-02: "yes, add the counter, because the omni page is fast now"); it counts what a click on the pill lists, so the 7 days that **Semua** applies by itself do not count, dates picked by the user do. For the other tabs, open the tab and read **Total**. See [What opening the orders page costs](#what-opening-the-orders-page-costs). **Order ref / resi** search from the filter form matches across **all** workflow tabs (skips the active tab gate and date window, same idea as Jubelio invoice search). Persisted columns **`workflow_status`**, **`error_status`**, **`error_message`** (`MarketplaceChannelOrderWorkflowResolver`) power workflow pills vs the parallel **Error** pill only: **`MarketplaceChannelOrderOpsBucket::applyOpsBucketFilter`** for `ops_bucket=error` always uses **`error_status IS NOT NULL`** without orders closed by **Tandai selesai** (never `ops_bucket_code = error`), so rows stay visible regardless of workflow bucket; see [Error tab](#error-tab). **Belum Dibayar** lists `order_status = UNPAID` only (TikTok `ON_HOLD` is in **Semua** only); both already hold their stock ([Unpaid orders reserve stock](#unpaid-orders-reserve-stock)); an unpaid row carries a coloured **Belum dibayar** chip in every tab (Semua, Error, search results), and **Filters → Ops / post-sell → Belum dibayar** (`status[]=unpaid`) combines it with other tabs; a tab without any status for the chosen channel lists nothing. Expand an order row for lazy detail.

**Order data XLSX export (CTS / MOR layout):** `GET /omnichannel/export-data` (form) and `GET /omnichannel/export-data/download` — same permission as orders list (`Omnichannel::userCanOrders`). Sheet **Data1** columns match maintainer CTS sample; one row per linked line SKU; filters: date range, channel, gudang, optional ops/sell status union. Rows are sorted by **Tanggal** (Aria `first_received_at`) **descending** — newest first, matching maintainer MOR exports (`OmnichannelOrderDataExport::exportOrderIdsSortedByTanggalDesc`). Generation streams after response headers (`set_time_limit(0)`); column autosize runs only when the export has ≤500 data rows (wider ranges use fixed widths). Recommended window ~31 days unless filters are narrowed. Export path does not call live marketplace APIs (`allowLiveMarketplaceApi: false` on financial totals).

**Monthly order report (MOR, browser table + CSV):** `GET /omnichannel/monthly-report` and `GET /omnichannel/monthly-report/download` — same permission as orders list. Subset of export columns for on-screen review; filters mirror export-data plus **order ref** (partial), **item SKU** (Aria `items.code`, case-insensitive; when set, only matching line rows per order), and optional multi **status** (`status[]` / `OmnichannelOrdersListStatusFilter`). Date range defaults to the **current calendar month** (`date_from` / `date_to` on `marketplace_ordered_at` via `MarketplaceWebhookInboxQuery`). Order ref search skips the date window (same as Current orders). CSV filename: `omnichannel-monthly-report-{date_from}_{date_to}.csv`.

**Current orders CSV export:** `GET /omnichannel/orders/export-siap-proses` — same permission as orders list (`Omnichannel::userCanOrders`). Uses the **same filters as the visible Current orders table** (`MarketplaceWebhookInboxQuery::parseFilters` / `ordersQuery`: ops bucket tab, sell-post KPI, channel, dates, gudang, kurir, status, multi-bucket checkbox, …) and exports **all matching rows** (pagination stripped), not only the current page. UTF-8 CSV columns `No Pesanan,SKU,Qty,EXPEDISI`; one row per linked line (SKU = Aria `items.code` when resolvable). Filename `laporan pesanan DDMMYY.csv` where `DDMMYY` comes from `date_to`, else `date_from`, else today. Button on Current orders when ops cards are shown.

**Kurir / shipping agent filter (Current orders):** Column `marketplace_channel_orders.shipping_agent` (nullable, ops-meaningful composite label e.g. `JNE Reguler`, `J&T Express`, `SPX Instant / Sameday`, `SiCepat Ekonomis` — not bare `Reguler`/`JNE` when carrier + tier exist in payload). Filled on webhook/detail warehouse persist from Shopee `package_list` / allocated `shipping_carrier` (checkout `Reguler (Cashless)` → `Reguler (Belum alokasi)` until 3PL assigned) and TikTok `shipping_provider` + `delivery_option_name`. Rows re-enrich when the stored label is incomplete.

**Kurir name mapping (maintainer):** Table `omnichannel_courier_mappings` (UI: **Omnichannel → Settings → Kurir mapping**) is the source of truth: each row has a stable `slug` (`key`), one `label` (dropdown + new writes), JSON `aliases` (legacy DB / marketplace spellings), and `in_filter`. First migration seeds rows from `config/omnichannel_courier_mapping.php` when the table is empty. `OmnichannelCourierMapping` loads rows with a short-lived cache (busted on CRUD). Resolver + backfill normalize to `label`; the Kurir filter expands a selected label to `whereIn` on all aliases for that slug. Unknown DISTINCT values still appear once as extras.

Filter: **Kurir** dropdown = map entries with `in_filter` ∪ scoped DISTINCT unknowns (max 50, cached); bare `Reguler`/`JNE`/`JNT`/`Instant` omitted from options. Backfill: `php artisan omnichannel:backfill-shipping-agent --limit=50`, `--incomplete`, or `--canonicalize-aliases` (rewrite known aliases to display labels). Channel filter **Tokopedia (TikTok Partner)** matches rows with `commerce_platform=TOKOPEDIA` (case-insensitive) on unified tables; **TikTok Shop** excludes Tokopedia-tagged rows. The **Shop** list column and filter dropdown appear only when **mapped** sync rows (`shopee_syncs`, `tiktok_shop_syncs`, `marketplace_warehouse_syncs`) expose **more than one** `shop_ref` for the active channel scope — not raw webhook history (single-shop aria3 installs hide the column). A `shop_ref` filter hides the column while keeping the filter visible.

**Marketplace returns list (`GET /omnichannel/returns`):** Same filter vocabulary as Current orders, parsed by `OmnichannelReturnsListFilters::parseFilters` and applied in `OmnichannelMarketplaceReturnWorkflow::listQuery` / `statsCounts`. **Invoice** (indexed `order_ref` equality / return-invoice linkage) and **order / return ID** (`order_ref` `LIKE`) skip the workflow-tab gate and list date filters so targeted lookup stays fast. The tab of a listed order is read from the stored column `return_queue_status`, and only two tabs carry a number — see **What opening the Returns page costs** below. Default view leaves **date_from** / **date_to** empty (all return-eligible dates — use optional calendar filters to narrow; no post-return age cutoff). **Gudang** uses `aria_warehouse_id` with the same shop-ref OR-unassigned pattern as orders; **Omnichannel warehouse ACL** (`all_omnichannel_warehouses` + `user_omnichannel_warehouses`; null/zero gudang still visible to scoped viewers). **Kurir** expands aliases via `OmnichannelKurirFilterCatalog`. **Platform return status** (`order_status` substring) and **workflow** tabs (pending / verified / posted / dismissed / all) stack with channel, dates, gudang, kurir, and shop. Workflow tab links and pagination preserve active query params; **Reset** clears filters. List paint is DB-only (no per-row marketplace API). Kurir dropdown DISTINCTs are scoped through `baseReturnRowsQuery` and cached briefly.

**Which orders are on the Returns page (Jan 2027):** "Menunggu verifikasi" used to list every cancelled order, also the ones cancelled before payment or before the parcel left, where Verify changes nothing. `OmnichannelMarketplaceReturnWorkflow::applyReturnSignalScope` now lists:

- a buyer return in progress (Shopee `TO_RETURN`) and the post-ship return signals, as before;
- a **cancelled** order only when something has to come back: **Sudah diserahkan kurir** was clicked, the marketplace reported it shipped (a stored webhook event with a `MarketplaceOrderShippedEvidence` status, kept 90 days), a SELL exists (`posted_transaction_id`, `native_marketplace_posted` or `has_sell_invoice`), its units are still reserved (`marketplace_on_order_reservations`), or it is a FLEXI order with Minta AWB done (its units were moved to the FLEXI gudang);
- everything already verified, posted or dismissed, in its own tab.

Shopee `IN_CANCEL` is no longer listed: an open request is answered in **Request Batal**. An AWB scan alone does not list a cancelled order, because its units came back by themselves ([Cancelled before pickup](#cancelled-before-pickup)). The tab numbers use the same scope. A search by invoice or order ref still finds every order, and the Verify gate (`OmnichannelPostReturnEligibility::passesReturnGate`) is unchanged.

**TikTok / Tokopedia return after delivery (Jan 2027, case TikTok order 587541035296589319):** TikTok keeps a returned order at `COMPLETED`; Get Order Detail shows nothing of the return except a `cancel_reason`. The return is reported only in **webhook type 12** (`order_id`, `return_id`, `return_type`, `return_status`, `return_role`, `update_time`; the type 2 twin with numeric codes is not read). Aria used to store those webhooks and read none, so the order never reached Returns. Now:

- `PersistTikTokShopWebhookInboxJob` hands every type 12 body to `TikTokOrderReturnNotices`, which keeps **one row per return** in `marketplace_order_returns` with its last status. `update_time` decides which notice is newer (they can arrive out of order); inside the same second the status that is further along stays (TikTok sends `..._COMPLETE` and `..._SUCCESS` together). The table outlives the 90-day webhook pruning.
- The order is listed in **Menunggu verifikasi** (`OmnichannelReturnsPostShipListScope`) and passes the Verify gate (`TikTokPostShipReturnDetector`) while it is `COMPLETED` / `DELIVERED` / `IN_TRANSIT` / `PARTIALLY_SHIPPING` and has a return that **brings goods back**: `return_type` is not `REFUND` (money only, the buyer keeps the goods) and `return_status` does not end in `CANCEL` / `REJECT` (withdrawn or rejected). A finished, refunded return stays listed: the stock comes back only at Verify. `REJECT_RECEIVE_PACKAGE` stays listed too, the parcel did arrive.
- **Nothing is posted by the notice.** SELL and stock stay as they are while the parcel travels; Verify posts the RETURN as for any other return (rule: once a parcel left the gudang, stock comes back only through Returns → Verify).
- The Returns row and the order detail page show TikTok's return status ("Retur Tiktok: Barang sudah dikirim pembeli"); the webhook log names type 12 rows "Retur" with that status.
- **Batalkan skip** (`OmnichannelReturnQueueReconciler::undismiss`, route `omnichannel.returns.undismiss`) puts a skipped row back in the queue. A skip only sets a mark, so taking it away changes no stock. Needed because a row skipped while the parcel was still on its way could never be verified.
- Returns whose notices arrived before the table existed: `omnichannel:tiktok-returns` lists them from the stored webhooks with what Aria shows for each (`--execute` stores them; no SELL, RETURN or stock is changed). **Ambil data terbaru** on one order reads its stored notices again as well.
- Do not go back to reading a return from the order status or from Get Order Detail, and do not post anything when a notice arrives. Regression: `OmnichannelTikTokReturnNoticesTest` (built on the production webhook bodies).
- Not built: asking TikTok's return API (`/return_refund/202309/returns/search`), so a return whose webhook never arrived is still found only by searching the order on the Returns page and ticking "Saya konfirmasi barang retur fisik diterima".

### Error tab

An order is here when somebody has to do something, and leaves when that is done. `MarketplaceChannelOrderWorkflowResolver` picks the first reason that applies; the tab shows it as a chip plus one line with what to do.

| Chip | `error_status` | Meaning | Leaves when |
|------|----------------|---------|-------------|
| Gudang belum dipetakan | `no_warehouse` | The order detail was read, but the order's marketplace location has no Aria gudang, so nothing is reserved and nothing can post | The location is mapped; the 5-minute enrich job then gives the order its gudang and reserves |
| SKU belum link | `unlinked_item` | An item line has no Aria SKU, also a Shopee listing **without variants** (product id only, no model id) | The SKU is linked |
| Stok kurang | `stock_shortage` | The gudang has fewer units than the order | Stock arrives |
| Enrich gagal | `enrich_failed` | Order detail could not be loaded | The detail loads |
| Gagal AWB | `awb_failed` | Minta or Unduh failed | The AWB succeeds, or the order moves on |
| Gagal post | `post_failed` | Another post block, e.g. gudang not mapped | The block is fixed |

Any SELL (cron, button or typed in) and **Tandai selesai** always take the order out. Not an error: an order that left the gudang and waits for the cron (at any age), and a FLEXI order on **Menunggu**. There is no "Lewat 30 hari" any more, see [No age limit on a SELL](#no-age-limit-on-a-sell). **Belum scan** (`not_scanned`), **Belum unduh AWB** (`not_downloaded`) and **Belum ada SELL** (`sell_missing`) are no longer written either: a missing scan, Unduh or click never holds a SELL back, see [A SELL is only stopped by a cancel before the parcel left](#a-sell-is-only-stopped-by-a-cancel-before-the-parcel-left). A row stored with one of them keeps its chip until the cron looks at the order again.

**Tandai selesai** clears an error by hand (ari, 2027-01-02: "user will need a button to clear the old error, either individually or group"). It is on every row with an error, in this tab and in any other (under the row's main button, and it opens a warning first, see [How an order row reads](#how-an-order-row-reads)), in the toolbar for the selected rows, and on the order page. An order of more than 30 days that is still unfinished has the button in every tab, also without an error (an old unpaid order that is not short on stock has none). (Permission `omnichannel-orders-mark-finished`, `OmnichannelMarkOrderFinishedService`, which decides again on the server). It never posts a SELL or RETURN. What it does depends on the order (`finishMode()`):

- **Not shipped as far as Aria knows** (unpaid, or waiting to be packed): the marketplace is asked first, because the usual cause is a cancel whose push never arrived (Tokopedia 587454985465398280, UNPAID in Aria since 29 November, CANCELLED at TikTok). Cancelled: the order moves to **Dibatalkan**, the error is gone and the units go back, the same steps as a cancel push. Still open: **not** closed, with any tick, because a buyer waits for it. No answer: refused, unless the order is more than 30 days old; then it is closed and the units go back. A group asks the marketplace for at most 20 seconds per click and says which orders are left.
- **Left the gudang without a SELL** (shipped, completed, cancelled after shipping, scanned, handed to the courier): refused until the user ticks **Tutup tanpa SELL** or confirms the same question on the row (`without_sell=1`). After closing, nothing reminds anybody of the missing SELL, and on 2027-01-02 none of the 265 orders in the tab had one. A parcel that left needs no click: once its error is fixed (stock, SKU, gudang) the cron posts the SELL. The reservation stays, because only a SELL uses it up. An order that turns out to have left only when the marketplace is asked gets this question on the next click.
- **Has a SELL, or cancelled before it left:** closes at once (such orders normally leave the tab by themselves).

A closed order stays closed: no refresh, push or cron brings it back to this tab or reserves stock for it again (`MarketplaceOnOrderReserveEligibility`). The reason is in `ops_manually_finished_note` ("Ditutup tanpa SELL.", "Ditutup, marketplace tidak menjawab."), shown on the order page. Closed by mistake: **Sudah diserahkan kurir** and then **Buat Transaksi Manual** on the order page still work; the cron leaves closed orders alone. Regression: `OmnichannelClearErrorOrdersTest`, `OmnichannelErrorAndUnpaidTabTest`.

#### How old a status is, and asking again

ari, 2027-01-02: "if user can somehow know the status of the order, it will make decision making easier". Aria learns a status from pushes; when one is lost, the status on the page is old.

- **Under the status of every unfinished row:** `per 29/11/2026 12:29 · 34 hari lalu`, the last time the marketplace said anything about the order (`MarketplaceChannelOrder::lastHeardAt()`: the later of `last_event_at` and `detail_enriched_at`, which every read of the marketplace sets). Amber after 7 days. No query and no marketplace call while the page renders.
- **Ambil status terbaru** in the toolbar asks the marketplace about the selected orders (`MarketplaceOrderStatusCheck`, one call per order, at most 20 seconds per click, longest not read first) and shows one line per order: old and new status, units that went back, the tab and error it has now, or that the marketplace gave no answer. A new status is saved with the same steps as a push. Anybody who may open the orders page may use it.
- **All unfinished orders at once:** `php artisan omnichannel:refresh-open-orders` lists what would change, `--execute` saves it. `--channel=`, `--order=` (repeatable) and `--limit=` narrow it. It includes orders that no tab shows (saved without a status, with `FULFILLMENT:…`, or before their tab existed). Safe to repeat: it never closes an order.
- A "still waiting" answer never replaces a later status of Aria's own.

**Ambil data terbaru** on the order page says what it changed ("Status berubah: UNPAID → CANCELLED. Error sudah hilang."), or that the marketplace gave no data.

#### The tab corrects itself

ari (2027-01-02), with over 300 orders in the tab that were no error any more (stage **Selesai**, SELL column **Eligible**, chip still **Belum scan**): "a tool that actually checks those errors, find the actual non-error orders that are wrongly posted as error and corrects it" and "prevent this from happening again".

`error_status` is stored when an order is saved. Stock that arrives saves nothing, a SELL typed in under another invoice saves nothing, and a deploy can change the rule under every stored reason. So the stored reasons are checked again by `MarketplaceOrderErrorSweep`, which recomputes the stored flags of an order and never posts a SELL, moves stock or closes an order:

| When | What | Limit |
|------|------|-------|
| every `omnichannel:post-shipped-orders` cron run (5 min), after posting | `tick()`: every order in the tab and every order that left the gudang without a SELL | 500 orders or 20 seconds per run; a longer list goes on where the last run stopped |
| **Cek ulang error** on the Error tab (`omnichannel.orders.recheck-errors`, anyone who may open the orders page) | `recheckErrorTab()`: every order in the tab. The message says how many were checked, how many left the tab and how many are still errors | 20 seconds per click; it says how many orders it did not reach, and the next click goes on with those |
| `php artisan omnichannel:refresh-order-errors` | `all()`: the same list as the cron without a limit, and prints the number per reason | none |

Rules that keep the tab right, do not take them out:

- **A reason that no rule writes any more is deleted before anything else**, in one statement for the whole table (`MarketplaceOrderErrorSweep::RETIRED_REASONS`, today `not_scanned`, `not_downloaded`, `sell_missing`). It does not wait for the order's turn, so the chips are gone at the first cron run after a deploy, and they are gone again five minutes after a queue worker that was not restarted wrote one. **When you retire an error reason, add it to that list**; nothing has to be run after the deploy.
- **The whole list every run.** Until 2027-01-02 a run looked at the next 100 orders, so after a rule change 300 orders kept a wrong chip for several runs.
- **One run remembers which tables and columns exist** (`MemoizedSchemaBuilder::during()`). One look at one order asks that several hundred times, and on MySQL each question is a query: 6 completed orders took 7,999 such queries before and take 16 now (`OmnichannelErrorRecheckTest`). Without it the time limit is reached after a few dozen orders.
- **Staff have no command line.** What they need is the button; the command is for the maintainer.
- **A tab pill links to the first page of its tab**: it drops `page` and keeps the filters and rows per page (ari, 2027-01-02). ari was on page 7 of the tab when the check left 22 orders, saw "Total 22" above "Tidak ada data untuk filter ini", and clicking **Error** again led to the same empty page 7.

### A SELL is only stopped by a cancel before the parcel left

ari's rule (2027-01-02): "sell should not be blocked, unless if it's cancelled before leaving the warehouse". Until then the cron posted only from Siap Kirim, which a Shopee order reached with Unduh in Aria **and** a scan, a TikTok / Tokopedia order with a scan, and any order with **Sudah diserahkan kurir**. Everything else that had left waited in the Error tab for a click: on 2027-01-02 that was 273 orders (127 **Belum unduh AWB**, 113 **Belum scan**, 33 "Gagal post: Order belum memenuhi gate shipped."), and 160 of them were Shopee orders that were scanned but whose AWB was printed outside Aria.

- **Left the gudang, so the SELL is owed** (`MarketplaceChannelOrderWorkflowResolver::orderLeftWarehouseForSellPosting()`): the AWB was scanned on Aria Mobile, **or** somebody clicked **Sudah diserahkan kurir**, **or** the marketplace reports a shipped-or-later status (`MarketplaceOrderShippedEvidence::statusIsShipped`: Shopee `SHIPPED` / `TO_CONFIRM_RECEIVE` / `TO_RETURN` / `COMPLETED`, TikTok and Tokopedia `PARTIALLY_SHIPPING` / `IN_TRANSIT` / `DELIVERED` / `COMPLETED`). Any one is enough, on every channel. The next `omnichannel:post-shipped-orders` tick posts the SELL; nobody has to click.
- **Cancelled:** a SELL only when the parcel left before the cancel and its units are still reserved (`OmnichannelPostSellEligibility::cancelledAfterLeavingStillNeedsSell()`, which asks `MarketplaceOnOrderCancelRelease::parcelLeft()`: **Sudah diserahkan kurir**, or the marketplace ever reported it shipped). An AWB scan alone does not count here, because a scan happens while packing (ari, 2026-12-31). The cron posts that SELL as well; **Returns → Verify** then posts the return, and still never creates the SELL itself.
- **What still holds a SELL back**, each with its own chip in the Error tab: gudang not mapped, SKU not linked, stock short, order lines or channel customer missing. A FLEXI order waits for Shopee's rupiah amount (**Menunggu**, not an error). An order that already has a SELL under any known invoice shape, or was closed with **Tandai selesai**, never posts (`MarketplaceSellPostGuard`, unchanged and checked before the rule above).
- **Stage on the row:** a scan or handoff before pickup gives **Siap kirim** as before; an order the marketplace reports as shipped or completed is **Dalam pengiriman** / **Selesai**, scanned or not (`resolveWorkflowStatus()`).
- **Retired reasons:** `not_scanned`, `not_downloaded` and `sell_missing` are no longer written. Their constants and labels stay for a row that still carries one, but the first cron run after the deploy deletes them all at once ([The tab corrects itself](#the-tab-corrects-itself)); each order then becomes a candidate when that run or the next reaches it, and posts at the run after.
- **TikTok is asked for the lines of an order that left** whenever its stored flags are recomputed (`OmnichannelPostSellBlockEvaluator`), which is once per save. A pull of one order (`TikTokOrderPullService::pullAndIngestOrder()`, used by the daily missed-order check) saves several times, so it asks once per order (`OmnichannelPostSellLineResolver::askingTikTokOncePerOrder()`).

Do not bring back a scan, an Unduh or a click as a condition for the SELL. Regression: `OmnichannelSellAfterLeavingWarehouseTest`, `OmnichannelSellPostEligibilityRulesTest`, `MarketplaceShippedWithoutSellStockTest`, `OmnichannelErrorAndUnpaidTabTest`.

### No age limit on a SELL

ari's rule (2027-01-02): "if the order is not marked as completed, either returned, cancelled, or sold, then aria cron should still try to create the sell transaction". Until then an order older than 30 days (`marketplace.post_sell.max_age_days`) was never posted: it sat in the Error tab as "Lewat 30 hari" and needed a SELL typed in by hand.

- **The cron, the post button, Buat Transaksi Manual and the SELL that Returns → Verify posts first** take an order of any age. What decides: the parcel left the gudang (scan, **Sudah diserahkan kurir** or the marketplace says shipped, see the next section), a mapped gudang, linked SKUs, stock, no SELL yet, not closed with **Tandai selesai**, not cancelled before it left.
- An old order in the Error tab shows its real reason (**Stok kurang**, **SKU belum link**, ...). Fix it and the next cron tick posts the order; `MarketplaceOrderErrorSweep` has no age limit either.
- **Already sold orders stay untouched.** A SELL is found by invoice before anything posts (`MarketplaceSellPostGuard::resolveExistingSellInvoice`): the native number, every Shopee prefix, and for TikTok / Tokopedia `TT-{ref}` / `TP-{ref}` with **any** Jubelio store suffix (TikTok 587541035296589319 has `TT-…-18695` while the order expects `-32327`). A SELL typed in under an invoice that does not contain the order number in one of these shapes cannot be found, at any age: close such an order with **Tandai selesai**.
- **Date of a late SELL (`OmnichannelSellTransactionDate`).** The order's date, as before. When that date lies before the first day of last month, which is closed for entry (`BookClosingService`, the rule the transaction form applies to a SELL typed in by hand), the SELL is dated the day it is posted and its notes say `order YYYY-MM-DD, diposting terlambat`. The manual sale form opens with the same date.
- **What `post_sell.max_age_days` still does** (it is not a posting limit): the window of the dashboard numbers (`OmnichannelPostSellStatsScope::constrainRollingWindow`), the border after which a FLEXI order needs its own MOVE, how long an unscanned order the marketplace already shipped stays listed in Siap Proses, and the look-back of the text searches after a SKU link change.
- Not changed: the repair of an open order that holds no stock stops after 30 days. It never decided whether a SELL posts. (The rechecks of unpaid and of paid orders have no limit any more, see [Unpaid orders reserve stock](#unpaid-orders-reserve-stock).)
- Do not put an age limit back on the candidate list (`OmnichannelShippedOrderPoster::candidateQuery`), on `OmnichannelPostSellEligibility::rejectReason()` or on `OmnichannelPostSellStatsScope::orderInScope()`. Regression: `OmnichannelPostSellNoAgeLimitTest`.

### How an order row reads

ari (2027-01-02, with a screenshot of the Error tab where three orders filled the screen): "can you come up with easier to read ui?", then picked "one line per order, with a next-step button". Later that day: "all should have the same columns, except for error tab", and "add another button under the next step ... which basically skips everything, and mark the order done, but create a warning dialog making sure either: 1. order is cancelled 2. sell and/or return exists". A row of **Current orders** therefore says each thing once:

| Column | Shows |
|--------|-------|
| **Order** | Arrow, order number (link to the order page), channel and order date |
| **Status** | **One** label in the words of the tabs (Belum dibayar, Siap proses, Siap kirim, Dalam pengiriman, Selesai, Dibatalkan, Request batal), then "per dd/mm/yyyy" (when the marketplace was last heard, amber after 7 days for an open order). The raw marketplace status (`SHIPPED`, `IN_TRANSIT`) is behind the arrow. An order the marketplace already reports as shipped (`MarketplaceOrderShippedEvidence::statusIsShipped`) reads **Dalam pengiriman** or **Selesai**, scanned or not. A row that was stored as Siap Proses before 2027-01-02 reads the same, and the arrow then shows "Tahap di Aria". An order with an error carries its chip here, under the label. An order that waits for the scan says for how long, amber after a day ([Perlu Scan tab](#perlu-scan-tab)) |
| **Qty barang**, **Bayar pembeli** | Item count and what the buyer paid, a dash while the order detail is not stored yet |
| **AWB / Kurir**, **SELL**, **Shop**, **Gudang** | As before. A SELL that cannot post yet reads **Belum ada**; the reason is behind the arrow |
| **Langkah berikutnya** | **One** main button, chosen by `OmnichannelOrderRowNextStep::for()` from the row's error, and under it **Tandai selesai** where the order may be closed |

**Every tab has these columns, in this order** (Semua, Belum Dibayar, Siap Proses, Request Batal, Siap Kirim, Dalam Pengiriman, Selesai, Dibatalkan, a search). Do not add or drop a column for one tab or for what the rows of a page happen to contain. The one exception is the **Error** tab: there **Masalah** (the chip and two lines of its message) takes the place of the two number columns, and the numbers sit under the order number.

| Error | Main button | What it does |
|-------|-------------|--------------|
| Belum scan, Belum unduh AWB (only on a row stored before these reasons were retired) | **Sudah diserahkan kurir** | Asks once, then sends this one order through the toolbar's form (`bulk-clear-ready-to-ship`). Only when the order may be handed over (`courier_handoff_eligible`) |
| Gagal AWB | **Minta AWB lagi** | Sends this one order through the toolbar's Minta AWB form |
| SKU belum link, Stok kurang | **Link SKU**, **Cek stok** | Opens the row's Detail panel |
| Gudang belum dipetakan, Enrich gagal, Gagal post, Belum ada SELL | **Buka detail** | Opens the row's Detail panel |
| None of these apply | **Tandai selesai** | Only where the page offers it for the order (`$finishButtonRowIds`: an error, or an open order of more than 30 days) |

A buyer's cancel request keeps **Terima pembatalan** / **Tolak pembatalan** in this column. The main button never posts a SELL: **Sudah diserahkan kurir** moves the order to Siap Kirim and the cron posts from there, as before.

**Tandai selesai on a row** skips every step and closes the order; it never posts a SELL or RETURN. It is on every row in `$finishButtonRowIds`, as the main button when nothing else applies and otherwise as a small button under it. A click opens **one warning dialog** (no browser prompt) that shows the two things that make closing safe, each with what Aria knows about this order:

1. **Order sudah batal** (the stored status is a cancel, `OmnichannelMarkOrderFinishedService::isCancelled`).
2. **SELL dan/atau retur sudah ada** (the SELL column of the row says posted or linked; `posted_return_transaction_id` is set).

Below them the dialog says what the click will do (`OmnichannelOrderFinishWarning::state()`, texts in `texts()`):

| State | When | Dialog | Sent |
|-------|------|--------|------|
| `ok` | One of the two holds, or the server closes the order at once (`finishMode()` = `close`) | Green: safe to close. Button **Tandai selesai** | The order |
| `ask` | Neither holds and the parcel has not left (`finishMode()` = `check`, no SELL) | Amber: Aria asks the marketplace first; cancelled there: the order moves to Dibatalkan and its units return; still active: not closed. Button **Cek marketplace, lalu tutup** | The order |
| `without_sell` | Neither holds and the parcel left | Red: the sale will not be recorded; use **Sudah diserahkan kurir** instead. Button **Tetap tutup tanpa SELL** | The order with `without_sell=1` |
| `without_sell_cancelled` | Cancelled after the parcel left, no SELL or RETURN | Red: the sale will not be recorded; type it in with **Buat Transaksi Manual**. Button **Tetap tutup tanpa SELL** | The order with `without_sell=1` |

The dialog only words what `OmnichannelMarkOrderFinishedService` does (see [Error tab](#error-tab)): the server decides again, and a live order that has not shipped is still never closed. **Batal**, Escape and a click outside close the dialog without sending anything; the focus starts on **Batal**. The toolbar's **Tandai selesai** for a group keeps its own tick box and question.

The **arrow** opens a strip under the row with the full error message, why the SELL waits, the raw marketplace status, the three times (order, last update, first received) and the buttons **Detail lengkap** and **Ambil status terbaru**. The strip is printed with the page: opening it asks the server nothing. Only **Detail lengkap** (and the three main buttons that open it) loads the Detail panel.

Rules for a change here: every value comes from what the row already carries (`$row`, `$postSellRow`, `$pageOrderRows`), so the numbers in [What opening the orders page costs](#what-opening-the-orders-page-costs) stay; the row buttons reuse the toolbar's forms and server checks and add no route; a new error reason gets its button in `OmnichannelOrderRowNextStep`. Regression: `OmnichannelOrdersRowLayoutTest`.

### Perlu Scan tab

ari (2027-01-02): "i'm wondering if belum scan should have its own tab? instead of throwing it into the error tab, it will bloat the error number, usually belum scan only lasts a day. if it lasts more than 1 day, then user should investigate". ari then picked "Own tab, with a 1-day mark".

- **What it lists.** The pill **Perlu Scan** (`ops_bucket=need_awb_print`) lists the orders of **Siap Proses** that wait for the AWB scan: Shopee after Minta AWB (`PROCESSED`, `READY_TO_SHIP`, `RETRY_SHIP`) and TikTok / Tokopedia in `AWAITING_COLLECTION`, with `awb_scanned_at` empty. It is a view of that queue, not a stored `ops_bucket_code`: the same orders stay in Siap Proses and in its number. An order handed over with **Sudah diserahkan kurir**, one the marketplace reports as shipped and one closed by hand are not in it (`MarketplaceChannelOrderOpsBucket::waitingForScanTabPredicateSql()`; the **Filters** choice "Perlu scan AWB" uses the same rule).
- **Never an error.** Waiting for the scan writes no `error_status`, at any age. The Error number only counts orders with a real problem.
- **How long.** Such a row says how long it has waited, in every tab: "Perlu scan AWB · 5 jam", amber and bold after `MarketplaceChannelOrderOpsBucket::WAITING_FOR_SCAN_LATE_AFTER_HOURS` (24). The time counts from Minta AWB in Aria (`awb_document_requested_at`), else from the label (`awb_document_ready_at`, `awb_printed_at`), else, for a label made outside Aria, from the marketplace's last push (`last_event_at`). Minta AWB again starts it again. `waitingForScanSince()` (the row) and `waitingForScanSinceSql()` (the number and the sort) read the same columns in the same order: change both or neither.
- **Pill number.** All waiting orders. It turns amber when at least one has waited longer than a day, and the tab lists the longest wait first (`applyWaitingForScanSort`); Siap Proses keeps `last_event_at` desc.
- **What an amber row means.** `MarketplacePaidOrderRecheck` (in the 30-minute cancel cron) asks the marketplace about an order that sent no push for 24 hours, so an order that was cancelled or shipped while its push was lost leaves the tab by itself (cancelled before the parcel left: **Dibatalkan**, units back). A row that stays amber is still waiting at the marketplace too, so somebody has to look at the parcel. "per dd/mm/yyyy" under the status says when the marketplace was last heard; **Ambil status terbaru** asks again.

Regression: `OmnichannelOrdersWaitingForScanTabTest`.

### What opening the orders page costs

ari's rule (2027-01-01): "only load db for unprocessed rows, and then only run count on unprocessed and request batal, no async". Opening `GET /omnichannel/orders` therefore:

- reads **only the rows of the open tab** (Siap Proses by default, 50 per page) and counts only that tab (its **Total**) plus the **Siap Proses**, **Perlu Scan**, **Request Batal** and **Error** pills. Siap Proses and Request Batal use `mco_ops_last_ev_idx (ops_bucket_code, last_event_at)` on `marketplace_channel_orders`, **Error** (added back 2027-01-02) uses `mco_error_status_updated_idx (error_status, updated_at)`. **Perlu Scan** (ari's pick, 2027-01-02) is part of Siap Proses, so it is counted by the Siap Proses query while that reads its rows: no query is added, and the cost grows with the Siap Proses queue only (sandbox MariaDB, 113,000 orders, 600 in Siap Proses: that query took 0.24 ms before and 1.2 ms after). Do not add a number to another pill or a `SUM(CASE …)` over the whole table.
- makes **no request after the page opened** (no polling, no lazy labels). Unduh AWB and Detail fetch on click.
- makes **no marketplace call**. `OmnichannelOrderSellPostListState` passes `allowLiveMarketplaceApi: false` to `OmnichannelPostSellBlockEvaluator::primaryBlockReason()`; a TikTok order without stored lines shows what the last background check stored (`post_sell_kpi_eligible`, `post_sell_block_reason`). The cron and the posting code still ask TikTok.
- asks a **repeated question once**. Lookups that are the same for many rows (shop prefix, FLEXI shop, Jubelio store of a gudang, sale for an invoice) are wrapped in `App\Support\PageLookupMemo`, which only keeps answers inside the `MemoizeSchemaLookups` middleware of this route. Use it for a new per-row lookup, and resolve a service once before the row loop in Blade: `app(...)` inside the loop builds it again for every row.

The Detail panel is separate and not covered by this.

### What opening the Returns page costs

ari asked for the same concept on Returns (2027-01-02: "speed up the marketplace returns page to be like orders page, use the same concept"). Opening `GET /omnichannel/returns` therefore:

- reads **only the rows of the open tab** ("Menunggu verifikasi" by default) from the stored column **`marketplace_channel_orders.return_queue_status`** (`pending_verification`, `verified`, `posted`, `dismissed`; `NULL` = not on the page), with the index `mco_return_queue_last_ev_idx (return_queue_status, last_event_at)`. It no longer looks through every order, its webhook events and its shadow payload on each load.
- counts only **"Menunggu verifikasi"** and **"Terverifikasi"** (one grouped query, `OmnichannelMarketplaceReturnWorkflow::COUNTED_STATUSES`): the two tabs where a return waits for someone. "Sudah diposting", "Di-skip" and "Semua" show their number only while they are open (the list total), otherwise "Buka tab untuk jumlah". Do not add a number to another card. A search by invoice or order ref shows no total for the open tab, because the result is not the tab.
- makes **no request after the page opened**. The route `GET /omnichannel/returns/stats` and the setting `marketplace.post_return.index_skip_tab_stats` are gone.
- makes **no marketplace call**. The partial-return and manual-sale buttons read stored lines only (`allowLiveMarketplaceApi: false` on `OmnichannelReturnPartialPrefillService::rejectReason()` and `OmnichannelChannelOrderManualSellPrefillService::offerState()`). When a TikTok / Tokopedia order has no stored lines, "Buat SELL manual" is still offered and the click asks TikTok.
- asks a **repeated question once** (`App\Support\PageLookupMemo`, opened by the `MemoizeSchemaLookups` middleware on this route): the order's lines, the item behind a listing, the sale and the return of an invoice. The returns that exist for the page's sales are read with **one** query (`MarketplaceReturnPostGuard::returnRowsForSellInvoices()`, with a date lower bound so older yearly partitions of `transactions` are skipped) instead of one scan of `transactions` per row, and `jubelioorders` is read once.

**Who keeps `return_queue_status` right.** The definition of "Menunggu verifikasi" did not change and still lives in one place, `OmnichannelMarketplaceReturnWorkflow::pendingVerificationSignalQuery()` (return status, a cancelled order with something to bring back, a return after delivery). `OmnichannelReturnQueueStatus` asks that question for **one** order and stores the answer:

| When | Where |
|------|-------|
| the order is saved | `MarketplaceChannelOrderObserver::saved()` |
| a row the definition looks at is written or removed: webhook event, shadow payload, return notice (`marketplace_order_returns`), stock reservation | `MarketplaceReturnEvidenceObserver` |
| the order's sale flags are written without a save (a SELL typed in by hand or deleted, the post-sell flag refresh) | `MarketplaceChannelOrderPostSellFlags::refreshHasSellInvoiceForExpectedInvoice()`, `OmnichannelPostSellOrderFlagsRefresher::refreshOrder()` |
| every run of `omnichannel:enrich-channel-orders` (5 min): all orders stored as waiting plus the orders with a push in the last 3 days | `OmnichannelReturnQueueStatus::sweepRecent()` — the safety net for bulk updates and pruned webhook events |
| by hand, all orders | `php artisan omnichannel:refresh-return-queue` (prints the number per tab) |
| the migration that adds the column | fills it for every existing order |

It writes that one column with a plain `UPDATE`: no stock, no reservation, no transaction, and it never throws into the save that triggered it. **If you add a signal to the definition that reads another table, add that table to `MarketplaceReturnEvidenceObserver`, and if you write one of the order columns it reads with a query-builder `update()`, call `OmnichannelReturnQueueStatus::refreshOrder()` after it**, or the order waits for the 5-minute sweep (or never shows, when it had no push in the last 3 days). Until the column is migrated the page uses the slow definition, as before.

Measured on a test database with invented data (110,000 orders, 550,000 transactions; production was not measured): the default tab went from about 42 s and 5,770 queries to about 0.25 s and 260 queries for 20 rows; the separate count request (24 s) is gone.

### Current orders: three-layer data flow (Shopee + TikTok)

| Layer | When | Marketplace API? | Writes |
|-------|------|------------------|--------|
| **1. Push ingest** | Webhook HTTP (`/shopee/push`, TikTok inbox job) | **No** inline detail fetch on the HTTP thread | `marketplace_webhook_events`, stub `marketplace_channel_orders`, Shopee `marketplace_order_shadows` stub; webhook-only warehouse keys from push payload (`item_list` pickup) — **no** sole-shop / shop-map gudang fallback. New / incomplete `order_ref` rows dispatch **`EnrichMarketplaceChannelOrderJob`** immediately (`OmnichannelChannelOrderEnrichDispatch::dispatchIfIncomplete` from `MarketplaceWebhookRecorder::upsertChannelOrder`; `ShouldBeUnique` per `channel:order_ref`, sync-driver recursion safe). Eligible lines may reserve `on_order` on ingest (multi-item orders keep unlinked lines in `marketplace_on_order_pending_lines` + `error_status=unlinked_item`). **Shopee Flexi** never uses `on_order`. |
| **2. Cron enrich** | `omnichannel:enrich-channel-orders` (Cron Manager, default **on**, every 5 min, `--limit=60`) | **Yes** — catch-up for rows still incomplete after push-time job | Same API paths as manual refresh: Shopee `ShopeeOrderShadowRecorder::recordFromPush` → `get_order_detail`; TikTok `TikTokShopOpenApiService::getOrderDetail` via `MarketplaceChannelOrderDetailEnricher`. Cron **skips** push-complete rows (`MarketplaceChannelOrderDataCompleteness::incompleteOrdersQuery`). Serial inline API — raise `--limit` only when rate limits allow; `--dispatch` + queue workers for parallel drain |
| **3. UI** | `GET /omnichannel/orders?view=orders` | **No** on list paint | Read DB only |
| **3b. Ambil data** | `POST /omnichannel/orders/refresh-data` | **Yes**, **incomplete rows on current page only** (optional checkbox **Semua baris halaman** = force all page ids) | Same as cron enrich for selected ids |

Production registers the **Cron enrich** task in Cron Manager via migration `2026_12_04_160000_register_omnichannel_enrich_channel_orders_scheduled_task.php` (not seeder-only).

**Data complete** (`MarketplaceChannelOrderDataCompleteness::isDataComplete`): mapped `aria_warehouse_id`, successful detail enrich (`detail_enriched_at`), `shipping_agent` when column exists, TikTok `commerce_platform` when column exists, and at least one persisted line (shadow / webhook / reservation). Incomplete rows are cron candidates and included in the Ambil data form `ids[]`.

**No fallback warehouse (Shopee):** `aria_warehouse_id` is set **only** when pickup/`product_location_id` (or persisted platform keys from a detail write) resolves through **`marketplace_warehouse_syncs` / matrix** — not from sole-shop `shopee_syncs`, not from `shopRefToWarehouseMap`, and not from “first mapped row wins”. Opening the orders list never fills a missing gudang; cron enrich (step 2) and **Ambil data** do.

**Gudang pindah (Shopee ingest):** When authoritative pickup ingest changes `platform_location_id` and/or `aria_warehouse_id`, Aria appends to `marketplace_channel_orders.warehouse_relocation_log` (facts: timestamp, prev/new Aria gudang + platform location). Optional **temporary** trimmed `before_json` / `after_json` proof slices come from the ingest payload only (size-capped; no extra API call) — order detail shows a readable timeline for `omnichannel-orders`; raw JSON blocks are superadmin-only. Planned **removal or external export** once ops no longer need inline JSON; maintainer cleanup: `php artisan omnichannel:purge-warehouse-relocation-json` (dry-run default, `--execute` strips proof keys only).

**Freeze fulfilment gudang (Shopee, always on):** After the **first** authoritative `product_location_id` ingest maps a non-zero `aria_warehouse_id`, Aria sets `fulfilment_warehouse_frozen_at` and **stops** following later Shopee fulfilment moves (webhook, enrich, page refresh, post-sell warehouse refresher). Same hub-stickiness idea as Jubelio inbound — not AWB `pickup.address_id` (that layer is unchanged). Existing rows with `aria_warehouse_id > 0` are frozen on migration deploy so prod does not relocate in-flight orders. AWB-after-print enrich lock (`awb_*` timestamps) still applies for logistics-only updates.

**Do not break the lock (PRs #1534, #1538, #1546, #1561):** #1534 stops Minta AWB (`get_order_detail`) from overwriting the fulfilment gudang; #1538 locks the gudang during AWB enrich; #1546 aligns `ship_order` pickup with the fulfilment gudang (after #1539 was reverted); #1561 adds `fulfilment_warehouse_frozen_at`. Rules for any later change: (1) only `MarketplaceChannelOrderWarehousePersist` writes `aria_warehouse_id` / `fulfilment_warehouse_frozen_at`; (2) an order moves gudang A → B only **before** the freeze (pickup realign, `MarketplaceShopeePickupOnOrderRealign`) — once frozen, a payload naming another gudang is ignored; (3) the on_order reservation follows the order's gudang, never the reverse: both `applyLines` reserve in the order's `aria_warehouse_id` whenever it is mapped (`reserveWarehouseId`), whatever gudang the payload names; when a reserve call (webhook, enrich, backfill) names a gudang other than the order's `aria_warehouse_id`, `MarketplaceOnOrderReservationWarehouseMove` neither moves nor adds a reservation, so with "reserve moves quantity" on no `quantity` moves either; (4) the sale posts from the order's gudang and releases the reservation there. Covered by `MarketplaceChannelOrderWarehousePersistTest` (freeze + AWB flow), `ShopeeShippingDocumentServiceTest`, `ShopeeShipOrderPickupAddressResolverTest` and `MarketplaceOnOrderMovesQtyWarehouseChangeTest` (frozen order with the switch on and off: AWB enrich and webhooks naming gudang B change nothing in A or B). Every stock path uses the order's gudang: reserve and partial cancel (`applyLines`), sale and Returns Verify (`aria_warehouse_id`; FLEXI export sells from the staging gudang and does not reserve), backfill (`aria_warehouse_id`); cancel, convert and revert act on each reservation row in the gudang where it sits, which `omnichannel:on-order-qty-check` verifies (`reservation_not_in_order_warehouse`).

**Current orders list load:** Summary from `marketplace_channel_orders` only on first paint — no per-row Shopee/TikTok API.

**Unified storage flag:** `MARKETPLACE_WEBHOOK_UNIFIED_STORAGE` (`config/marketplace.php`) — dual-write **on** when unset (config default `true`); set `false` in env only to roll back. The UI reads unified tables whenever rows exist (backfill or flag on).

**Compare vs Orders:** **Orders** reads `marketplace_channel_orders` (all channels, webhook-derived state). **Compare** remains the Shopee shadow/Jubelio line-compare dashboard on `marketplace_order_shadows` — not folded into Orders so lazy API enrich on shadow detail stays isolated.

### Orders lazy detail

- **Events view:** list from `marketplace_webhook_events` only — no marketplace API on first paint; inline payload expand is read-only JSON.
- **Orders view:** summary from `marketplace_channel_orders` (no Shopee/TikTok/Jubelio API on first paint); optional **Ambil data** for incomplete rows on the visible page (or all page rows when forced).
- Expand row or `GET /omnichannel/orders/{channel}/{order_ref}` (HTML fragment or `?format=json`) loads webhook events, stored shadow snippet (Shopee), ingress timeline, and Jubelio invoice links from DB. **TikTok:** on expand, a read-only **Get Order Detail** (`TikTokShopOpenApiService`) resolves `shop_cipher` from `tiktok_shop_syncs` for the latest webhook `shop_ref` (fallback `TIKTOK_SHOP_SHOP_CIPHER`), returns `line_summary` (SKU × qty), a compact `channel_order` snippet (status, platform, payment/total when present), `api_detail_loaded` / `api_error` on credential or HTTP failure (webhooks still shown). Persist `commerce_platform` when the API returns it — no `warehouse_item` or transaction writes. **Events view** keeps raw payload only; TikTok events with `order_ref` show a hint to open **Current orders** for line detail.

### AWB print → Jubelio queue (Shopee, OMN-66)

After a successful **Cetak AWB (Shopee)** (`POST /omnichannel/orders/shipping-documents`), Aria upserts a **`jubelioorders` SELL** row per printed order (`SP-{ordersn}`, `source = 4` shopee push placeholder) when the row does not already exist — same invoice key as resi scan / optional push pre-create. **No SELL transaction** is posted.

When Jubelio cron posts that sell (`submit_type = 2`), `TransactionService` deducts physical stock and **releases matching `warehouse_item.on_order`** when the queue row used **`shopee-push-on-order:{ordersn}`** (new ingress while `MARKETPLACE_ON_ORDER_ENABLED=true`) or when **`marketplace_on_order_reservations`** exist for the order ref (including legacy **`shopee-push:{ordersn}`** placeholders that never reserved at queue create time).

### Bulk AWB print (Shopee + TikTok / Tokopedia)

**Current orders** only (`view=orders`): checkbox selection, **two-step AWB** — (1) **Minta AWB** → `POST /omnichannel/orders/shipping-documents/request` prepares labels at the marketplace and sets `awb_document_ready_at`; (2) **Unduh AWB** → `POST /omnichannel/orders/shipping-documents` downloads PDF only for rows with `awb_document_ready_at` and records `awb_printed_at` on success. List badges: **AWB ready**, **Menunggu label** (requested, not ready), or printed user. When `marketplace_channel_orders.tracking_number` exists, the list **AWB** column also shows the courier **resi** (monospace). **AWB filter:** dropdown **AWB** on the orders list (`awb_state` query param): `ready` (siap unduh), `pending` (menunggu label), `none` (belum minta; without orders that are completed, cancelled, closed by hand or already have a SELL), `printed` (sudah cetak); preserved on ops bucket cards with other filters. **Resi search:** text input **`tracking`** query param — partial match on normalized tracking (case, spaces, dashes); skips the date window like `order_ref`; preserved on ops bucket cards. Permission: `omnichannel-orders` / `Omnichannel::userCanOrders`. **One print per order per channel** unless the user has **`omnichannel-orders-awb-reprint`** (`Omnichannel::userCanReprintAwb` — superadmin bypass). Already-printed rows are not selectable on the list without reprint permission.

- **Bulk Minta AWB:** `prepareShippingDocumentsForShop` runs **synchronously** in the HTTP POST (Shopee/TikTok logistics poll up to `SHOPEE_AWB_DOCUMENT_POLL_SECONDS` / TikTok equivalent **per batch**, ≤50 orders per API chunk, **per shop** sequentially). Very large multi-shop selections can hit **gateway timeout (504)** — minta in smaller batches. Aria sets `awb_document_*` only **after** prepare succeeds for that shop batch (504 mid-request does not leave **Menunggu label**). **Minta / Unduh failures** persist `error_status = awb_failed` + `error_message` on `marketplace_channel_orders` (`MarketplaceChannelOrderAwbErrorState`) so rows surface under the **Error** workflow pill; cleared when **`awb_document_ready_at`**, successful **Unduh AWB** (`awb_printed_at`), or prepare succeeds for that order ref. Stale **Menunggu** + resi: Shopee → `php artisan omnichannel:heal-shopee-awb-stale` (READY probe); TikTok → `php artisan omnichannel:heal-tiktok-awb-stale` (`--order-ref` loads the row regardless of AWB state, default `get_order_detail` + `order_status` persist). **AWB heal** only sets `awb_document_ready_at`; **ops tabs** (Siap kirim vs Dalam pengiriman) need stored `order_status` / `ops_bucket_code` — if AWB is already ready but the row stuck on Siap kirim with stale `AWAITING_COLLECTION`, run `php artisan omnichannel:sync-channel-order-status --channel=tiktok --order-ref={id}` (or `heal-tiktok-awb-stale --order-ref={id}` without `--no-enrich`). Order detail enrich also heals both channels.
- **Shopee:** **Minta AWB** runs the full logistics flow (poll, arrange, create, then **prefetch PDF** into `omnichannel-awb/` + `awb_stored_path`, downloaded and stored **one order at a time** on every channel, never one batch PDF under several orders). If a label is ready at the marketplace but could not be stored, Minta shows an error naming those orders. **Unduh AWB** does **not** call marketplace download APIs: it loads each selected row’s **offline stored PDF** (`OmnichannelAwbPdfStorage`) in checkbox order, merges pages with **`OmnichannelAwbPdfMerger`** (channel-agnostic — works for Shopee, TikTok, Tokopedia in one selection; also reads PDF 1.5+ files with compressed cross-reference streams, which the free FPDI parser rejects), returns **one PDF** for a single row or a **ZIP containing one multi-page PDF** for 2+ rows. Missing storage or no Minta yet → flash error naming **only** those `order_ref`s (“gunakan Minta AWB”), nothing is downloaded or marked printed, and only those rows get `awb_failed`. Files stored before that rule may still be one batch PDF under several orders; Unduh adds that file **once**; a single-page file shared by several orders is rejected by name. **Minta** writes `awb_document_ready_at` **only after** prepare succeeds and prefetches storage; failures clear orphan **Menunggu** rows. Stale **Menunggu** with resi: `php artisan omnichannel:heal-shopee-awb-stale` probes **`get_shipping_document_result`**. **Siap kirim:** **Sudah diserahkan kurir** sets `ready_to_ship_cleared_at` so the row leaves `ready_to_ship` until the SHIPPED webhook.
- **TikTok Shop + Tokopedia (same API / `shop_cipher`):** **Siap kirim:** **Sudah diserahkan kurir** sets `ready_to_ship_cleared_at` / `ready_to_ship_cleared_by` so the row leaves the `ready_to_ship` tab while `order_status` may still be `AWAITING_COLLECTION` until the in-transit webhook. Eligibility matches the **Siap kirim** list tab (stored `ops_bucket_code`) when platform status advanced before `ops_bucket_code` refresh. Open API **Fulfillment** — `GET /order/{version}/orders` for `package_id`(s), **`POST /fulfillment/{version}/packages/{package_id}/ship`**, then **`GET /fulfillment/{version}/packages/{package_id}/shipping_documents`** with **`document_size=A6`**, **`document_format=PDF`**. Types tried via `TIKTOK_SHOP_SHIPPING_DOCUMENT_TYPE_CANDIDATES` (default **`SHIPPING_LABEL_AND_PACKING_SLIP`**, then **`SHIPPING_LABEL`**) — matches Seller Center **Cetak dokumen** with **Label pengiriman (A6)** + **Daftar pengemasan (A6)** / **Cetak dalam 1 lembar**. Other API values: `PACKING_SLIP` (packing list only), `SHIPPING_LABEL_PICTURE` (PNG). **TikTok label is never replaced:** the stored AWB is always TikTok's own PDF, because only that document carries the courier barcode and sort code. Aria returns `SHIPPING_LABEL_AND_PACKING_SLIP` untouched. For a label-only document it reads the page text (`TikTokAwbPdfInspector`) and, only when the **Product Name \| SKU \| Seller SKU \| Qty** table is missing, appends a **DAFTAR BARANG** A6 page after the label (`MarketplaceAwbPickListPdfAppender`); `TIKTOK_SHOP_AWB_APPEND_PICK_LIST=true` appends that page always. When TikTok has no `doc_url` yet, **Minta AWB** waits (`TIKTOK_SHOP_AWB_PREPARE_POLL_SECONDS`) and then fails for that order with a message that names it, so staff click Minta AWB again; nothing is stored. The one exception is an **instant / same-day courier** (GoSend Instant, GrabExpress Instant, any courier whose name says instant or same day, or a `GK-` booking code), which never publishes a label: there Aria draws its own handover sheet without a barcode (`TikTokIntegratedAwbPdfBuilder`). No `.env` setting turns this rule off (`TIKTOK_SHOP_AWB_FALLBACK_INTEGRATED_LABEL` was removed). `php artisan omnichannel:restore-tiktok-awb-labels` lists stored AWBs that are still Aria's sheet for a regular courier; `--execute` downloads TikTok's label again (or removes the sheet when TikTok has none). After print, channel order summary may promote to **`AWAITING_COLLECTION`**; Jubelio queue upsert uses **`TT-` / `TP-`** invoice keys. **OAuth scope:** `seller.fulfillment.basic`. **shop_cipher** from `tiktok_shop_syncs` / `TIKTOK_SHOP_SHOP_CIPHER`.
- **Unduh response:** one selected order → direct PDF; two or more (any mix of channels/shops) → ZIP with **one** merged PDF inside, pages in the order the rows were ticked. Only when a label cannot be read at all (e.g. encrypted) it is added to the same ZIP as `terpisah-{order_ref}.pdf`, with a warning naming the order. If `setasign/fpdi` / `setasign/fpdf` are missing on the server (deploy without `composer install`), every label is delivered that way and the warning says to run `composer install`.
- **Label layout (SPX / thermal):** **`THERMAL_AIR_WAYBILL`** PDFs use **minimal** `ShopeeAwbPdfPortraitNormalizer` (rotate true landscape A6 only — no wide-crop). **`NORMAL_AIR_WAYBILL`** still applies full normalize (rotate wide landscape / crop left strip) for legacy wide canvases.
- **Config (Shopee):** `SHOPEE_SHIPPING_DOCUMENT_TYPE` (fallback only; prefer API parameter); `SHOPEE_AWB_TRACKING_WAIT_SECONDS` (default `120`); `SHOPEE_AWB_DOCUMENT_POLL_SECONDS` (default `90`, Minta poll); `SHOPEE_AWB_DOWNLOAD_POLL_SECONDS` (default `20`, Unduh-only short poll) on `config('services.shopee_admin.*')`.
- **Config (TikTok):** `TIKTOK_SHOP_PRODUCT_API_VERSION` (default `202502`); `TIKTOK_SHOP_INVENTORY_API_VERSION` (default `202309`, listing qty push); `TIKTOK_SHOP_FULFILLMENT_API_VERSION` (default `202309`); `TIKTOK_SHOP_SHIPPING_DOCUMENT_TYPE` / `TIKTOK_SHOP_SHIPPING_DOCUMENT_TYPE_CANDIDATES` (default `SHIPPING_LABEL_AND_PACKING_SLIP,SHIPPING_LABEL`); `TIKTOK_SHOP_SHIPPING_DOCUMENT_SIZE` (`A6`); `TIKTOK_SHOP_SHIPPING_DOCUMENT_FORMAT` (`PDF`); `TIKTOK_SHOP_SHIP_HANDOVER_METHOD` (`PICKUP`); `TIKTOK_SHOP_AWB_DOCUMENT_POLL_SECONDS` (default `60`, Minta); `TIKTOK_SHOP_AWB_DOWNLOAD_POLL_SECONDS` (default `20`, Unduh); `TIKTOK_SHOP_AWB_SENDER_NAME` (instant-courier sheet only); `TIKTOK_SHOP_AWB_APPEND_PICK_LIST` (default `false`) on `config('tiktok_shop.*')`.
- **Code:** `ShopeeShippingDocumentService`, `TikTokShopShippingDocumentService`, `OmnichannelBulkAwbPdfDownloader`, `OmnichannelAwbPdfMerger`, `OmnichannelAwbPdfStorage`, `ShopeeAwbPdfPortraitNormalizer`, `MarketplaceChannelOrderAwbDocumentState`, `OmnichannelOrdersController@requestShippingDocuments` / `@downloadShippingDocuments`.
- **DB (guarded migration):** `marketplace_channel_orders.awb_document_requested_at`, `awb_document_ready_at` (nullable); `awb_printed_at` only on successful **Unduh AWB**.
- **AWB printer audit:** On successful print, append a row to **`marketplace_channel_order_awb_prints`** (full history, `is_reprint` when not the first print for that order) and update **`marketplace_channel_orders.awb_printed_by` / `awb_printed_at`** (last printer). New/touched `jubelioorders` rows get `user_id` when still unscanned (same idea as resi scan).
- **Production:** after deploy, run `php artisan tinker --execute="app(\App\Services\PermissionGenerator::class)->generateForModule('Omnichannel');"` (or `generateAll`) and assign **`omnichannel-orders-awb-reprint`** on aria3 to roles that may cetak ulang AWB.

**TikTok shop access token (live driver):** Same pattern as Shopee — Aria stores seller OAuth in `settings` slug **`tiktok_shop_oauth`** (`TikTokShopOAuthService`), refreshes via TikTok `token/refresh`, and serves read-only tokens to Grok at **`GET /api/readonly/tiktok/oauth`** (`doc/grok-readonly-api.md`). Authorize in UI: **`GET /tiktok-shop/authorize`** (Omnichannel → Settings → Connections). Callback: **`/tiktok-shop/oauth/callback`** (`TIKTOK_SHOP_REDIRECT_URL` must match Partner Center). **`shop_cipher`** disimpan per toko di `marketplace_warehouse_syncs` (`channel=tiktok`) dan legacy `tiktok_shop_syncs`, dengan env fallback `TIKTOK_SHOP_SHOP_CIPHER`. `TIKTOK_SHOP_ACCESS_TOKEN` is emergency-only fallback. Grok needs `export-readonly` + `api.readonly.tiktok.oauth`.

**Marketplace gudang matrix (`/marketplace-warehouse-sync`):** Tab **Shopee** \| **TikTok / Tokopedia** — satu baris per gudang platform di `marketplace_warehouse_syncs`. Install migration **backfill** dari `shopee_syncs` (legacy table tetap). Resolver: `MarketplaceWarehouseSyncResolver` + omnichannel **gudang** column; fallback `shopee_syncs` / `tiktok_shop_syncs`. Jubelio `jubeliosyncs` tidak berubah. Lihat `doc/tiktok-shop-webhook.md`.

**TikTok / Tokopedia SKU link (items):** `items.tiktok_shop_product_id` + `items.tiktok_shop_sku_id`; per-item tab **TikTok Shop** beside Jubelio/Shopee (`items.tiktok-shop`, search, link routes). Permission `tiktok-shop-item-link` or `tiktok-shop-view`; OAuth scope `seller.product.basic` for `POST /product/…/products/search`. If link save fails with missing column, run install migration `2026_11_24_200000_install_tiktok_shop_item_link_columns_on_items` (see `doc/tiktok-shop-webhook.md` → Item SKU link).

| Aria env | Purpose |
|----------|---------|
| `TIKTOK_SHOP_APP_KEY` / `TIKTOK_SHOP_APP_SECRET` | Partner app (signing + token exchange) |
| `TIKTOK_SHOP_SERVICE_ID` | Seller authorization link |
| `TIKTOK_SHOP_REDIRECT_URL` | OAuth callback on aria3 |
| `TIKTOK_SHOP_ACCESS_TOKEN` | Static fallback only |

**Manual seed (no browser):** maintainer may `updateOrCreate` `settings` slug `tiktok_shop_oauth` with `access_token`, `refresh_token`, and `expires_at` (or `access_token_expire_in` unix); order detail and Grok readonly API pick it up. Re-authorize in UI when refresh expires.

**TikTok ingest-time enrich (Tokopedia label):** When `TIKTOK_SHOP_ENRICH_COMMERCE_PLATFORM=true` (default), each TikTok Shop webhook with `order_id` dispatches `EnrichMarketplaceTikTokCommercePlatformJob` after unified storage writes — so Orders / Events lists can show **Tokopedia** without opening detail first. On `TIKTOK_SHOP_DRIVER=live`, requires resolvable `access_token` (OAuth settings or env); mock driver works without a token. Backfill existing rows: `php artisan marketplace:enrich-tiktok-commerce-platform` (`--order=`, `--limit=`, `--since=`).

**TikTok ingest without `tts_notification_id`:** unified recorder and legacy inbox use idempotency `tiktok:body:` + SHA-256 prefix of the raw JSON body (warning logged).

### Settings tabs

- **Warehouse mapping** — read-only preview of `jubeliosyncs` / `shopeesyncs` with links to full Jubelio/Shopee map pages (`jubelio-sync`, `shopee-stock-sync`). **Tokopedia (via Jubelio)** highlights matching `jubeliosyncs` rows and optional maintainer notes (`tokopedia_store_id`, `tokopedia_notes` in `omnichannel_settings`).
- **Low stock (Shopee)** — persisted `omnichannel_settings.shopee_low_stock_threshold` (v1: threshold + explanation only; no outbound stock push).
- **Connections** — read-only OAuth/status cards + reconnect links to existing authorize routes.

**aria3 maintenance (`omnichannel_settings` missing but `2026_11_22` already migrated):** `php artisan migrate --path=database/migrations/2026_11_23_120000_install_omnichannel_settings_table.php --force` — guarded CREATE only; FLEXI staging / low-stock / Tokopedia values are saved from Settings **Simpan**, not separate migrations or env.

Permissions: `omnichannel-view`, `omnichannel-orders`, `omnichannel-orders-awb-reprint`, `omnichannel-settings`, `omnichannel-settings-edit`, `omnichannel-listing-push`, `omnichannel-tools` via `App\Models\Omnichannel` + `PermissionGenerator`. Listing push from transaction show: `doc/transaction-marketplace-listing-sync.md`.

### Tools — on order selisih (ops UI) + maintainer forms

**Route:** `GET /omnichannel/tools` (`Omnichannel::userCanTools`).

Daily ops with **`omnichannel-tools`** see **Selisih on order**: filter gudang/SKU, tabel drift, **Perbaiki** per baris atau bulk (`POST …/fix-on-order-drift`). No backfill, bulk APPLY/FORCE, ledger SYNC, or diagnostics dump in the default UI.

**Superadmin only** (collapsed **Opsi lanjutan** on the same page): backfill reservasi, preview/apply reconcile, ledger sync, diagnostics — same POST routes as before. Maintainers without superadmin can use CLI: `php artisan omnichannel:reconcile-on-order`, `omnichannel:sync-on-order-from-ledger`, `--backfill-reservations`.

| Action | Route | UI |
|--------|-------|-----|
| Preview drift / filter | `POST /omnichannel/tools/preview-drift` | Ops |
| Fix selected drift rows | `POST /omnichannel/tools/fix-on-order-drift` | Ops |
| Backfill reservations | `POST /omnichannel/tools/backfill-reservations` | Superadmin advanced |
| Apply reconcile | `POST /omnichannel/tools/apply-reconcile` | Superadmin advanced |
| Ledger sync | `POST /omnichannel/tools/sync-on-order-from-ledger` | Superadmin advanced |

When the ledger is empty for open orders, run backfill first (superadmin UI or artisan). After deploy: `generateForModule('Omnichannel')` and assign **`omnichannel-tools`** to ops roles that may fix selisih.

**Panduan ops (PDF):** `GET /omnichannel/tools/panduan.pdf` (`omnichannel.tools.panduan-pdf`) — `doc/panduan-omnichannel-tools-id.md` / `resources/views/omnichannel/pdf/tools-panduan.blade.php`; tautan unduh di halaman Tools.

**Shopee logistics API (maintainer):** **Omnichannel → Tools → Shopee logistics API** (`GET /omnichannel/tools/shopee-logistics-api`, permission `omnichannel-tools`). Calls read-only Shopee logistics v2 presets (`get_shipping_parameter`, `get_tracking_number`, shipping-document parameter/result/create/download) with raw JSON (plus one-click binary download for PDF AWB). Successful **`get_shipping_parameter`** from Minta AWB, order-detail maintainer reload, or Tools also persists a trimmed JSON snapshot on **`marketplace_channel_orders.shopee_shipping_parameter_snapshot`** (per package when split) so superadmin can audit `pickup.address_id` after Shopee stops returning it. Optional `shop_id`; otherwise resolved from shadow/channel order. For **unsplit** orders leave `package_number` blank — only send it per split package.

**Listing qty push (maintainer):** **Omnichannel → Listing qty push** (`/omnichannel/listing-qty-push`). Search any **linked** SKU + mapped gudang; **Set qty**, **Tambah (+N)**, or **Kurangi (−N)**. Requires `omnichannel-listing-push` (or `omnichannel-settings`). Listing-only API — never `warehouse_item`; audit on **Settings → Listing sync**.

**Legacy route:** `/omnichannel` (Shopee Jubelio compare index)

**Read-only guarantee (phase 1):** Shopee push **immediately upserts** a minimal `marketplace_order_shadows` row on HTTP (order status push code 3). **Full** Shopee `get_order_detail` + Jubelio line compare runs **on demand** when ops open order detail `/omnichannel/shopee/{ordersn}` (or Current orders detail) or post **Ambil data terbaru** — not on every push. This path never creates `transactions`, changes `warehouse_item`, or calls `ProcessJubelioOrder`.

Disable shadow entirely: `SHOPEE_PUSH_SHADOW_ENABLED=false` (push callback still returns 200).

### Optional Jubelio queue pre-create (`SHOPEE_PRECREATE_JUBELIO_QUEUE`)

When **`SHOPEE_PRECREATE_JUBELIO_QUEUE=true`** (default **false**), push code **3** with Shopee status in the **awaiting shipment** bucket (`READY_TO_SHIP`, `PROCESSED`, `RETRY_SHIP` by default; override with `SHOPEE_PRECREATE_TRIGGER_STATUSES`) upserts a **`jubelioorders` SELL placeholder**:

| Field | Value |
|-------|--------|
| `invoice` | `SP-{ordersn}` (same as Jubelio / resi scan) |
| `jubelio_order_id` | `shopee-push-on-order:{ordersn}` when `MARKETPLACE_ON_ORDER_ENABLED=true`, else `shopee-push:{ordersn}` until Jubelio webhook |
| `source` | `4` (Shopee push) |
| `order_status` | `READY TO SHIP` (cron hold — not eligible to post until webhook sets SHIPPED/COMPLETED) |
| `warehouse_id` / store/loc | Best effort from `shopee_syncs` + `jubeliosyncs`; may stay 0 until webhook |

Console test pushes and verify-only statuses are skipped. Jubelio **webhook** promotes a placeholder row (updates `jubelio_order_id` + shipped status) instead of inserting a duplicate. Poll/get-orders and `JubelioSellInvoiceGuard` treat the invoice as already queued. **Still no SELL transaction on push alone.**

When the push payload includes `item_list` pickup and warehouse mapping resolves (via **`ShopeeSyncWarehouseResolver`** / `product_location_id` only — no sole-shop fallback), Shopee push code **3** increments **`warehouse_item.on_order`** — **not** physical `quantity`. This path is independent of **`SHOPEE_PRECREATE_JUBELIO_QUEUE`**; idempotency uses `marketplace_on_order_reservations` (same pattern as TikTok). SELL posting via `InventoryService::deduct` releases matching on_order as stock deducts.

#### Dedupe with mobile AWB / resi scan

| Path | Route / code |
|------|----------------|
| Mobile API | `POST /api/mobile/v1/jubelio/resi-scan` → `MobileJubelioResiScanController@store` |
| Service | `JubelioResiScanService::queueInvoices` (AWB → Jubelio tracking lookup → invoice `SP-{…}`) |

All paths key on the same **`SP-{ordersn}`** invoice string (Shopee marketplace config in `jubelio_resi_scan.php`; Lazada/TikTok may append store suffix).

| Order of events | Behavior |
|-----------------|----------|
| Pre-create first, AWB scan later | Scan **does not insert**; existing row appears in API `updated[]` (`READY TO SHIP`, `user_id`, warehouse/sync, promotes placeholder `jubelio_order_id` when Jubelio resolves AWB). |
| AWB scan without queue row | **Shopee:** no insert (pre-create/webhook first). **TikTok/Tokopedia:** may insert `READY TO SHIP` after Jubelio AWB resolves (`insert_queue_row_on_scan`). |
| Jubelio webhook SHIPPED/COMPLETED | Promotes placeholder — no duplicate insert. |
| Posted sell `transactions` | Scan **skips** (invoice already in ledger). |

Response includes `created`, `updated`, and `skipped` arrays.

#### Native omnichannel AWB scan (mobile)

| Path | Route / code |
|------|----------------|
| Options | `GET /api/mobile/v1/omnichannel/awb-scan/options` |
| Scan | `POST /api/mobile/v1/omnichannel/awb-scan` → `OmnichannelAwbScanService` |

Updates **`marketplace_channel_orders.awb_scanned_at`** (and optional `tracking_number` lookup). **Shopee** requires **Minta AWB** (`awb_document_requested_at` or `awb_document_ready_at`) before scan — **not** `awb_printed_at` (labels may be printed outside Aria). **ready_to_ship** ops bucket also requires scan when the column exists. Staff scan the **courier tracking (resi)** on the label, not marketplace order IDs — for **Shopee and TikTok/Tokopedia**, native scan is **tracking-first**: it matches **`order_ref`**, **`SP-/TT-/TP-{id}`**, or **tracking** using normalized compare (case, spaces, dashes, optional leading zeros on numeric resi). **Minta AWB** persists tracking on `marketplace_channel_orders.tracking_number` (Shopee via `get_tracking_number`; TikTok via order detail + package shipping document). If the row still has no tracking, scan may call marketplace APIs for recent Minta-done / AWB-printed / awaiting-collection orders in that gudang (bounded: Shopee then TikTok). **TikTok/Tokopedia** treat scan as audit-only (no Shopee-style AWB gate). Replaces Jubelio resi scan for native **SP-/TT-/TP-** invoices only — legacy Jubelio queue rows still use `jubelio/resi-scan`.

**Stock:** Pre-create, resi scan queue, and push callback **do not** change `warehouse_item.quantity`. Physical deduct remains `ProcessJubelioOrder` after SHIPPED.

### Aria on-order qty (`warehouse_item.on_order`)

| Layer | Behaviour |
|-------|------------|
| Schema | `warehouse_item.on_order` decimal, default `0` — migrate `2026_11_22_150000_add_on_order_to_warehouse_item.php` |
| Reserve (Shopee + TikTok) | `MARKETPLACE_ON_ORDER_ENABLED` (default **true**) — reserve from the moment the marketplace holds the units for a buyer (`MarketplaceOnOrderReserveEligibility`): an order that **waits for payment** (`UNPAID` on Shopee / TikTok Shop / Tokopedia, TikTok `ON_HOLD`; see [Unpaid orders reserve stock](#unpaid-orders-reserve-stock)) and an order ops must pack/print the AWB for (`MarketplaceChannelOrderOpsBucket` Siap proses / Perlu cetak AWB). SKU match: Shopee ids then `code`/`legacy_code`; no Jubelio |
| Release (sell) | Physical deduct path in `InventoryService` (native + Jubelio SELL post) — paired with reservation ledger consume |
| Release (cancel) | Terminal cancel on `marketplace_channel_orders` (Shopee `CANCELLED`/`CANCELED`, TikTok `CANCEL`/`CANCELLED`; not `IN_CANCEL`) **pre–courier handoff** decrements `on_order` and removes `marketplace_on_order_reservations` for that order ref (`MarketplaceOnOrderCancelRelease`, idempotent). **Skip release** when the native SELL is already posted (see [Cancelled before pickup](#cancelled-before-pickup)) or when the parcel left (`parcelLeft()`: **Sudah diserahkan kurir**, or the marketplace ever reported it shipped) and the SELL is still missing — `on_order` stays until SELL posts (SELL deduct consumes on_order). An AWB scan alone does not count as left. Shopee FLEXI export never reserves `on_order`; domestic rules only. |
| UI | Gudang **Items**, global **/items** & **/assetlancar** index, item show warehouse grid, and warehouse stock export show **Aria on order** when `warehouse_item.on_order` exists (distinct from Jubelio on order) |

#### Reserve moves quantity (permanent)

**Always on.** The former switch (Omnichannel → Settings → Fulfillment → "Order masuk mengurangi qty gudang", setting key `on_order_moves_qty`) was removed after the production switchover on 2026-12-31; a stored `'0'` or a missing value is ignored, and `omnichannel:on-order-qty-revert` no longer exists — there is no way back to the old rule. A new reservation also takes its units out of `warehouse_item.quantity` (qty 10, order of 2 → qty 8, on_order 2). `MarketplaceOnOrderQtyMover` is the only writer; it runs from the `MarketplaceOnOrderReservation` model events and records each row's moved units in `marketplace_on_order_reservations.qty_moved` (migration `2026_12_31_120000_add_qty_moved_to_marketplace_on_order_reservations.php`).

| Event | quantity | on_order | Notes |
|-------|----------|----------|-------|
| Order of 2 arrives (qty 10), **paid or still unpaid** | 8 | 2 | `qty_moved = 2` |
| Unpaid order is paid | 8 | 2 | Nothing new: the reservation it made on arrival stays |
| Payment expires (marketplace cancels the unpaid order) | 10 | 0 | Same release as any cancel before pickup |
| 1 of 2 cancelled before handoff | 9 | 1 | Item list shows a lower qty for a SKU still present (`MarketplaceOnOrderPartialCancelReducer`) |
| Whole order cancelled before pickup, also after an AWB scan | 10 | 0 | `MarketplaceOnOrderCancelRelease` deletes the row → units given back |
| Same, but the scan already led to a SELL | 10 | 0 | `MarketplaceCancelBeforePickup` posts a RETURN for that SELL |
| Marketplace says shipped / **completed**, SELL not posted | 8 | 2 | Reservation kept (`MarketplaceOnOrderCompletedRelease` only deletes rows once a SELL exists). The parcel is gone, so nothing returns to quantity until Returns → Verify. The cron posts the SELL at its next tick, scanned or not |
| SELL posts | 8 | 0 | Reservation released first, then normal deduct — never deducted twice. Same for the cron, the order page button, and a SELL typed in by hand with the order's invoice number |
| Cancelled after **Sudah diserahkan kurir**, SELL not posted | 8 | 2 | Reservation kept. The post-shipped cron posts its SELL at its next tick (workflow tab stays Dibatalkan); **Buat Transaksi Manual** on the order works too. **Returns → Verify** answers "posting SELL dulu" until the SELL exists |
| Cancelled after the marketplace reported it shipped, no scan / handoff in Aria | 8 | 2 | Reservation kept too (`MarketplaceOrderShippedEvidence`: status before the cancel, or a stored webhook event — kept 90 days). The cron posts its SELL as well (ari, 2027-01-02), then Verify |
| Return verified | 10 | 0 | RETURN transaction as before |
| Shelf has 1, order of 2 | 0 | 2 | `qty_moved = 1` (short); quantity never goes negative. Order list shows error **Stok kurang** (`error_status = stock_shortage`, message `Stok kurang: SKU (pesan 2, tersedia 1)`); it clears on the next refresh of the order after stock arrives. SELL needs the missing unit on the shelf |
| Unknown SKU line | — | — | Waits in `marketplace_on_order_pending_lines`; reserves (and moves) when the SKU is linked |

- Rows created before the rule existed keep `qty_moved = 0` until converted; their SELL still posts correctly (nothing to give back, quantity deducted once). `omnichannel:on-order-qty-check` reports them as `not_converted`.
- Stock checks before SELL (`validateWarehouseStock` in native poster, KPI block evaluator, Jubelio poster) count `quantity + this order's qty_moved`.
- Listing sellable = `quantity − (on_order − Σ qty_moved) − buffer`.
- Partial cancel detection only acts when the marketplace item list shows a **lower quantity** for a SKU. TikTok keeps a cancelled unit in `line_items` with cancel markers instead (per third-party schema docs; the official pages could not be read when this was written), and Shopee's item-level cancel fields are unconfirmed — in those cases the full quantity stays reserved, the SELL posts the full quantity, and the cancelled unit comes back through Returns (existing partial-return flow).
- `on_order` keeps counting units that an inactive row (order posted / cancelled / completed) already took out of quantity, until that row is released — so `quantity + on_order` never loses them.

#### On_order history (history only)

ari (2027-01-02): "i find it very difficult to trust the data", and on the hybrid idea ("treat on_order as if it's a wh"): "the benefit of hybrid is to have the history" and "i want user to be able to see the history, maybe from item detail page". This is **step 1 of 2 and the only step that is built**: the history is written and shown, and `quantity` and `on_order` are written exactly as before. Step 2 (write `on_order` together with `quantity` as one running total, instead of recalculating it) needs ari's yes after the history and the reservations have matched for about a week. Do not start it from this section.

- **Table `marketplace_on_order_moves`** (migration `2027_01_02_230000_install_marketplace_on_order_moves_table.php`, new table only): one line each time `MarketplaceOnOrderQtyMover` takes units out of `warehouse_item.quantity` (`units` > 0) or gives them back (`units` < 0). Append-only: no code edits or deletes a line. A reservation row is deleted when its order is sold or cancelled, so the line carries the order (`channel`, `order_ref`), the stock row (`warehouse_id`, `item_id`), `reservation_id`, `reason`, the SELL (`transaction_id`, on a `sold` line) and the user (`user_id`; empty for a push or the cron).
- **The numbers on a line were read under the mover's own locks**, in the same database transaction as the move: `quantity_before` / `quantity_after` = `warehouse_item.quantity` of that stock row; `held_before` / `held_after` = the units **this order line** holds out of quantity (its `qty_moved`).
- **`warehouse_item.on_order` is not on a line, on purpose.** It is still recalculated from the reservations after each change (`MarketplaceOnOrderLedgerSync`) and also counts units an order wants but the shelf could not give (short stock), so a "before / after" of it would not be true at the moment the line is written. What all orders hold in one gudang (Σ `qty_moved`) is derived when the history is shown.
- **Nothing reads the history to decide stock.** A line that cannot be written is logged and the move itself still goes through; only a deadlock or a lost connection goes on to the caller, because the database has undone the whole transaction then. Writing a line is one INSERT: no lock on another table and no locking read, so it adds no new way for two processes to wait on each other.
- **Reasons** (`MarketplaceOnOrderMove::REASON_*`): `reserved` (order arrived), `topped_up` (an existing reservation took more), `sold`, `cancelled`, `partial_cancel`, `finished` (leftover of an order that was already sold or finished), `warehouse_changed` (give-back in the old gudang and take in the new one), `link_changed`, `correction` (maintainer command), `released` (given back, nothing more specific), `opening`. The caller names the reason with `MarketplaceOnOrderMoveHistory::within($reason, fn () => ...)`; wrap a new place that deletes or lowers a reservation the same way, otherwise its line only says `reserved` / `topped_up` / `released`.
- **A `sold` line shows quantity going up** (8 → 10): the order gives its units back and the SELL deducts them in the same posting, so quantity ends where it was. The SELL itself is an ordinary transaction.
- **Opening lines:** `php artisan omnichannel:on-order-history-start` lists the reservations that hold units but have no line yet (they took their units before the history existed); `--execute` writes one `opening` line for each (`held` 0 → its `qty_moved`, quantity unchanged). It changes no stock, reads each reservation again under the mover's locks, and a second run writes nothing. An order that is sold or cancelled between the deploy and this command simply has a first line that starts above 0; that is accepted.
- **Check:** `omnichannel:on-order-qty-check` also compares the history with the reservations, per reservation and for lines of the last 14 days: a line starts where the line before it ended (`history_gap`), its `units` are the difference of its own before and after (`history_line_units`), the last line ends at the reservation's `qty_moved` now, or at 0 when the reservation is gone (`history_differs_from_reservation`), and every reservation that holds units has a line (`history_no_line`, fixed by the start command). A finding means that something other than the mover changed what an order holds, or that a line was not written.
- **Item detail page:** the card **On-order history** (under Warehouse Availability, for items that have a marketplace link or any line) lists the lines newest first, 20 per page (`history_page`): time, gudang, order (a link for users with `omnichannel-orders`), what happened, units, and **Held by orders** before → after for all orders in that gudang, with this order's own numbers underneath. "Held by orders" is walked back from the reservations as they are now (`MarketplaceOnOrderMoveHistory::pageForItem()`).
- **The card reads in held units, not in warehouse qty** (ari, 2027-01-03: "it's going to be confusing IF the item is either moved between warehouses, and sold/returned/bought by other non-marketplace customers. the qty is guaranteed to make users confused"). Only the lines of this history change the held units, so each line starts where the line before it ended. Warehouse qty also changes through purchases, returns, moves and sales to other customers, which have no line here, so its numbers do not follow on. The column **Warehouse qty at that moment** is therefore hidden until the user ticks **Show warehouse qty**, and the card says that everything else is in the Transaction tab. Do not show qty by default again, and do not present it as a running balance: this history cannot be one.
- Regression test: `MarketplaceOnOrderMoveHistoryTest`.

#### Unpaid orders reserve stock

ari's rule (2027-01-01, after seeing that Jubelio lists the unpaid orders Shopee Seller Centre shows under Belum Bayar): "we need to reserve those unpaid orders". An order that waits for payment reserves like a paid one, so the unit a buyer is paying for cannot be sold a second time in another shop, and the number Aria sends to the shops already counts it.

- **Which orders:** `order_status` `UNPAID` (Shopee, TikTok Shop, Tokopedia) and TikTok `ON_HOLD` (paid, inside the window in which the buyer may still cancel freely) — `MarketplaceOnOrderReserveEligibility::waitsForPayment()`. They stay in the **Belum Dibayar** tab; no AWB, no handoff, no SELL. Where staff see them: the **Belum Dibayar** tab, the coloured **Belum dibayar** chip on the row, and **On-order items → Belum Dibayar** for the stock they hold. Shopee FLEXI export shops reserve nothing, as before.
- **When:** at the first order detail read. The real Shopee / TikTok status push carries no item list, so the reservation is made by the detail enrich that follows the push (`applyOnOrderAfterEnrich`). Before this rule an order that was read while still unpaid held nothing **even after it was paid**: the paid push has no items and a complete order is not read again, so it reserved only the next time its detail was read (opening or refreshing the row, **Ambil data terbaru**).
- **Paid:** the status moves on, the reservation is already there (`applyLines` never adds a second row).
- **Payment expired / cancelled:** the terminal cancel frees the reservation (`MarketplaceOnOrderCancelRelease`), units return to `quantity`, and the other shops get the new number.
- **Other shops:** with cross-channel listing sync on, the reserve and the release both push the new sellable number to the other mapped shops, not to the shop the order came from.
- **Short stock / unknown SKU:** same as any order — **Stok kurang** or **SKU belum link** in the Error tab, also while the order is still unpaid; both leave when the order expires.
- **Orders that were already unpaid when this was deployed** hold nothing until their next detail read. `php artisan omnichannel:reconcile-on-order --backfill-reservations` counts them together with every other open order that holds nothing (dry run); with `--execute` it reserves them.
- **Safety net (`MarketplaceUnpaidOrderRecheck`):** nobody works on an unpaid order, so a missed "payment expired" push would keep its units reserved for good. The cron `app:reconcile-omnichannel-buyer-cancel` (every 30 minutes) therefore also reads again, from the marketplace, orders that still wait for payment and have had no push for `marketplace.on_order.unpaid_recheck_after_hours` (default 24), at any age: cancelled → units back and the order moves to Dibatalkan; paid → the status moves on and the order detail is loaded again (reserving if it held nothing); still unpaid → left alone and not asked about again for 2 hours. Orders without news for more than 30 days come after the recent ones and are asked about once a day; until 2027-01-02 they were never asked about, so three TikTok Shop orders from November stayed unpaid and kept their units. `--skip-unpaid` leaves this step out. The command prints one line per order it checked.
- **Not confirmed from the official documentation** (the pages could not be opened when this was written): that Shopee and TikTok take an unpaid order's units out of the shop's own stock number at checkout. The rule is safe either way, because Aria only ever sends an absolute number and never the origin shop's on a reserve.

#### A lost push: what repairs the order afterwards

A push is answered with 200 first and handled once, in the same web request, with no queue and no second try. ari picked these three safety nets on 2027-01-01 (fixes 1, 2 and 5 of the report "Cancelled orders and unsaved orders"). None adds a scheduled task or a migration.

- **Paid order that went quiet (`MarketplacePaidOrderRecheck`).** A paid order that waits to ship hears about a cancel or a pickup only through a push. The cron `app:reconcile-omnichannel-buyer-cancel` (every 30 minutes) reads again, from the marketplace, orders in Shopee `READY_TO_SHIP` / `PROCESSED` / `RETRY_SHIP` or TikTok `AWAITING_SHIPMENT` / `AWAITING_COLLECTION` that have had no push for `marketplace.on_order.paid_recheck_after_hours` (default 24), at any age, oldest first, at most `--limit` per run. Orders without news for more than 30 days come after the recent ones and are asked about once a day (until 2027-01-02 they were never asked about). Cancelled: units back, order to Dibatalkan (the same steps as a cancel push, so [Cancelled before pickup](#cancelled-before-pickup) applies). Shipped, completed or a cancel request: the status moves on and the order detail is loaded again; the reservation stays. Still waiting: nothing changes and the order is not asked about again for 6 hours. A marketplace status that still means "waiting" never replaces Aria's own (after an AWB Aria shows `READY_TO_SHIP` / `AWAITING_COLLECTION` while the marketplace may still say `PROCESSED` / `AWAITING_SHIPMENT`). `--skip-paid` leaves this step out. The same step as the unpaid recheck above, for the statuses after payment.
- **Open order that holds no stock (`OmnichannelOnOrderMissingReservationRepair`).** When the reserve step fails after the order detail was read, the order counts as complete and the enrich job never returns to it. Every `omnichannel:enrich-channel-orders` run (5 minutes) therefore also takes open orders (unpaid or waiting to ship, with a gudang, no AWB, no SELL, not FLEXI, 10 minutes to 30 days old) that hold **neither a reservation nor an open "SKU belum link" record**, newest first, at most `--repair-limit` (20) per run, and reserves them from the stored item list: the same per-order code as `omnichannel:reconcile-on-order --backfill-reservations --execute`, plus the push of the new number to the other shops. An order without a stored item list is read again from the marketplace (**Ambil data terbaru**), which reserves in the same step. An order that still holds nothing is tried again after 6 hours. `--skip-repair` leaves this step out. The command prints one line per order it handled.
- **Why an order holds nothing, in the Error tab.** An order whose marketplace location is not mapped shows **Gudang belum dipetakan** as soon as its detail was read (before, it was saved without gudang and without any flag). An unlinked Shopee listing without variants now gets a "SKU belum link" record like any other unlinked line (before, a record needed a model id, so the order looked clean until the SELL failed after the scan); linking the SKU by product id reserves the waiting orders.
- **Cancel with no linked SKU.** A cancel before the parcel left frees every reservation and closes the order's "SKU belum link" records. It now closes them as well when the order had no reservation at all (`MarketplaceOnOrderCancelRelease`).
- **A push lost before Aria stored anything for a new order** is not found by the steps above. The daily task `marketplace:reconcile-missed-orders` compares Aria with the marketplace's own order list and brings in what is missing: Shopee (every mapped shop and FLEXI shop) and TikTok Shop with Tokopedia (ari, 2027-01-02). A missing order comes in like a pushed one, so it reserves once; an order that already left reserves nothing and the cron posts its SELL (it is in the Error tab only for a real block, such as short stock); a cancelled one is not brought in. Off until the Cron Manager task `marketplace:reconcile-missed-orders` is **active**. Details: `doc/omnichannel-missed-push-reconcile.md`.

#### Cancelled before pickup

ari's rule (2026-12-31): when the marketplace cancels an order that never left, its units go back by themselves. Ops scan the AWB while packing, so a scan does not prove that the courier has the parcel; TikTok cancelled 588043222046246805 44 minutes after its SELL was posted, with the parcel still on the shelf.

- **Left the gudang** (`MarketplaceOnOrderCancelRelease::parcelLeft()`): somebody clicked **Sudah diserahkan kurir**, or the marketplace ever reported it shipped (`MarketplaceOrderShippedEvidence`: Shopee `SHIPPED` / `TO_CONFIRM_RECEIVE` / `TO_RETURN` / `COMPLETED`, TikTok `PARTIALLY_SHIPPING` / `IN_TRANSIT` / `DELIVERED` / `COMPLETED`). Nothing changes for these: **Returns → Verify** once the parcel is back.
- **Never left, no SELL yet:** the reservation is freed and the cron posts no SELL.
- **Never left, SELL posted:** the SELL stays and a RETURN undoes it (`RT-` invoice, dated today, same gudang, items, prices, adjustment, percentage discount, PPN and total, all read from the SELL itself; note "Otomatis: dibatalkan sebelum dijemput kurir."). It does not depend on `OMNICHANNEL_POST_RETURNS`. An existing RETURN, also one typed in by hand, or a dismissed return stops it. If posting fails, the order stays open on the Returns page and a warning is logged.
- **Aria cannot tell whether it left (Jan 2027): no automatic RETURN.** "Never reported shipped" can also mean that Aria missed it: pushes get lost, and orders from before the omnichannel have an empty status. So `MarketplaceCancelBeforePickup::afterCancel()` posts only when (1) Aria knew a status of the order other than the cancel, and (2) the marketplace, asked at that moment (`MarketplaceRemoteOrderReader`), has no pickup time for it: Shopee `pickup_done_time`, TikTok / Tokopedia `collection_time` / `delivery_time`. Otherwise, also when the marketplace does not answer, nothing is posted: the order waits on the **Returns** page for a person, and the reason is in the log. This holds for every way a cancel comes in: push, **Ambil status terbaru**, **Ambil data terbaru**, **Tandai selesai**, the 30-minute cron and the commands.
- **A pickup time that the marketplace gives is kept** as a webhook event `courier_pickup_time` (status `SHIPPED` / `IN_TRANSIT`, dated at the pickup), so from then on the order counts as left everywhere. When Aria finds the cancel by asking (button, cron, command), this is checked before the reservation is freed too. A cancel **push** for an order without a SELL frees the reservation without asking.
- **Known risk:** a courier who took the parcel but has not scanned it yet. Quantity is then too high until the parcel is back; Aria refuses a second RETURN for it.
- **Scan on a cancelled order** is refused on Aria Mobile: "Pesanan sudah DIBATALKAN. Jangan dikirim, kembalikan barang ke rak."
- **Orders cancelled before this rule was deployed:** `omnichannel:return-cancelled-before-pickup` lists them (last 90 days, as long as pushes are kept) and changes nothing; `--execute` gives the units back (it asks the marketplace for a pickup time first), `--order=` limits it. Check the shelf first: if a stock count already corrected the quantity, leave that order out.
- FLEXI orders keep their own rule, where a scan does count as left (see `ShopeeFlexiStagingMoveBack`).

**Install that still has old-rule reservations** (deployed before the rule, or the old switch was off): after deploy + `php artisan migrate`, run once — every step is per row under the stock row lock, staff can keep working:

1. `php artisan omnichannel:on-order-qty-convert` (dry run — lists what would be taken, short stock, and leftover rows of posted / cancelled orders).
2. `php artisan omnichannel:on-order-qty-convert --execute [--clean-stale]`. Takes `qty − qty_moved` per row (never below zero), so a second run changes nothing. Writes a before/after CSV per run to `storage/app/omnichannel/on-order-qty/`.
3. `php artisan omnichannel:reconcile-on-order --execute --force`, then `php artisan omnichannel:on-order-qty-check` (read-only, exit code 1 on problems): `0 ≤ qty_moved ≤ qty` per row, no unconverted or leftover rows, reservation in its order's gudang, `on_order` = ledger, `Σ qty_moved ≤ on_order`, no negative quantity. It checks rules that hold at any moment — not totals against an earlier snapshot — so sales and cancels during the conversion do not cause false alarms.

Production was converted on 2026-12-31 (253 reservations, 260 units, check clean).

**Units wrongly put back (2026-12-31 only):** until the fix, an order that completed (or was cancelled after shipping) without a SELL lost its reservation and its units went back to quantity. `omnichannel:on-order-qty-reclaim` lists those orders and changes nothing; `--execute` reserves them again in the order's own gudang, so the later SELL takes the units once. Only orders with proof that their units had been taken are corrected: they are in a conversion CSV, or their first ready-to-pack push came after the rule started (`--since`, default: read from this server). Running it twice changes nothing. Cancelled orders are listed but only corrected when named with `--order=`: Aria knows that the marketplace called them shipped, not that the parcel is really gone. Orders without stored item lines (TikTok) take their SKU and qty from the conversion CSV. `-v` also lists orders without proof.

**Shopee push HTTP path:** `POST /shopee/push` verifies signature, returns **200** immediately, then `PersistShopeePushInboxJob` (queue worker required) runs shadow stub, optional inbox/unified storage, warehouse snapshot on channel orders, status ingest, and on_order. Disable on_order: `MARKETPLACE_ON_ORDER_ENABLED=false`.

**On-order cross-channel listing sync (OMN-95):** **Off by default** — enabled only when `omnichannel_settings.on_order_cross_channel_listing_sync` is `'1'` (**Omnichannel → Settings → Fulfillment**). When enabled, a new `marketplace_on_order_reservations` row on **domestic Shopee Indonesia** or **TikTok Shop** triggers `OmnichannelOnOrderCrossChannelListingSync::pushAfterReserve` — sellable listing push to other mapped shops on the same Aria gudang for **all linked SKUs** (never the originating shop, which deducts its own sale; an order from domestic Shopee never pushes to the other domestic Shopee entries — they are the **same shop with several mapped gudang**, each with its own `quantity` / `on_order`, not a shared pool). Hooks also run after **late SKU link** reserve (`OmnichannelOnOrderPendingLineService`, `OmnichannelOnOrderReserveAfterItemLinkService`) and after **`on_order` release** on terminal cancel or link removal (`MarketplaceOnOrderCancelRelease`, `OmnichannelPostSellOrderFlagsRefresher` reconcile) so peer listings restore sellable qty. **Shopee FLEXI export** never reserves `on_order`; `ShopeeFlexiOnOrderListingSync` uses the same DB master switch (no env fallback). The push **sets** each target listing to Aria's sellable for the **order's own (locked) gudang** — `quantity − low-stock buffer` (qty 10, order of 1, buffer 2 → 9 in Aria, 7 sent) — it never subtracts the order qty from the shop's number, and only listings mapped to that gudang are touched (`reserveWarehouseId`; a webhook naming another gudang changes nothing there). A **partial cancel** that lowers a reservation pushes too. **Returns → Verify does not push** (manual buttons only, PR #1497; confirmed again 2026-12-31). Listing API failures never block reserve/release; each push is recorded in `marketplace_listing_stock_pushes`, and `omnichannel:retry-listing-pushes` (scheduled task, every 5 minutes, no-op while the switch is off; `--dry-run` to list) retries a target whose **latest** push failed — with Aria's sellable **at retry time**, at most 3 retries per shop listing in 24h (waits 5 / 15 / 60 minutes), trigger `on_order_cross_channel_retry`. Multi-link writer loop (OMN-300) is separate.

**On-order reservations UI (read-only):** `GET /omnichannel/on-order-items` lists active ledger rows (`marketplace_on_order_reservations` where `qty > 0`) with SKU/name, reserved qty, order ref, channel (incl. Tokopedia via `commerce_platform`), denormalized `shop_ref` / gudang / order status from `marketplace_channel_orders` when present. Filters: order ref, SKU/name, channel, gudang, and **Pembayaran** (`payment=unpaid`): only rows whose order is still `UNPAID`, the same orders as the **Belum Dibayar** tab. The pills **Semua** / **Belum Dibayar** above the stat cards set the same filter and show the number of reservation rows each lists (they follow the other filters); the stat cards then give the units and orders. An unpaid row carries a **Belum dibayar** chip next to its status. Does not edit stock or run reconcile — use **Tools** or `omnichannel:reconcile-on-order` for alignment.

**Maintainer — on_order reconcile (TEMPORARY, manual):** `php artisan omnichannel:reconcile-on-order` aligns `warehouse_item.on_order` with **`marketplace_on_order_reservations` only** — it cannot invent on_order from omnichannel orders when the ledger is empty (pilot months with `MARKETPLACE_ON_ORDER_ENABLED=false`). Command prints **diagnostics** (ledger Σ, item-list scope `forAvailableStock`, open orders without reservation rows). **Backfill ledger first:** `--backfill-reservations [--fetch-order-lines] --execute` creates missing reservation rows from unpaid/awaiting-shipment channel orders (stored shadow/webhook lines), then run reconcile `--execute`. Writes `on_order` only, never `quantity`. `--force` for decreases. Remove after cutover.

**Maintainer — on_order vs Jubelio (read-only, cron off):** `php artisan omnichannel:audit-on-order-vs-jubelio` scans linked SKUs on mapped gudang (`jubeliosyncs`, same scope as `app:jubelio-stock-check`). Flags Aria `warehouse_item.on_order` ≠ `SUM(marketplace_on_order_reservations)`, stale reservation rows for already-posted channel orders, and — with `--jubelio-api` when `JUBELIO_ACTIVE=true` — Aria on_order vs Jubelio hub `on_order` per location. Options: `--warehouse-id=`, `--limit=`, `--json`, `--print-sql`. **`--recent-posts=500`** (or bare `--recent-posts`) limits the audit to SKUs touched by the last N **native** marketplace SELL posts (`native_marketplace_posted` + `submit_type` marketplace on `posted_transaction_id`): per `(warehouse_id, item_id)` it prints `on_order`, Σ reservasi, stale qty still on those order refs, and **Δ** (`on_order − Σ reservasi`); non-zero Δ or stale after post = problem. UI grid on item gudang still shows Aria vs Jubelio on_order side by side (`ItemJubelioStockService`).

**Maintainer — stuck eligible KPI rows:** `php artisan omnichannel:diagnose-eligible-post-sell` loads every `post_sell_kpi_eligible=true` order and runs the same gates as `omnichannel:post-shipped-orders` / `OmnichannelShippedOrderPoster::postOrder` without posting (including stock). Output is a per-order **reason** plus a summary count by reason (e.g. disabled master switch, missing lines, Jubelio queue block, stok tidak cukup). Options: `--channel=`, `--limit=`, `--json`.

**Native post-sell `eligible` status (cron + Current orders SELL column):** A row may show **`eligible`** / `post_sell_kpi_eligible=true` **only** when (a) ops clicked **Sudah diserahkan kurir** (`ready_to_ship_cleared_at` set — bypasses stale pre-ship `order_status`), (b) the marketplace reports **post-pickup** status (`SHIPPED` / `IN_TRANSIT` / `DELIVERED` / `COMPLETED` family, `MarketplaceOrderShippedEvidence::statusIsShipped`), or (c) the AWB was scanned on Aria Mobile (`awb_scanned_at`, any channel, Unduh in Aria not needed). Any one is enough (`MarketplaceChannelOrderWorkflowResolver::orderLeftWarehouseForSellPosting()`; ari, 2027-01-02). **Minta AWB**, **Unduh AWB**, `awb_printed_at`, `awb_document_*`, instant driver booking, and pre-ship statuses (`READY_TO_SHIP`, `PROCESSED`, `AWAITING_COLLECTION`, …) **must not** make an order `eligible`. Detail **Buat Transaksi Manual** may still post Shopee instant pre-ship after AWB print via an explicit override flag on `postOrder` — cron and KPI flags do **not** use that override. If a premature shipped webhook arrives before AWB: ops may still **Minta/Unduh AWB** when not printed; **Ambil data terbaru** refreshes stored status from live API; **Sudah diserahkan kurir** remains available for manual eligibility. Canonical tests: `tests/Feature/OmnichannelSellPostEligibilityRulesTest.php`; principle store: `principles/omnichannel-sell-post-eligibility.md`.

**Manual native SELL (detail page):** On TikTok/Tokopedia unified order detail (`/omnichannel/tiktok/{orderRef}` etc.), **Buat Transaksi Manual** posts one shipped order through `OmnichannelShippedOrderPoster::postOrder(..., dryRun: false, allowInstantPreShipManualOverride: true)` for Shopee instant pre-ship edge cases — otherwise the same gates as `omnichannel:post-shipped-orders --order-ref=`. Permission: `omnichannel-orders` (`Omnichannel::userCanOrders`). Shown when `canOfferManualPost` passes (mapped gudang, no duplicate sell block); blocked reason shown from diagnose / optional `post_sell_block_reason` column when present.

**Marketplace item links (Phase A):** Table `item_marketplace_links` holds **N** Shopee/TikTok external pairs per Aria `items.id` (backfilled from legacy `items.shopee_*` / `tiktok_*` columns). Native post, on_order reservation/backfill, and pending-line resolve use `ItemMarketplaceLinkResolver` — **link row first**, then legacy columns. Manual/applier link still writes legacy columns for compat and upserts the matching link row. Stock/listing push still uses a single pair on `items` until Phase C fan-out.

**Marketplace item link collision:** Manual link (`ShopeeItemLinkApplier`, `TikTokShopItemLinkApplier`) and Shopee auto-link reject persisting a Shopee `(shopee_item_id, shopee_model_id)` or TikTok `(tiktok_shop_product_id, tiktok_shop_sku_id)` pair already on another `items` row **or** another link row (same-item refresh allowed). Implemented in `MarketplaceItemLinkCollisionGuard` + unique index `iml_ext_pair_uq`. TikTok auto-link uses the applier.

**Stock & post panel (order detail):** When native post is relevant (shipped bucket + mapped gudang, native post enabled), unified channel order detail includes **Stock & post** — per resolved post line: physical `warehouse_item.quantity`, Aria `on_order`, `SUM(marketplace_on_order_reservations)` for this order ref, listing sellable hint (fisik − on_order − Shopee low-stock buffer), and qty needed. Documents that **native post stock gate uses physical qty only** (see `doc/omnichannel-native-sell-post.md` § Stock check). When a line shows **ledger drift** (`OmnichannelOnOrderReconcileService` for gudang+SKU) or **stale reservations** (native posted but rows still on this `order_ref`), ops with `omnichannel-orders` get **Reconcile SKU** (`POST …/reconcile-on-order-line`, same apply path as Tools; decreases need typed `FORCE`) and optional **Hapus reservasi usang** (`OmnichannelOnOrderStaleReservationRelease` — rows only; reconcile SKU after if `on_order` column still wrong). Link **Tools (SKU)** when the user has `omnichannel-tools`. Bulk backfill / multi-SKU drift → **Omnichannel → Tools** or `omnichannel:reconcile-on-order`. Physical shortages link to **Cek stok** / transaksi sell — no `quantity` edit. Superadmin-only emergency: `POST …/adjust-on-order` (bypasses ledger), not in UI. **`OmnichannelOrderPostFixActions`** turns `post_sell_block_reason` and per-line `match_error` into primary/secondary buttons (Item links dengan `warehouse_id` + `q`, edit SKU, transaksi reconcile, shadow refresh, prefetch CLI hint).

### Warehouse mapping audit (v1)

| Channel → Aria gudang | Authoritative table | Notes |
|----------------------|---------------------|--------|
| Jubelio (all marketplaces) | `jubeliosyncs` (`jubelio_store_id` + `jubelio_location_id` → `warehouse_id` + `customer_id`) | Inbound SELL/RETURN posting, resi scan store pick |
| Shopee shop | `shopee_syncs.shop_id` → `warehouse_id` | Push pre-create warehouse, stock sync UI (`shopee-stock-sync`) |
| Shopee ↔ Jubelio | Same physical `warehouse_id` on both sync rows | Pre-create fills Jubelio store/loc from first `jubeliosyncs` on that gudang |
| TikTok Shop / Tokopedia (Partner) | `tiktok_shop_syncs.shop_ref` → gudang Aria | Webhook `shop_id` as `shop_ref`; optional `shop_cipher` for Open API; Kelola di **Omnichannel → Settings → Warehouse** or `/tiktok-shop-sync` |
| Tokopedia (TikTok Partner) | `omnichannel_settings.tokopedia_store_id` + highlighted `jubeliosyncs` | Settings tab notes; same Jubelio posting path |

Do not duplicate Jubelio’s store/location map inside Shopee-only tables — link shops to the **same** Aria warehouse already wired for Jubelio cron.

### Shopee FLEXI / Malaysia (no Jubelio webhook)

Jubelio may not enqueue **export / FLEXI Malaysia** orders. Aria can ingest them **directly from Shopee Open Platform**:

1. **Authorize** via **Main account** (not Direct Shop login — Shopee rejects Direct-only OAuth). Omnichannel → Settings → Connections → Shopee Admin; pilih Main + Direct (MY). Callback menyimpan `shop_id_list` di settings dan menampilkan semua Shop ID di tab Connections (tidak perlu menyalin URL redirect).
2. **FLEXI shops** (`/shopee-flexi`): konfigurasi **`shop_id` + invoice prefix** (SPMY / SPSG / …) dan flag poll shadow. Satu **gudang staging** shared untuk semua shop FLEXI: **hanya** di **Omnichannel → Settings → Warehouse** (`OmnichannelSettingStore::KEY_FLEXI_STAGING_WAREHOUSE_ID` pada tabel generik `omnichannel_settings` — tidak ada migrasi khusus FLEXI; key ditulis lewat UI save). UI FLEXI menampilkan nama gudang + peringatan bila belum diset / bukan tipe warehouse.
3. **FLEXI orders** (unified **Current orders** + `/shopee-flexi/orders` maintainer UI): alur operasi bertahap (parity with Shopee Indonesia ops tabs; stock is **physical `warehouse_item.quantity` only** — FLEXI **never** writes `on_order` / `marketplace_on_order_reservations`):
   1. **Order arrival / enrich** — row stays in **Siap proses** like domestic Shopee. `ShopeePushWebhookOnOrderApplicator` **skips** FLEXI export `shop_id` (no on_order reserve on webhook code 3 or detail enrich). Pickup `aria_warehouse_id` resolution matches domestic Shopee (no auto staging MOVE).
   2. **Auto MOVE pickup → staging** (`ShopeeFlexiAwbStagingMoveCoordinator` → `ShopeeFlexiStagingMovePoster`, `SHOPEE_FLEXI_AUTO_STAGING_MOVE`, default on) on **any** of these UI actions (idempotent — first success wins; retries do not duplicate MOVE):
      - **Minta AWB** (list bulk, detail, or `POST omnichannel/orders/shipping-documents/request`) — after Shopee logistics prepare succeeds.
      - **Sudah diserahkan kurir** — `OmnichannelReadyToShipClearService::clear` (detail or bulk clear-ready-to-ship).
      - **Lewati scan → Siap kirim** — `OmnichannelAwbScanService::markScannedWithoutBarcode`.
      Uses persisted lines + mapped pickup gudang. Optional cross-channel listing sync after MOVE (`ShopeeFlexiOnOrderListingSync`). **A FLEXI shop is never a stock push target** (`MarketplaceListingPushTargetResolver`, also when an ordinary order starts the sync): Shopee syncs the FLEXI shop itself, and `ShopeeListingStockWriter` always writes with the Indonesian shop's token. **Opsional setelah MOVE berhasil** (default off, **Omnichannel → Settings → Fulfillment**): Jubelio / TikTok post-move sync (`ShopeeFlexiStagingMovePostSync`).
   - **MOVE missing after Minta AWB** (`ShopeeFlexiPickupStock`) — Shopee makes the AWB even when the original gudang is short, so the order keeps a warning with the SKU, stock and quantity needed (error status **Stok kurang**) from the moment the MOVE was due until `FLEXI-STG-{ref}` exists or the order is COMPLETED / cancelled. It is derived from stock and MOVE, not stored as a separate state. Retry with **Minta AWB** or **Sudah diserahkan kurir**. Not shown for orders older than `marketplace.post_sell.max_age_days`.
   3. **Siap kirim / Dalam pengiriman** — same AWB / scan / **Sudah diserahkan kurir** UX as domestic. A FLEXI order is never native post-sell `eligible`; until its SELL exists the SELL column shows **Menunggu** with the reason (order not `COMPLETED` yet, or no rupiah escrow yet). Waiting is not counted as an error.
   - **Cancelled / returned after the MOVE** (`ShopeeFlexiStagingMoveBack`, ari's rule 2026-12-31). The units go back to the gudang the order's own `FLEXI-STG-{ref}` MOVE took them from (not whatever `aria_warehouse_id` says later), as one MOVE `FLEXI-BACK-{ref}`. Posted at most once; never writes `on_order`; never when the order already has a SELL (then the normal RETURN applies).
      - **Still in the warehouse** — automatic on the cancel (push, reconcile, or a cancel that lands while Minta AWB is running). TikTok / Tokopedia then get the new number, under the same switches as the MOVE in (`flexi_staging_move_sync_tiktok` or the cross-channel master); **Shopee is never pushed**. Minta AWB on a cancelled order makes no MOVE.
      - **Already shipped** — nothing moves until **Returns → Verify**, which works without a SELL and stores the MOVE id in `posted_return_transaction_id`. Lines excluded on the Returns page stay in the FLEXI gudang. No listing push (stays a manual button, #1497). A **partial** `TO_RETURN` takes the normal route, because the units the buyer keeps still need a SELL.
      - **"Shipped" means any of:** AWB scanned, **Sudah diserahkan kurir**, marked finished manually, or Shopee ever reported `SHIPPED` / `TO_CONFIRM_RECEIVE` / `TO_RETURN` / `COMPLETED` for the order. A parcel that left with none of these counts as still in the warehouse.
      - An order whose units went back is never sold (`OmnichannelPostSellEligibility::REJECT_FLEXI_MOVED_BACK`, same guard on the escrow / manual SELL).
      - **Moved back by hand:** a MOVE out of the FLEXI gudang typed in by staff with the order's own `FLEXI-STG-{ref}` number counts as moved back. Aria brings back only the units that are left, and with none left the order is off the command's list and has no Verify. A hand-typed MOVE with any other number is not recognised.
      - Short stock in the FLEXI gudang: nothing moves; the order stays on the Returns page (Verify shows which SKU) and in the command below.
      - **Orders already stuck:** `omnichannel:flexi-move-back-cancelled` lists cancelled orders whose units are still in the FLEXI gudang (dry run); `--execute` moves back only the ones that never left. Options: `--order=`, `--limit=`.
   4. Cari order + **muat detail** Shopee API (`get_order_detail`) — UI maintainer / poll.
   5. **Pindah ke gudang FLEXI (manual fallback)** — POST masih membangun draft **MOVE** via `PrepareMoveTransactionDraft` bila auto-move gagal atau env off.
   6. Tunggu **`COMPLETED`** (Indonesia domestic signal) + nominal rupiah dari **`get_escrow_detail`**.
   7. **SELL only with Shopee's rupiah escrow amount** (ari's rule 2026-12-31: "only post the sell in rupiah, and only after you can get the escrow amount in rupiah"). `ShopeeFlexiEscrowSellPoster` is the only automatic route; `OmnichannelShippedOrderPoster` hands FLEXI orders over to it, because it writes the marketplace's own amount (ringgit) as rupiah. On when `marketplace.post_sell.enabled`; there is no separate FLEXI switch any more (`SHOPEE_FLEXI_AUTO_POST_ESCROW_SELL` is gone).
      - **When it tries:** the `COMPLETED` push, `shopee:poll-orders`, and every run of `omnichannel:post-shipped-orders` (`ShopeeFlexiEscrowSellBatchService`: max 5 orders / 20 s per run, each order again after 3 hours). `shopee:flexi-post-escrow-sells` is the same pass by hand or as an extra cron. One order: `omnichannel:post-shipped-orders --order-ref=`.
      - **No age limit:** escrow can come weeks after `COMPLETED`. An order past `marketplace.post_sell.max_age_days` is only sold when its own `FLEXI-STG-{ref}` MOVE exists, so an old backlog is not suddenly sold from other orders' units.
      - Sender = **gudang staging** setelah MOVE. **Tidak ada antrean Jubelio** untuk shop di `shopee_flexi_shops`. A deleted SELL is not posted again (`flexi_escrow_post_blocked_at`), nor is an order marked finished manually.
      - **By hand:** **Buat Transaksi Manual (FLEXI)** di `/shopee-flexi/orders` dan di Shopee detail (`omnichannel.orders.flexi-create-sell`), with the same rupiah rule. The ordinary manual SELL refuses FLEXI orders.
      - **Old SELLs posted in ringgit:** `omnichannel:flexi-ringgit-sales` lists them (total below 1% of the Aria price). It changes nothing.
   - Order Malaysia membayar **MYR**; Aria transaksi pakai **IDR**. **Escrow** sering dari **shop primary Indonesia** (`ShopeeAdminOAuthStore::primaryShopId`) dengan ref wallet **`MY-{ordersn}`** (bukan prefix invoice `SPMY-`).
   - `get_escrow_detail` dicoba berurutan: affiliate shop + ordersn → affiliate + `MY-{sn}` → primary shop + variasi SN yang sama; berhenti pada `order_income` yang punya **nominal rupiah**.
   - **Nominal rupiah** = `escrow_amount_pri` (mata uang shop penjual), atau `escrow_amount` bila `currency` = IDR. Shopee tidak memberi mata uang untuk `escrow_amount`: nominal dari shop primary Indonesia tanpa mata uang dianggap rupiah hanya bila jauh di atas total ringgit order. Dialokasikan ke baris (breakdown `items` atau proporsional). `exchange_rate` saja **tidak** cukup (menurut dokumentasi Shopee arahnya rupiah → ringgit).
   - **Gate SELL:** otomatis dan manual FLEXI hanya aktif setelah nominal rupiah di atas ada. Escrow sering baru tersedia **beberapa minggu** setelah `COMPLETED` — sampai itu order berstatus **Menunggu**; jangan posting nominal checkout MYR/SGD, atau harga Aria, sebagai gantinya.
   - **Tanggal transaksi SELL FLEXI** — `transactions.date` (auto escrow + prefill manual) memakai **hari penerimaan Indonesia domestic COMPLETED** (`ShopeeFlexiIndonesiaDomesticCompletedAt`: webhook/poll/enrich `received_at` domestic, fallback `update_time` primary shop API, lalu webhook `COMPLETED` shop export), **bukan** tanggal order marketplace / `marketplace_ordered_at`.
   - Hanya jika escrow/kurs benar-benar kosong: **jangan** memprefill MYR sebagai IDR — qty + SKU dari Shopee, harga dari **`items.price`** katalog Aria (tidak memenuhi gate SELL).
4. **Warehouse Map** (`/shopee-sync`): Shopee pickup → Aria gudang (stok).
5. **Poll opsional** (`SHOPEE_ORDER_POLL_ENABLED`, cron `shopee:poll-orders`): untuk shop FLEXI hanya **shadow + unified webhook events** — **tidak** membuat baris `jubelioorders`. Push webhook precreate Jubelio juga dilewati untuk `shop_id` FLEXI. CLI `shopee:pull-order` sama (shadow/events saja). Default poll status **tidak** menyertakan `RETRY_SHIP` (valid di push/pre-create, invalid di `get_order_list`).
6. Optional: register **Push** for the export `shop_id` in Shopee Console (same `/shopee/push` path as Indonesia).

**SELL posting** untuk export: lihat langkah 7. Jubelio cron tidak pernah menerima payload MY/export.

**Deploy (FLEXI manual SELL on omnichannel show):** route `omnichannel.orders.flexi-create-sell` is registered in `routes/web.php`. After deploy, clear stale route cache on the app server (`php artisan route:clear`, or `php artisan route:cache` after the new `routes/web.php` is present). If PHP code with `flexiManualPostViewState` is deployed before that route file, Shopee detail may 500 until routes are refreshed; current code hides the manual-SELL button when the named route is missing (`Route::has`).

## Shopee push path

Jubelio remains the default posting path for Indonesia Shopee. Shopee **Order Status push (3)**:

1. **Sync stub** — upsert `marketplace_order_shadows` with `ordersn`, `shop_id`, push status, `compare_status=pending` (no queue worker; list may show `belum dimuat` for lines until detail is opened).
2. **Lazy enrich** — `OmnichannelOrdersController@showShopeePage` (and `OmnichannelController@refreshShopee`) calls `ShopeeOrderShadowRecorder::recordFromPush` → Shopee `get_order_detail`, line summary, Jubelio compare (`{prefix}-{ordersn}` from `shopee_syncs`). Cached detail reuses the row for `SHOPEE_PUSH_SHADOW_DETAIL_TTL_SECONDS` (default 300).
3. **Pre-create (flag)** — `ShopeeJubelioQueuePrecreator` after shadow stub; see table above.

Order detail (Shopee + TikTok): `/omnichannel/shopee/{ordersn}`, `/omnichannel/tiktok/{orderRef}` — shared `channel-order-show` layout; **Ambil data terbaru** forces a new marketplace API fetch.

**Link back from a transaction:** the transaction detail page (`/transactions/{id}`, "Internal" column, "Omnichannel order") links a SELL, its RETURN and the FLEXI moves of an order to that order's page. `TransactionMarketplaceOrderLink` reads the order number from the invoice (`SP-` / FLEXI prefix, `TT-` / `TP-` with or without the `-{jubelio store id}` suffix, `RT-` / `SR-` for a return, `FLEXI-STG-` / `FLEXI-BACK-` for a move, or the bare order number) and looks it up on the unique `(channel, order_ref)` key. It does **not** use `posted_transaction_id`: that column is cleared when the order expects another store suffix, and it has no index. No link is shown when Aria holds no such order or the user lacks `omnichannel-orders`.

## Requirements

- `SHOPEE_PUSH_*` + verified callback
- `SHOPEE_PUSH_SHADOW_ENABLED=true` (default)
- Shopee **Admin** OAuth (`shopee_admin_oauth` setting / `SHOPEE_ADMIN_*`) for `get_order_detail`, **Shopee Ads** API, and **stock / product** shop APIs on aria3 — one authorize covers all three UIs.
- **CORENATION ADMIN (aria3):** Live Redirect URL = `https://aria3.corenationactive.com/shopee-admin/oauth/callback` (Shopee rejects `bot` and `.php` in redirect URLs — no CDN relay); env `SHOPEE_ADMIN_PARTNER_ID=2053195`, `SHOPEE_ADMIN_REDIRECT_URL` must match Console exactly (see `doc/shopee-push-test.md`).
- Queue worker **not required** for shadow list or detail (sync fetch on detail view)

## Migrations

Run **both** paths on production (order matters: base table first):

```bash
php artisan migrate --path=database/migrations/2026_11_19_150000_create_marketplace_order_shadows_table.php
php artisan migrate --path=database/migrations/2026_11_20_100000_add_line_fields_to_marketplace_order_shadows.php
```

On_order history (new table only; then write the opening lines once, see [On_order history](#on_order-history-history-only)):

```bash
php artisan migrate --path=database/migrations/2027_01_02_230000_install_marketplace_on_order_moves_table.php
php artisan omnichannel:on-order-history-start            # lists only
php artisan omnichannel:on-order-history-start --execute
```

Optional inbox (debug / audit of raw pushes):

```bash
php artisan migrate --path=database/migrations/2026_11_19_140000_create_shopee_push_inbox_table.php
```

## Permissions

Assign `omnichannel-view` to roles that may open `/omnichannel` and Shopee Admin OAuth (`shopee-admin/authorize`). Generate the permission via `PermissionGenerator` if it is not already in `aria_permissions`. Superadmin bypasses as usual. Jubelio order pages still require `jubelio-view`; the omnichannel dashboard may show a Jubelio link only when the viewer has that permission separately.

## Line compare (phase 1b)

Shadow rows store **Shopee `item_list`** summary (`line_summary`: SKU, qty, amount) and, when a matching `jubelioorders` SELL exists, a read-only Jubelio API payload line summary (`jubelio_line_summary`). Line qty is compared via Aria `items.jubelio_item_id` (Jubelio) and `items.code` / `legacy_code` (Shopee SKU). **No** `ProcessJubelioOrder`, stock, or transaction writes.

- **Index:** `/omnichannel` — filters for overall compare and line compare; badges per row.
- **Detail:** `/omnichannel/shopee/{ordersn}` — Shopee JSON snippet, line tables, link to Jubelio order show (when permitted).

## Webhook status mapping (UI + ingest)

Raw platform strings are stored on `marketplace_webhook_events.order_status` / `marketplace_channel_orders.order_status`. Display and coarse ops buckets use `App\Services\Marketplace\MarketplaceWebhookStatusPresenter` + `config/marketplace.php` → `webhook_status_buckets` (no extra DB column).

| Channel | Event type | Payload field | Stored `order_status` |
|---------|------------|---------------|------------------------|
| Shopee | **3** `order_status_push` | `data.status` (e.g. `UNPAID`, `READY_TO_SHIP`, `SHIPPED`) | Same string |
| Shopee | **4** `order_trackingno_push` | `data.tracking_no` (optional `package_number`) — **no** `data.status` | `tracking:{tracking_no}` (e.g. `tracking:SPX123456789`) |
| Shopee | **30** `package_fulfillment_status_push` | `data.logistics_status` (e.g. `LOGISTICS_READY`) | `FULFILLMENT:{status}` |
| TikTok Shop | **1** order status | `data.order_status` (e.g. `UNPAID`, `AWAITING_SHIPMENT`) | Same string |

**Shopee code 4:** Events list shows **Tracking** as the event label and **TRACKING · {no}** in the status column (bucket `tracking_update`). Unified ingest still writes the event row, but **`marketplace_channel_orders.order_status` is not overwritten** by tracking-only pushes — the last real order-status push (code 3 or TikTok type 1) stays on the order summary.

Bucket examples: Shopee `READY_TO_SHIP` → `awaiting_shipment`; TikTok `AWAITING_SHIPMENT` → `awaiting_shipment`; Tokopedia rows (`commerce_platform=TOKOPEDIA`) use the TikTok vocabulary map.

### Channel order summary (`marketplace_channel_orders.order_status`)

Ops list **Current orders** shows one summary row per `(channel, order_ref)`. Webhook **events** keep every delivery; the summary applies the rules below so fulfillment/tracking pushes and out-of-order replays do not regress the ops status.

| Source | Updates `order_status`? | Notes |
|--------|-------------------------|--------|
| Shopee push **3** `data.status` | Yes | Lifecycle rank; newer/advanced status wins (e.g. `READY_TO_SHIP` not clobbered by later `UNPAID` replay). |
| TikTok type **1** `data.order_status` | Yes | Same rank rules (e.g. `AWAITING_SHIPMENT` over `UNPAID`). |
| **Ambil data** / detail enrich (Shopee, TikTok, Tokopedia rows) | Yes, **monotonic** | `get_order_detail` only advances summary status (`PROCESSED` &lt; `READY_TO_SHIP`; `AWAITING_SHIPMENT` &lt; `AWAITING_COLLECTION`); lagging API payloads never downgrade when Minta AWB or `awb_printed_at` already set. |
| Shopee push **4** tracking | **No** | Stored on `marketplace_webhook_events` only (`tracking:{no}`). |
| Shopee push **30** fulfillment | **No** | Stored on events as `FULFILLMENT:{logistics_status}`; does not replace order status. |
| Push **0** verify / non-order | No `order_ref` | No channel order row. |
| **Cancelled** (`CANCELLED` / `CANCELED`, TikTok `CANCEL`) | Yes, terminal | Final cancellation **sticks** (later non-cancelled pushes ignored). **`IN_CANCEL` is not terminal** — seller may reject and ship; later `SHIPPED` etc. can replace a stuck `IN_CANCEL` summary. |

**TikTok / Tokopedia refresh reads TikTok, never the stored snapshot (do not regress).** The status a refresh applies to a TikTok row comes only from the Get Order Detail answer of that moment (`OmnichannelTikTokAwbStaleHeal::syncOrderStatusFromApiDetail`). TikTok names the field **`status`**; `order_status` is the webhook's name, so both are read. The `marketplace_order_shadows` row of a TikTok order is **not** a status source: it is written once, by the SELL line prefetch, with the status the order had then, so it is never newer than the order row. Reading it back on **Ambil data terbaru** put an order that was `COMPLETED` at TikTok back to the `IN_TRANSIT` of the day its lines were prefetched, on every order that had no Minta AWB / Unduh in Aria (case: TikTok `587541035296589319`, January 2027), and the next click stamped AWB columns on it. Only a Shopee shadow row (rewritten on each push and refresh) is read as a stored status. Regression tests: `OmnichannelTikTokRefreshLiveStatusTest`.

**Ignored for ops queue (bucket `unpaid` / `cancelled` — no AWB, no pre-create Jubelio):** pure unpaid non-COD orders; any cancelled bucket. An unpaid order still reserves its stock. Pre-create and AWB still require Shopee Admin OAuth separately.

**COD / cash-on-delivery:** When webhook `data` indicates COD (`payment_method` / `cod` / `is_cod`, etc.), summary storage treats unpaid as processable: Shopee `UNPAID` → stored **`PROCESSED`**; TikTok `UNPAID` / `ON_HOLD` → **`AWAITING_SHIPMENT`**. Ops bucket becomes **Awaiting shipment** even before paid settlement.

**After Cetak AWB (Shopee):** Successful `POST /omnichannel/orders/shipping-documents` promotes each printed Shopee row to **`READY_TO_SHIP`** when current status is not shipped, completed, or cancelled (e.g. `PROCESSED` after AWB). No transactions or stock changes.

Code: `MarketplaceWebhookStatusPresenter` (ranks, COD, skip tracking/fulfillment), `MarketplaceWebhookRecorder::upsertChannelOrder`, `MarketplaceChannelOrderAwbPromoter`, `OmnichannelOrdersController@downloadShippingDocuments`.

### Current orders workflow (`view=orders`)

**Siap Kirim entry (non-Flexi):** An order moves from **Siap Proses** (`workflow_status=ready_to_process`) to **Siap Kirim** (`ready_to_ship`) when (1) its AWB is scanned on **Aria Mobile** (`awb_scanned_at`; on every channel the scan is enough, Unduh in Aria is not needed), or (2) ops clicks **Sudah diserahkan kurir** (`ready_to_ship_cleared_at`, bypasses AWB). An order the marketplace reports as `SHIPPED` / `COMPLETED` without scan or handoff skips Siap Kirim: its stage is **Dalam Pengiriman** / **Selesai**. The cron posts the **SELL** for all of these (see "A SELL is only stopped by a cancel before the parcel left"); once `sell_posted_at` is set a **Siap Kirim** order leaves for **Dalam Pengiriman** / **Selesai**.

**Request Batal (Dec 2025):** Active buyer cancel requests (Shopee `IN_CANCEL` pre- and post-AWB, TikTok/Tokopedia buyer-cancel signals before terminal cancel) route to **`workflow_status=request_cancel`** while `on_order` stays reserved until terminal **`CANCELLED`**. Seller **Approve** / **Reject** actions live on the order row. Post-AWB cancel requests no longer drop straight to **Siap Proses**.

**Request Batal also after the SELL is posted (Jan 2027):** the cron posts the SELL minutes after the scan, long before the courier comes, so a request that arrives then still needs an answer. Such an order used to show "Dalam pengiriman" in **Semua** only, without Terima / Tolak. Now:

- Shopee `IN_CANCEL` is **Request Batal** whatever the SELL state (`MarketplaceChannelOrderBuyerCancelEvaluator::requestOpenBeforeShipping`, checked before "SELL posted" in `MarketplaceChannelOrderWorkflowResolver`). For TikTok / Tokopedia with a posted SELL the request counts only while the status is `AWAITING_SHIPMENT` / `AWAITING_COLLECTION`, because old order detail keeps the flag after the parcel left.
- **TikTok / Tokopedia requests are listed in the Request Batal tab** (and its badge) by the stored `workflow_status = request_cancel`, and are left out of **Siap Proses** and **Siap Kirim**. Their `order_status` does not change on a request, so the tab cannot read it.
- **TikTok cancellation webhook (type `11`)**: a request changes no order status, so this webhook is the only push about it. `PersistTikTokShopWebhookInboxJob` → `OmnichannelBuyerCancelMarketplaceReconcile::syncTikTokRequestFromCancellationWebhook` reads Get Order Detail and stores `is_buyer_request_cancel` as an event of its own (`event_type = buyer_cancel_sync`, no `order_status`, flag only) when it differs from what Aria holds. The newest such row decides, unless a later stored order detail carries the request again. The order status keeps coming from status pushes only. The same flag is stored by Terima / Tolak, the scan check and the 30-minute reconcile cron, which is how a rejected or withdrawn request leaves the tab.
- Terima on an order with a posted SELL: once the marketplace reports the cancel, [Cancelled before pickup](#cancelled-before-pickup) posts the RETURN.
- TikTok needs the id of the request for Terima / Tolak, in the address: `POST /return_refund/202309/cancellations/{cancel_id}/approve` (no body) or `…/reject` (`reject_reason` in the body). Until January 2027 Aria sent `/cancellations/approve` with the id in the body, an address that TikTok's own SDK does not have. Get Order Detail carries no cancel id, so `findPendingBuyerCancellationId` asks TikTok for the open request of the order (`/cancellations/search`); only when that gives none, the `cancel_id` of the newest stored type `11` webhook is used (`tiktokCancelIdFromWebhooks`).
- **Tolak on TikTok / Tokopedia needs a reason**, one of the names TikTok offers for that request (`GET /return_refund/202309/reject_reasons`). One reason offered: it is sent directly. Several: nothing is sent yet, the page shows **Alasan penolakan** at the top (`omnichannel/partials/cancel-reject-reason.blade.php`) and the user picks one. Aria never picks between several, because the buyer may see it. A refusal shows TikTok's own code and message.
- The TikTok addresses and fields above come from TikTok's generated Node SDK (as republished on npm) and agree with two other public clients. **Not tried on a real request yet.**
- **Scan while a request is open** is refused on Aria Mobile, and so is **Lewati scan**: "Pembeli minta BATAL. Jangan dikirim dulu, jawab di tab Request Batal." (`OmnichannelAwbScanService::REASON_CANCEL_REQUESTED`). The marketplace is asked first, so a request that was already closed there does not hold the parcel; if it cannot be reached, the scan stays refused.

**Request Batal that the marketplace already closed:** Shopee / TikTok refuse Terima and Tolak once the request is closed (answered in Seller Center, or cancelled by the marketplace while the push never reached Aria). So **Terima / Tolak pembatalan** first reads the live status (`OmnichannelBuyerCancellationResponseService` → `OmnichannelBuyerCancelMarketplaceReconcile`): already cancelled → the order moves to **Dibatalkan** and its units go back under the normal cancel rules; request no longer active → the order takes the live status; still active → the answer is sent, and a refusal shows Shopee's own reason. The same check runs when the order page is opened and from the cron `app:reconcile-omnichannel-buyer-cancel --limit=40` (every 30 minutes; Cron Manager row via migration `2026_12_31_140000_register_omnichannel_buyer_cancel_reconcile_scheduled_task.php`). Run by hand it prints one line per order, with the marketplace status of the ones that are not cancelled.

**Shopee `TO_RETURN` (Jan 2027):** without a SELL the order waits in **Siap Proses** for **Tandai selesai** with **Tutup tanpa SELL** ticked (`marketplace.ops_manual_finish.shopee_statuses`, [Error tab](#error-tab)). With a posted SELL that button is refused, so the order used to stay in Siap Proses for good. It is now listed under **Selesai** (`MarketplaceChannelOrderOpsBucket::shopeeReturnWithPostedSell`, stored `ops_bucket_code` / `workflow_status` = `completed`) with a **Retur** chip that opens the Returns page for that order, where the parcel is verified. Rows stored before this rule are repaired by the Error sweep (`omnichannel:refresh-order-errors`, and the cron in small steps). A later `COMPLETED` push still does not replace `TO_RETURN` (status rank); what Shopee sends after a finished return is not confirmed.

Legacy query param **`ops_bucket`** still maps to the same predicates (`all` | `unprocessed` | `need_awb_print` | `ready_to_ship` | `in_transit` | `completed` | `request_cancel` | `cancelled` | `error`). The primary UI uses **workflow pills** instead of the old Jubelio-style stat card row. The Minta / unduh / pre-scan steps have **no stored bucket** of their own — their chips live on **Siap proses** for **Shopee, TikTok Shop, and Tokopedia** (**Siap proses**, **Menunggu label**, **AWB ready**, **Perlu scan AWB**). The **Perlu Scan** pill (`ops_bucket=need_awb_print`) is a view of the **Perlu scan AWB** rows of Siap Proses (`awb_scanned_at` null on pre-ship statuses), see [Perlu Scan tab](#perlu-scan-tab).

| Bucket | Shopee `order_status` | TikTok / Tokopedia |
|--------|----------------------|-------------------|
| Unprocessed (Siap proses) | `PROCESSED` and `READY_TO_SHIP` / `RETRY_SHIP` until scan or Lewati scan → Siap kirim; AWB sub-stage chips | `AWAITING_SHIPMENT` and `AWAITING_COLLECTION` until **`awb_scanned_at`** (same chips; Tokopedia = `commerce_platform=TOKOPEDIA` on tiktok channel) |
| Perlu Scan (`need_awb_print`; a view of Siap proses, never stored) | Scan-pending Shopee rows (chip **Perlu scan AWB**) | Scan-pending TikTok/Tokopedia `AWAITING_COLLECTION` |
| Ready to ship | `READY_TO_SHIP` / `RETRY_SHIP` + Minta done + **`awb_scanned_at`** (stale `PROCESSED` + minta + scan included) | `AWAITING_COLLECTION` + **`awb_scanned_at`** |
| In transit | `SHIPPED`, `TO_CONFIRM_RECEIVE` | `PARTIALLY_SHIPPING`, `IN_TRANSIT`, `DELIVERED` |
| Completed | `COMPLETED`; `TO_RETURN` once its SELL is posted (chip **Retur**, links to Returns) | `COMPLETED` |
| Request cancel | `IN_CANCEL` / `IN CANCEL` (pre- and post-AWB buyer cancel, also with a posted SELL; retains `on_order` until terminal cancel) | Stored `workflow_status = request_cancel` (buyer cancel request before `CANCELLED`; the status itself does not change) |
| Cancelled | `CANCELLED`, `CANCELED`, … | `CANCEL`, `CANCELLED`, … |

Default **Siap Proses** list sorts **`last_event_at` desc** within the active workflow tab; **Perlu Scan** sorts the longest wait first. Pill numbers (**Siap Proses** / **Perlu Scan** / **Request Batal** / **Error** only) respect the same channel/date/gudang/kurir filters as the table but ignore the active pill. Filling **order ref** or **resi** alone searches across all workflow tabs and skips the date window. Implementation: `MarketplaceChannelOrderOpsBucket`, `MarketplaceChannelOrderWorkflowResolver`, `MarketplaceWebhookInboxQuery::ordersQuery()`, `OmnichannelOrdersWorkflowBadgeCounts`.

## Push code 0 vs code 3

| Code | Shopee Console action | `shopee_push_inbox` | `marketplace_order_shadows` |
|------|----------------------|---------------------|-----------------------------|
| **0** | URL **Verify** / connectivity sample | Yes by default (`SHOPEE_PUSH_STORE_INBOX` true; set false to disable) | **No** — not an order event |
| **3** | **Order status push** / **Push Test Data → order_status_push** | Optional (same env) | **Yes** when `SHOPEE_PUSH_SHADOW_ENABLED=true` and `data.ordersn` present |
| **4** | **Order tracking number push** | Optional (same env) | **No** — tracking only; see table above |
| **30** | **Package fulfillment** (`logistics_status`) | Same inbox flag | **No** — observability only; unified storage when `MARKETPLACE_WEBHOOK_UNIFIED_STORAGE=true` |

Console **Verify** succeeding with inbox rows but an empty omnichannel table is normal until a **code 3** push arrives (or you simulate one below).

Console **Push Test Data** uses sample ordersn `220810QSK8S7BX` by default; stubs are tagged `compare_note=shopee_test_push` (configurable via `SHOPEE_PUSH_TEST_ORDERSN`).

## Maintainer simulate (no HTTP, no Jubelio post)

After migrations and deploy:

```bash
php artisan shopee:simulate-order-status-push
```

Options: `--ordersn=`, `--status=PROCESSED`, `--shop-id=`, `--dispatch-job` (optional queue enrich via `RecordShopeePushShadowJob` — normally use detail page instead).

The command upserts the same sync stub as the webhook, prints the canonical JSON body and `Authorization` signature for manual curl debugging.

## Troubleshooting (production)

After a Shopee order push:

```sql
SELECT COUNT(*) FROM shopee_push_inbox;   -- default on unless SHOPEE_PUSH_STORE_INBOX=false
SELECT COUNT(*) FROM marketplace_order_shadows;
```

| Symptom | Likely cause |
|---------|----------------|
| Inbox count grows, shadows stay 0 | Only **code 0** verify hits, or `SHOPEE_PUSH_SHADOW_ENABLED=false`, migration not run, or push code ≠ 3 / missing `data.ordersn` |
| Both counts 0 | No HTTP hits to `/shopee/push` (Console callback URL, firewall, or signature 401 — check `laravel.log` for `Shopee push rejected`) |
| List shows order but lines **belum dimuat** | Expected until someone opens detail (needs Shopee Admin OAuth for `get_order_detail`) |
| Compare stays **pending** after opening detail | Shopee OAuth missing / API error — check `compare_note` for `shopee_api_fetch_failed` |
| Green omnichannel cards, empty table | Dashboard cards read Jubelio/Shopee **connection** settings, not shadow rows — confirm `marketplace_order_shadows` count or run simulate command |

Verified pushes log **`Shopee push accepted`** with `code`, `ordersn`, and `shadow_stub_upserted` (true when stub row written).

## Two processes at the same moment (do not regress)

Webhook jobs, crons and page requests run side by side, and two pushes for one order are normal. Found on 2027-01-01 with real parallel processes on MariaDB; each rule has a regression test.

| Rule | Where | What went wrong before |
|------|-------|------------------------|
| Reserved units go back to `warehouse_item.quantity` **once** | `MarketplaceOnOrderQtyMover::giveBack()` reads the ledger row again after the `warehouse_item` lock and gives nothing back when the row is gone | Two processes released the same cancelled order: each gave the units back (quantity 8 became 12 instead of 10). Test: `MarketplaceOnOrderConcurrentReleaseTest` |
| The settings row `shopee_admin_oauth` holds **every** authorised shop under `shops`; a writer merges, it never replaces the row | `UsesShopeeAdminOAuth::persistShopTokens()` (ads + stock clients), `ShopeeAdminOAuthStore::mergeShopAuthorization()` (admin client) | A token refresh from the ads or stock client stored one flat shop and erased the FLEXI shop's tokens. Test: `ShopeeOAuthSharedTokenStoreTest` |
| One token refresh at a time per shop (Shopee and TikTok) | `MarketplaceOAuthRefreshLock` around every `refreshAccessToken()`; a second caller waits up to 10 s and uses the token the first one stored | Two callers sent the same refresh token; the loser's error write could put the used refresh token back over the new one. Test: `MarketplaceOAuthRefreshLockTest` |
| A Cron Manager task never runs twice at once | `app:dispatch-scheduled-tasks` takes a lock per task and reads the task again before it starts it | The scheduler's mutex for the dispatcher expires after 2 minutes, so a longer pass got a second dispatcher that started the same tasks again. A lock held for over an hour counts as hung and the task is started again. Test: `ScheduledTaskDispatcherOverlapTest` |

Locks are `App\Support\ProcessFileLock` (flock on a file under `storage/framework/cache/process-locks/`): the operating system frees them when the process ends, so nothing is left behind after a crash, and when lock files cannot be used the code runs without a lock as it did before. They work between processes on **one** server; a second app server would need a shared lock.

## Later phases

- TikTok / Tokopedia channels on same table
- Channel-specific post flag (cutover from Jubelio)
- Stock push status per channel on the dashboard