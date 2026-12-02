<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Services\Jubelio\JubelioResiScanService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;

/**
 * TEMPORARY read-only maintainer aid for duplicate omnichannel SELL transactions.
 * Delete this class after prod cleanup (with `omnichannel:audit-duplicate-sells` command).
 */
class OmnichannelDuplicateSellAuditService
{
    public function __construct(
        private JubelioResiScanService $resiScan,
        private ShopeeSyncInvoicePrefix $shopeeInvoicePrefix,
        private MarketplaceSellPostGuard $sellPostGuard,
    ) {}

    /**
     * @return list<string>
     */
    public function marketplaceInvoicePrefixPatterns(): array
    {
        return array_values(array_unique(array_merge(
            ['TT', 'TP', 'LZ'],
            $this->shopeeInvoicePrefix->allKnownPrefixes(),
        )));
    }

    /**
     * Stream marketplace-pattern SELL rows (plain stdClass, no Eloquent) for large prod scans.
     *
     * @return LazyCollection<int, object{id: int, invoice: string, date: string|null, submit_type: int|null, total: mixed, sender_id: int|null, receiver_id: int|null}>
     */
    public function sellTransactions(?string $since = null): LazyCollection
    {
        return $this->sellTransactionRowQuery($since)->lazyById(500, 'id');
    }

    /**
     * One-pass scan: stream rows, build duplicate groups, return scan count (memory-safe on prod).
     *
     * @return array{scanned: int, groups: array<string, list<array<string, mixed>>>}
     */
    public function scanDuplicateGroups(?string $since = null): array
    {
        $grouped = [];
        $scanned = 0;

        foreach ($this->sellTransactions($since) as $row) {
            $scanned++;
            $this->appendSellRowToDuplicateGroups($grouped, $row);
        }

        return [
            'scanned' => $scanned,
            'groups' => array_filter($grouped, fn (array $members) => count($members) >= 2),
        ];
    }

    /**
     * @param  iterable<int, object{id: int, invoice: string, date: string|null, submit_type: int|null, total: mixed, sender_id: int|null, receiver_id: int|null}>  $rows
     * @return array<string, list<array<string, mixed>>>
     */
    public function duplicateGroups(iterable $rows): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $this->appendSellRowToDuplicateGroups($grouped, $row);
        }

        return array_filter($grouped, fn (array $members) => count($members) >= 2);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $grouped
     * @param  object{id: int, invoice: string, date: string|null, submit_type: int|null, total: mixed, sender_id: int|null, receiver_id: int|null}  $row
     */
    private function appendSellRowToDuplicateGroups(array &$grouped, object $row): void
    {
        $invoice = trim((string) $row->invoice);
        $key = $this->resiScan->omnichannelDuplicateSellGroupKey($invoice);
        if ($key === null) {
            return;
        }

        $grouped[$key][] = [
            'id' => (int) $row->id,
            'invoice' => $invoice,
            'date' => $row->date !== null ? (string) $row->date : null,
            'submit_type' => $row->submit_type !== null ? (int) $row->submit_type : null,
            'submit_label' => Transaction::submitTypeLabel($row->submit_type !== null ? (int) $row->submit_type : 0),
            'total' => $row->total,
            'sender_id' => $row->sender_id !== null ? (int) $row->sender_id : null,
            'receiver_id' => $row->receiver_id !== null ? (int) $row->receiver_id : null,
        ];
    }

    private function sellTransactionRowQuery(?string $since = null): Builder
    {
        $query = DB::table('transactions')
            ->select(['id', 'invoice', 'date', 'submit_type', 'total', 'sender_id', 'receiver_id'])
            ->where('type', Transaction::TYPE_SELL)
            ->whereNotNull('invoice')
            ->where('invoice', '!=', '');

        $patterns = $this->marketplaceInvoicePrefixPatterns();
        $query->where(function (Builder $q) use ($patterns): void {
            foreach ($patterns as $prefix) {
                $q->orWhere('invoice', 'like', strtoupper($prefix).'-%');
            }
        });

        if ($since !== null && $since !== '') {
            $query->where('date', '>=', $since);
        }

        return $query->orderBy('id');
    }

    /**
     * Channel orders with posted_transaction_id where another SELL exists for the same normalized group.
     *
     * @return list<array<string, mixed>>
     */
    public function channelOrderCrossCheck(?string $since = null, int $limit = 50): array
    {
        if (! Schema::hasTable('marketplace_channel_orders')
            || ! Schema::hasColumn('marketplace_channel_orders', 'posted_transaction_id')) {
            return [];
        }

        $query = DB::table('marketplace_channel_orders')
            ->select([
                'id',
                'channel',
                'order_ref',
                'shop_ref',
                'commerce_platform',
                'aria_warehouse_id',
                'posted_transaction_id',
                'expected_sell_invoice',
                'posted_at',
            ])
            ->where('posted_transaction_id', '>', 0);

        if ($since !== null && $since !== '') {
            if (Schema::hasColumn('marketplace_channel_orders', 'posted_at')) {
                $query->where('posted_at', '>=', $since);
            }
        }

        $out = [];
        $examined = 0;
        foreach ($query->orderByDesc('posted_at')->orderByDesc('id')->cursor() as $row) {
            $examined++;
            if ($examined > 5000) {
                break;
            }

            $postedId = (int) $row->posted_transaction_id;
            if ($postedId <= 0) {
                continue;
            }

            $order = $this->channelOrderFromAuditRow($row);

            $expected = trim((string) ($row->expected_sell_invoice ?? ''));
            if ($expected === '') {
                $expected = $this->sellPostGuard->resolveNativeInvoice($order);
            }

            $groupKey = $expected !== '' ? $this->resiScan->omnichannelDuplicateSellGroupKey($expected) : null;
            if ($groupKey === null) {
                $postedInvoice = DB::table('transactions')
                    ->where('id', $postedId)
                    ->value('invoice');
                $groupKey = $postedInvoice !== null
                    ? $this->resiScan->omnichannelDuplicateSellGroupKey((string) $postedInvoice)
                    : null;
            }

            if ($groupKey === null) {
                continue;
            }

            $otherIds = $this->otherSellTransactionIdsInGroup($groupKey, $postedId);

            if ($otherIds === []) {
                continue;
            }

            $out[] = [
                'channel' => (string) $row->channel,
                'order_ref' => (string) $row->order_ref,
                'group_key' => $groupKey,
                'posted_transaction_id' => $postedId,
                'other_transaction_ids' => $otherIds,
                'expected_sell_invoice' => $expected !== '' ? $expected : null,
            ];

            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return list<int>
     */
    private function otherSellTransactionIdsInGroup(string $groupKey, int $exceptId): array
    {
        $groupKey = trim($groupKey);
        if ($groupKey === '' || $exceptId <= 0) {
            return [];
        }

        $candidates = DB::table('transactions')
            ->select(['id', 'invoice'])
            ->where('type', Transaction::TYPE_SELL)
            ->where('id', '!=', $exceptId)
            ->whereNotNull('invoice')
            ->where('invoice', '!=', '')
            ->where(function (Builder $q) use ($groupKey): void {
                $q->where('invoice', $groupKey)
                    ->orWhere('invoice', 'like', $groupKey.'-%');
            })
            ->lazyById(200, 'id');

        $ids = [];
        foreach ($candidates as $row) {
            if ($this->resiScan->omnichannelDuplicateSellGroupKey((string) $row->invoice) === $groupKey) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    /**
     * @param  object{channel: mixed, order_ref: mixed, posted_transaction_id: mixed, expected_sell_invoice?: mixed}  $row
     */
    private function channelOrderFromAuditRow(object $row): MarketplaceChannelOrder
    {
        $order = new MarketplaceChannelOrder;
        $order->channel = (string) $row->channel;
        $order->order_ref = (string) $row->order_ref;
        $order->posted_transaction_id = (int) $row->posted_transaction_id;
        if (property_exists($row, 'expected_sell_invoice')) {
            $order->expected_sell_invoice = $row->expected_sell_invoice;
        }
        if (property_exists($row, 'shop_ref')) {
            $order->shop_ref = $row->shop_ref;
        }
        if (property_exists($row, 'commerce_platform')) {
            $order->commerce_platform = $row->commerce_platform;
        }
        if (property_exists($row, 'aria_warehouse_id')) {
            $order->aria_warehouse_id = $row->aria_warehouse_id;
        }

        return $order;
    }

    public function readOnlyMysqlDuplicateQuery(?string $since = null, int $limit = 50): string
    {
        $sinceClause = $since !== null && $since !== ''
            ? "\n  AND t.date >= '".$since."'"
            : '';

        $tail = $sinceClause.<<<'SQL'

)
SELECT
  group_key,
  COUNT(*) AS sell_count,
  GROUP_CONCAT(id ORDER BY id) AS txn_ids,
  GROUP_CONCAT(invoice ORDER BY id SEPARATOR ' | ') AS invoices,
  GROUP_CONCAT(submit_type ORDER BY id) AS submit_types
FROM sells
WHERE group_key IS NOT NULL
GROUP BY group_key
HAVING sell_count >= 2
ORDER BY sell_count DESC, group_key
LIMIT 
SQL;

        return trim(<<<'SQL'
-- TEMPORARY read-only maintainer query (duplicate marketplace SELL invoices).
-- Mirrors omnichannel:audit-duplicate-sells grouping; delete after prod cleanup.
-- Approximates PHP JubelioResiScanService::omnichannelDuplicateSellGroupKey in SQL.

WITH sells AS (
  SELECT
    t.id,
    t.invoice,
    t.date,
    t.submit_type,
    t.total,
    t.sender_id,
    t.receiver_id,
    CASE
      WHEN t.invoice REGEXP '^(TT|TP)-' THEN
        CONCAT(
          UPPER(SUBSTRING_INDEX(t.invoice, '-', 1)),
          '-',
          SUBSTRING_INDEX(SUBSTRING_INDEX(t.invoice, '-', 2), '-', -1)
        )
      WHEN t.invoice REGEXP '^LZ-' THEN
        CONCAT(
          'LZ-',
          REGEXP_REPLACE(
            REPLACE(SUBSTRING_INDEX(t.invoice, '-', IF(LOCATE('LXAD-', t.invoice) > 0, 3, 2)), 'LXAD-', ''),
            '-[0-9]+$',
            ''
          )
        )
      WHEN t.invoice REGEXP '^LXAD-[0-9]+$' THEN CONCAT('LZ-', SUBSTRING_INDEX(t.invoice, '-', -1))
      WHEN t.invoice REGEXP '^SP-' THEN CONCAT('SP-', SUBSTRING(t.invoice, 4))
      ELSE NULL
    END AS group_key
  FROM transactions t
  WHERE t.type = 2
    AND (
      t.invoice LIKE 'TT-%' OR t.invoice LIKE 'TP-%' OR t.invoice LIKE 'LZ-%'
      OR t.invoice LIKE 'SP-%' OR t.invoice REGEXP '^LXAD-[0-9]+$'
    )
SQL
        ).$tail.$limit.';';
    }
}