<?php

use App\Support\GreenfieldMysqlSchema;
use Illuminate\Database\Migrations\Migration;

/**
 * Single production bootstrap migration for an L10 → L12 database clone.
 *
 * Production bootstrap runs, in order:
 *
 * 1. `2026_08_13_115000_normalize_legacy_mysql_zero_dates` — null out `0000-00-00` dates on all tables
 * 2. `2026_08_12_100000_align_production_schema` — guarded ALTERs on existing prod tables
 * 3. `2026_08_12_200000_install_l12_production_tables` — guarded CREATEs for L12-only tables
 * 4. `2026_08_18_120000_create_warehouse_arrangement_refresh_jobs_table` — guarded CREATE
 * 5. `2026_08_19_070000_install_standalone_invoice_tables` — guarded CREATE/align
 * 6. `2026_08_19_080000_add_logo_path_to_standalone_invoices_table` — guarded column add
 * 6b. `2026_08_31_160000_add_settlement_fields_to_standalone_invoices_table` — paid/discount columns
 * 7. `2026_08_22_110000_install_reporting_tables` — guarded reporting schema install
 * 8. `2026_08_24_120000_install_reporting_summary_tables` — reporting aggregate tables
 * 9. `2026_08_24_130000_install_monthly_tax_summaries_table` — per-entity tax rollups
 * 10. `2026_08_29_100000_install_reporting_neraca_tables` — persediaan roll-forward + balance snapshots
 * 10b. `2026_08_29_140000_add_manufactured_cogs_to_reporting_monthly_inventory_values` — HPP produksi columns
 * 11. `2026_08_25_100000_bootstrap_shopee_ads_tables` — Shopee Ads bot tables
 * 12. `2026_08_13_120000_add_production_not_null_column_defaults` — MySQL `DEFAULT` on NOT NULL columns
 * 13. `2026_08_13_130000_fix_production_bigint_columns_to_int` — INT FK types for prod PKs
 * 14. `2026_09_01_210000_install_jubelio_stock_check_columns` — sync_cursor + discrepancy qty columns
 * 15. `2026_09_02_120000_make_produksi_worker_ids_nullable` — jahit/qc/pritil NULL default
 * 16. `2026_09_02_210000_add_last_error_to_crongetorders_and_resume_stuck_imports` — get-orders resume
 * 17. `2026_09_01_100000_add_soft_deletes_to_checklist_templates` — catalog_key / route_query / soft deletes
 * 18. `2026_09_03_130000_add_brand_and_genre_to_item_group_table` — item_group.brand / genre
 * 19. `2026_09_03_150000_widen_item_group_name_drop_unique` — item_group.name VARCHAR(255)
 * 20. `2026_09_06_150000_add_alias_to_items_table` — items.alias for per-SKU alias display
 * 21. `2026_09_08_120000_add_reseller_price_to_items_and_item_group` — reseller price on items + item_group
 * 22. `2026_09_08_130000_remove_jubelio_get_orders_cron` — drop legacy get-orders resume cron
 *
 * Safe to run on a fresh prod copy in one step:
 *
 *   php artisan migrate --path=database/migrations/2026_08_13_100000_production_database_bootstrap.php --force
 *
 * Never run a bare `php artisan migrate` against production: the greenfield
 * CREATE TABLE history targets tables that already exist there.
 *
 * See doc/production-schema-diff.md for old.sql vs L12 target schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Full greenfield `migrate` runs each child migration file in order. This
        // bundle is for L10 → L12 clones only; it would add INT FKs and shrink
        // BIGINT columns on an empty Laravel-schema database.
        if (GreenfieldMysqlSchema::usesBigintLegacyPrimaryKeys()) {
            return;
        }

        (require __DIR__.'/2026_08_13_115000_normalize_legacy_mysql_zero_dates.php')->up();
        (require __DIR__.'/2026_08_12_100000_align_production_schema.php')->up();
        (require __DIR__.'/2026_08_12_200000_install_l12_production_tables.php')->up();
        (require __DIR__.'/2026_08_18_120000_create_warehouse_arrangement_refresh_jobs_table.php')->up();
        (require __DIR__.'/2026_08_19_070000_install_standalone_invoice_tables.php')->up();
        (require __DIR__.'/2026_08_19_080000_add_logo_path_to_standalone_invoices_table.php')->up();
        (require __DIR__.'/2026_08_31_160000_add_settlement_fields_to_standalone_invoices_table.php')->up();
        (require __DIR__.'/2026_08_22_110000_install_reporting_tables.php')->up();
        (require __DIR__.'/2026_08_24_120000_install_reporting_summary_tables.php')->up();
        (require __DIR__.'/2026_08_24_130000_install_monthly_tax_summaries_table.php')->up();
        (require __DIR__.'/2026_08_29_100000_install_reporting_neraca_tables.php')->up();
        (require __DIR__.'/2026_08_29_140000_add_manufactured_cogs_to_reporting_monthly_inventory_values.php')->up();
        (require __DIR__.'/2026_08_25_100000_install_tax_faktur_imports_table.php')->up();
        (require __DIR__.'/2026_08_25_100100_add_payment_schedule_to_customers_table.php')->up();
        (require __DIR__.'/2026_08_25_100200_add_variance_transaction_id_to_tax_faktur_imports_table.php')->up();
        (require __DIR__.'/2026_08_27_100000_add_sell_transaction_id_to_tax_faktur_imports_table.php')->up();
        (require __DIR__.'/2026_08_31_120000_install_tax_faktur_import_sells_table.php')->up();
        (require __DIR__.'/2026_09_02_180000_add_down_payment_total_to_tax_faktur_imports_table.php')->up();
        (require __DIR__.'/2026_10_06_120000_add_variance_tax_fields_to_tax_faktur_imports_table.php')->up();
        (require __DIR__.'/2026_08_25_100000_bootstrap_shopee_ads_tables.php')->up();
        (require __DIR__.'/2026_08_26_120000_widen_shopee_ads_item_id_column.php')->up();
        (require __DIR__.'/2026_08_28_100000_add_shopee_ads_item_performance_and_topup.php')->up();
        (require __DIR__.'/2026_09_08_100000_add_item_replenish_min_roas_to_shopee_ads_settings.php')->up();
        (require __DIR__.'/2026_08_28_120000_create_data_retention_runs_table.php')->up();
        (require __DIR__.'/2026_08_29_100000_install_karyawan_gaji_table.php')->up();
        (require __DIR__.'/2026_08_29_100100_add_payroll_attendance_fields_to_karyawans_table.php')->up();
        (require __DIR__.'/2026_08_13_120000_add_production_not_null_column_defaults.php')->up();
        (require __DIR__.'/2026_08_13_130000_fix_production_bigint_columns_to_int.php')->up();
        (require __DIR__.'/2026_08_24_100000_install_user_preferences_table.php')->up();
        (require __DIR__.'/2026_08_29_100000_install_depreciation_register.php')->up();
        (require __DIR__.'/2026_08_31_100000_install_inventory_health_snapshots_table.php')->up();
        (require __DIR__.'/2026_08_31_120000_install_staff_role_checklists.php')->up();
        (require __DIR__.'/2026_09_01_100000_add_soft_deletes_to_checklist_templates.php')->up();
        (require __DIR__.'/2026_09_01_150000_add_nama_absensi_to_karyawans_table.php')->up();
        (require __DIR__.'/2026_09_01_150100_add_izin_to_cutis_table.php')->up();
        (require __DIR__.'/2026_09_01_160000_add_absen_id_and_jam_kerja_to_karyawans_table.php')->up();
        (require __DIR__.'/2026_09_01_160100_install_hari_libur_table.php')->up();
        (require __DIR__.'/2026_09_01_160200_install_absensi_tables.php')->up();
        (require __DIR__.'/2026_09_01_160300_add_jam_kerja_hours_to_karyawan_gaji_table.php')->up();
        (require __DIR__.'/2026_09_01_170000_install_karyawan_cuti_sisa_tables.php')->up();
        (require __DIR__.'/2026_09_01_210000_install_jubelio_stock_check_columns.php')->up();
        (require __DIR__.'/2026_09_02_120000_make_produksi_worker_ids_nullable.php')->up();
        (require __DIR__.'/2026_09_02_210000_add_last_error_to_crongetorders_and_resume_stuck_imports.php')->up();
        (require __DIR__.'/2026_09_03_130000_add_brand_and_genre_to_item_group_table.php')->up();
        (require __DIR__.'/2026_09_03_150000_widen_item_group_name_drop_unique.php')->up();
        (require __DIR__.'/2026_09_06_150000_add_alias_to_items_table.php')->up();
        (require __DIR__.'/2026_09_08_120000_add_reseller_price_to_items_and_item_group.php')->up();
        (require __DIR__.'/2026_09_15_100000_add_cost_cnh_to_items_table.php')->up();
        (require __DIR__.'/2026_09_21_100000_install_item_pricing_catalog.php')->up();
        (require __DIR__.'/2026_09_25_100000_add_product_name_to_item_parent_prices.php')->up();
        (require __DIR__.'/2026_10_22_100000_add_descriptions_to_item_parent_prices.php')->up();
        (require __DIR__.'/2026_11_07_100000_item_parents_and_group_parent_id.php')->up();
        (require __DIR__.'/2026_11_07_120000_add_catalog_attrs_to_item_parents.php')->up();
        (require __DIR__.'/2026_11_07_150000_widen_item_parents_description_columns.php')->up();
        (require __DIR__.'/2026_09_08_130000_remove_jubelio_get_orders_cron.php')->up();
        (require __DIR__.'/2026_09_05_150000_add_ppn_included_to_customers_table.php')->up();
        (require __DIR__.'/2026_09_13_100000_install_item_insight_tables.php')->up();
        (require __DIR__.'/2026_09_13_100100_grant_item_insights_report_permission.php')->up();
        (require __DIR__.'/2026_09_13_110000_add_months_included_to_item_insight_months.php')->up();
        (require __DIR__.'/2026_09_13_120000_add_restock_fields_to_item_insight_rankings.php')->up();
        (require __DIR__.'/2026_10_31_100000_add_ongkir_to_items_table.php')->up();
        (require __DIR__.'/2026_11_15_100000_install_jubelio_proxy_tables.php')->up();
        (require __DIR__.'/2026_11_23_120000_install_omnichannel_settings_table.php')->up();
        (require __DIR__.'/2026_11_23_160000_install_marketplace_warehouse_syncs_table.php')->up();
        (require __DIR__.'/2026_12_06_100000_add_customer_id_to_marketplace_warehouse_syncs.php')->up();
        (require __DIR__.'/2026_11_30_140000_install_user_omnichannel_warehouses.php')->up();
        (require __DIR__.'/2026_12_01_100000_add_marketplace_link_search_indexes_to_items.php')->up();
        (require __DIR__.'/2026_12_02_120000_add_expected_sell_invoice_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_03_100000_add_mco_exp_sell_inv_index.php')->up();
        (require __DIR__.'/2026_12_03_120000_add_post_sell_flags_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_03_140000_add_ops_bucket_and_kpi_flags_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_05_120000_install_marketplace_on_order_pending_lines_table.php')->up();
        (require __DIR__.'/2026_12_05_220000_install_item_marketplace_links_table.php')->up();
        (require __DIR__.'/2026_12_05_180000_add_awb_scan_columns_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_05_200000_add_ready_to_ship_cleared_columns_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_05_210000_add_ops_manually_finished_columns_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_09_180000_add_flexi_escrow_post_blocked_at_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_10_120000_add_warehouse_relocation_log_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_11_120000_add_shopee_shipping_parameter_snapshot_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_16_120000_add_fulfilment_warehouse_frozen_at_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_24_160000_add_workflow_status_columns_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_29_120000_add_awb_stored_columns_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_12_29_200000_add_list_qty_payment_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2027_01_01_100000_add_mco_ops_last_event_index.php')->up();
        (require __DIR__.'/2026_12_08_130000_create_omnichannel_stats_table.php')->up();
        (require __DIR__.'/2026_12_08_140000_drop_omnichannel_orders_dashboard_snapshots_table.php')->up();
        (require __DIR__.'/2026_12_09_120000_install_omnichannel_return_jubelio_stock_pushes_table.php')->up();
        (require __DIR__.'/2026_12_09_150000_install_transaction_jubelio_stock_pushes_table.php')->up();
        (require __DIR__.'/2026_12_13_100000_install_shopee_pickup_address_mappings_table.php')->up();
        (require __DIR__.'/2026_12_22_100000_install_omnichannel_courier_mappings_table.php')->up();
        (require __DIR__.'/2026_12_24_120000_add_ongkir_to_item_parents.php')->up();
        (require __DIR__.'/2027_01_02_100000_install_marketplace_order_returns_table.php')->up();
        (require __DIR__.'/2027_01_02_110000_add_return_queue_status_to_marketplace_channel_orders.php')->up();
        (require __DIR__.'/2026_11_27_100000_install_marketplace_missed_push_gaps_table.php')->up();
        (require __DIR__.'/2027_01_02_120000_install_marketplace_reconciled_orders_table.php')->up();
        (require __DIR__.'/2027_01_02_230000_install_marketplace_on_order_moves_table.php')->up();
    }

    public function down(): void
    {
        (require __DIR__.'/2026_08_19_070000_install_standalone_invoice_tables.php')->down();
        (require __DIR__.'/2026_08_18_120000_create_warehouse_arrangement_refresh_jobs_table.php')->down();
        (require __DIR__.'/2026_08_12_200000_install_l12_production_tables.php')->down();
    }
};
