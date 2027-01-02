<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class ScheduledTaskSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        \App\Models\ScheduledTask::where('command', 'queue:work --stop-when-empty --max-time=55')->delete();

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:process-queue'],
            [
                'name' => 'Process Queue Jobs',
                'frequency' => 'everyMinute',
                'active' => true,
                'description' => 'Drains the jobs table. Runs via Laravel scheduler directly (not the dispatcher).',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:dispatch-scheduled-tasks'],
            [
                'name' => 'Laravel Scheduler Dispatcher',
                'frequency' => 'everyMinute',
                'active' => false,
                'description' => 'System heartbeat — updated by schedule:run when app:dispatch-scheduled-tasks succeeds. Do not enable here.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:process-warehouse-arrangement-refresh'],
            [
                'name' => 'Process Warehouse Arrangement Refresh',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Advances queued Warehouse Arrangement “Rebuild stats & refresh” jobs (~300 SKUs per destination per run). Runs on the Laravel scheduler (not the dispatcher); only does work when a refresh job is queued.',
            ]
        );

        // The unbounded weekly rebuild walked the whole history in one run and
        // exhausted memory on production. Recent months are reconciled daily and the
        // archive is rebuilt in batches instead.
        \App\Models\ScheduledTask::where('command', 'app:recalculate-warehouse-item-stats')->delete();

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:recalculate-warehouse-item-stats --months=2'],
            [
                'name' => 'Reconcile Recent Warehouse Item Stats',
                'frequency' => 'daily',
                'active' => true,
                'description' => 'Recomputes the current and previous month from transaction details, correcting any drift left by the live per-transaction updates.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:backfill-warehouse-item-stats --months=3'],
            [
                'name' => 'Backfill Historical Warehouse Item Stats',
                'frequency' => 'everySixHours',
                'active' => true,
                'description' => 'Rebuilds older months a batch at a time. Idle until a backfill is started from the Warehouse Stats Backfill page.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:sync-warehouse-arrangement'],
            [
                'name' => 'Sync Warehouse Arrangement',
                'frequency' => 'daily',
                'active' => true,
                'description' => 'Pre-computes arrangement candidates and source warehouse matches for fast report loads.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'reporting:snapshot-balances'],
            [
                'name' => 'Snapshot Reporting Balances',
                'frequency' => 'daily',
                'active' => true,
                'description' => 'Persists the previous month-end addrbook balances from transaction running balances for historical neraca.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'reporting:rebuild-inventory'],
            [
                'name' => 'Rebuild Persediaan Roll-Forward',
                'frequency' => 'daily',
                'active' => true,
                'description' => 'Recomputes company-wide persediaan opening→closing from January 2026 through the current month.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'reporting:rebuild-summaries --months=2'],
            [
                'name' => 'Rebuild Recent Reporting Summaries',
                'frequency' => 'daily',
                'active' => true,
                'description' => 'Replays entity, operation, and tax summaries for the current and previous month. Full history stays a manual artisan command.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:sync-product-performance'],
            [
                'name' => 'Sync Product Performance',
                'frequency' => 'daily',
                'active' => true,
                'description' => 'Rebuilds product performance rollups for sales contribution and warehouse demand reports.',
            ]
        );

        // Legacy unbounded rebuild removed — use app:sync-inventory-health (daily cron below).
        // Drop any stale scheduled_tasks row from older seeds.
        \App\Models\ScheduledTask::where('command', 'app:recalculate-inventory-health')->delete();

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:sync-inventory-health'],
            [
                'name' => 'Sync Inventory Health',
                'frequency' => 'daily',
                'active' => true,
                'description' => 'Rebuilds Inventory Health snapshots from warehouse item monthly stats and current stock, one warehouse at a time. Run after the daily warehouse-stats reconcile.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'jubelio:order-jubelio-to-aria'],
            [
                'name' => 'Sync Jubelio Orders',
                'frequency' => 'everyMinute',
                'active' => true,
                'description' => 'Processes pending Jubelio orders into Aria transactions (one per minute). Only Jubelio cron that posts stock via SELL/RETURN transactions.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:run-monthly-depreciation'],
            [
                'name' => 'Post Monthly Asset Tetap Depreciation',
                'frequency' => 'monthly',
                'active' => false,
                'description' => 'Posts type-18 depreciation for the previous month. Enable after setting akun beban and akumulasi penyusutan.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:process-data-retention-archive'],
            [
                'name' => 'Archive Eligible Transaction Year',
                'frequency' => 'yearly',
                'active' => false,
                'description' => 'Copies the next eligible calendar year to the archive DB. Enable after the archive database is bootstrapped; live cleanup stays manual on Data Retention.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'jubelio:check-connection'],
            [
                'name' => 'Jubelio Check Connection',
                'frequency' => 'everyThreeHours',
                'active' => true,
                'description' => 'Refreshes Jubelio token and pings the API to detect auth/connectivity issues.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'jubelio:poll-missing-orders'],
            [
                'name' => 'Jubelio Poll Missing Orders',
                'frequency' => 'everyThreeHours',
                'active' => true,
                'description' => 'Polls Jubelio for recent orders missing from Aria (catches failed webhooks).',
            ]
        );

        \App\Models\ScheduledTask::where('command', 'jubelio:get-orders')->delete();

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:jubelio-stock-check'],
            [
                'name' => 'Jubelio Stock Check',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Compares Aria vs Jubelio on_hand+on_order+reserved per synced warehouse (read-only; does not write warehouse_item). One warehouse per cron tick; auto-creates a daily job with '.\App\Services\JubelioStockCheckService::DEFAULT_PER_WAREHOUSE_SKU_LIMIT.' SKUs per connected warehouse and scans extra rounds until the target discrepancy count is reached.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:jubelio-auto-link-items'],
            [
                'name' => 'Jubelio Auto Link Items',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Searches Jubelio to-stock for unlinked SKUs (exact code match). Batched to ~200 API calls/hour; stock required in Jubelio-mapped warehouses.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:shopee-auto-link-items'],
            [
                'name' => 'Shopee Auto Link Items',
                'frequency' => 'hourly',
                'active' => true,
                'description' => 'Searches Shopee product API for unlinked SKUs (exact item_sku / model_sku). Up to 50 SKUs per run, ~200 API calls/hour cap; stock required in Shopee-mapped warehouses.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:tiktok-shop-auto-link-items'],
            [
                'name' => 'TikTok Shop Auto Link Items',
                'frequency' => 'hourly',
                'active' => true,
                'description' => 'Searches TikTok Partner product API for unlinked SKUs (exact seller_sku). Up to 50 SKUs per run, ~200 API calls/hour cap; stock required in TikTok-mapped warehouses.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:process-shopee-bulk-link'],
            [
                'name' => 'Shopee Bulk Link Worker',
                'frequency' => 'everyMinute',
                'active' => true,
                'description' => 'Continues in-progress Shopee bulk link uploads (max 1000 rows per minute per run).',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:process-tiktok-bulk-link'],
            [
                'name' => 'TikTok Shop Bulk Link Worker',
                'frequency' => 'everyMinute',
                'active' => true,
                'description' => 'Continues in-progress TikTok Shop bulk link uploads (max 1000 rows per minute per run).',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'shopee-ads:process'],
            [
                'name' => 'Shopee Ads Process',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Runs Shopee Ads budget schedules, daily reset (WIB), and item ad replenishment. Same-day catch-up if a slot is missed.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'shopee:refresh-oauth'],
            [
                'name' => 'Shopee Refresh OAuth',
                'frequency' => 'hourly',
                'active' => true,
                'description' => 'Proactively refreshes the shared Shopee shop access token (shopee_admin_oauth) before it expires (~4h TTL).',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'shopee:flexi-post-escrow-sells'],
            [
                'name' => 'Shopee FLEXI post escrow sells',
                'frequency' => 'hourly',
                'active' => false,
                'description' => 'Optional extra pass: post the staging SELL of COMPLETED FLEXI orders once Shopee gives the rupiah escrow amount. omnichannel:post-shipped-orders already does this every run; both need OMNICHANNEL_POST_SELLS=true.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:purge-restock-cell-histories'],
            [
                'name' => 'Purge Old Restock Change History',
                'frequency' => 'monthly',
                'active' => true,
                'description' => 'Deletes restock_cell_histories rows older than 6 months (override with --months on the command).',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'marketplace:reconcile-missed-orders'],
            [
                'name' => 'Marketplace reconcile missed push orders',
                'frequency' => 'daily',
                'active' => false,
                'description' => 'Daily comparison of Aria with the order lists of Shopee (every mapped shop and FLEXI shop) and TikTok Shop / Tokopedia; records gaps and ingests orders missing from marketplace_channel_orders. Set MARKETPLACE_MISSED_PUSH_RECONCILE_ENABLED=true and activate this task in Cron Manager for daily detect + ingest.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'omnichannel:refresh-dashboard-snapshots'],
            [
                'name' => 'Omnichannel refresh ops bucket stats',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Recomputes omnichannel_stats ops-bucket stat cards (flat rows per stat_code; default landing + 7-day Semua window, per channel). HTTP serves last stats (up to ~5 min stale) without synchronous COUNT scans.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'omnichannel:enrich-channel-orders --limit=60'],
            [
                'name' => 'Omnichannel enrich channel orders',
                'frequency' => 'everyFiveMinutes',
                'active' => true,
                'description' => 'Loads Shopee/TikTok order detail for incomplete marketplace_channel_orders (same APIs as shadow refresh and Ambil data). Serial inline API (~1–2 min/order); default --limit=60 per 5 min tick — raise only if Shopee/TikTok rate limits stay healthy; optional --dispatch to queue jobs when app:process-queue workers are active. Each run also reserves stock for open orders that hold neither a reservation nor a "SKU belum link" record (--repair-limit=20).',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:reconcile-omnichannel-buyer-cancel --limit=40'],
            [
                'name' => 'Omnichannel reconcile buyer cancel vs marketplace',
                'frequency' => 'everyThirtyMinutes',
                'active' => true,
                'description' => 'Polls Shopee/TikTok get_order_detail for Request Batal rows (IN_CANCEL / request_cancel workflow) and aligns Aria to Dibatalkan + releases on_order when marketplace is already terminal cancelled — no Terima pembatalan click required. Also reads again unpaid orders that had no push for 24 hours, so a missed "payment expired" push cannot keep their stock reserved, and paid orders that still wait to ship after 24 hours without a push, so a lost cancel or shipped push is caught.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'omnichannel:post-shipped-orders'],
            [
                'name' => 'Omnichannel post shipped marketplace sells',
                'frequency' => 'everyFiveMinutes',
                'active' => false,
                'description' => 'Posts SELL from marketplace_channel_orders when OMNICHANNEL_POST_SELLS=true. Shadow with OMNICHANNEL_POST_SELL_DRY_RUN first; disable Jubelio order cron per channel after validation.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'omnichannel:post-shipped-orders --returns'],
            [
                'name' => 'Omnichannel post marketplace returns (disabled)',
                'frequency' => 'everyFiveMinutes',
                'active' => false,
                'description' => 'Deprecated — do not enable. RETURN stock posts only via Omnichannel → Returns → Verify. CLI: omnichannel:post-shipped-orders --returns --dry-run for shadow harness.',
            ]
        );

        \App\Models\ScheduledTask::updateOrCreate(
            ['command' => 'app:cleanup-omnichannel-awb-storage --days=7'],
            [
                'name' => 'Cleanup cached omnichannel AWB PDFs',
                'frequency' => 'weekly',
                'active' => true,
                'description' => 'Deletes omnichannel AWB PDF cache files older than 7 days and clears awb_stored_* pointers on marketplace channel orders.',
            ]
        );
    }
}
