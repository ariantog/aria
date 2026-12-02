# TEMPORARY: audit duplicate marketplace SELLs

**Status:** Maintainer-only cleanup tool. **Delete** after production duplicate rows are cleared.

## Command

```bash
php artisan omnichannel:audit-duplicate-sells
```

Options:

| Option | Meaning |
|--------|---------|
| `--since=Y-m-d` | Only `transactions.date` / channel-order `posted_at` on or after this date (recommended cutover bound, e.g. `2025-01-01`; omitting scans all matching SELL rows — heaviest on prod) |
| `--limit=50` | Cap duplicate **groups** shown |
| `--json` | Machine-readable export |
| `--print-sql` | Echo a **read-only** MySQL query for production paste (no writes) |

**Not** registered in Cron Manager. **Does not** delete or fix transactions.

## What it finds

Double SELL rows for the same marketplace order after omnichannel cutover, e.g.:

- Native `TT-{order_ref}` (omnichannel cron, `submit_type = 3`) **and**
- Jubelio `TT-{order_ref}-{jubelio_store_id}` (`submit_type = 2`)

Grouping uses `JubelioResiScanService::omnichannelDuplicateSellGroupKey()` — same normalization idea as resi scan / duplicate invoice matching (TT, TP, LZ suffix strip; Shopee `SP-{order_sn}` and flexi prefixes).

A second section lists `marketplace_channel_orders` with `posted_transaction_id` set where **another** SELL still exists for the same normalized group.

## Cleanup checklist (maintainer)

1. Run audit (and/or `--print-sql` on prod).
2. Manually delete or merge duplicate transactions per accounting rules.
3. Reconcile `marketplace_channel_orders.posted_transaction_id` if needed.
4. Remove:
   - `app/Console/Commands/OmnichannelAuditDuplicateSellsCommand.php`
   - `app/Services/Marketplace/OmnichannelDuplicateSellAuditService.php`
   - `omnichannelDuplicateSellGroupKey()` on `JubelioResiScanService`
   - `tests/Feature/OmnichannelAuditDuplicateSellsTest.php`
   - This doc file