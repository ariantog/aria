<?php

namespace App\Console\Commands;

use App\Services\Marketplace\OmnichannelDuplicateSellAuditService;
use Illuminate\Console\Command;

/**
 * TEMPORARY maintainer audit: duplicate SELL transactions for the same marketplace order (native + Jubelio cutover).
 * Read-only — does not delete or fix rows. Remove this command after prod duplicate cleanup.
 */
class OmnichannelAuditDuplicateSellsCommand extends Command
{
    protected $signature = 'omnichannel:audit-duplicate-sells
                            {--since= : transactions.date / posted_at lower bound (Y-m-d); omit only for full-history scan (heaviest on prod)}
                            {--limit=50 : Max duplicate groups to list}
                            {--json : JSON output}
                            {--print-sql : Echo read-only MySQL query for production paste (no writes)}';

    protected $description = 'TEMPORARY: audit duplicate marketplace SELL invoices (native vs Jubelio / double post). Read-only. Prefer --since= cutover (e.g. 2025-01-01).';

    public function handle(OmnichannelDuplicateSellAuditService $audit): int
    {
        $since = $this->option('since') !== null ? trim((string) $this->option('since')) : null;
        $limit = max(1, (int) $this->option('limit'));

        if ($this->option('print-sql')) {
            $this->line($audit->readOnlyMysqlDuplicateQuery($since, $limit));

            return self::SUCCESS;
        }

        $scan = $audit->scanDuplicateGroups($since);
        $groups = $scan['groups'];
        $scanned = $scan['scanned'];

        $groupKeys = array_keys($groups);
        usort($groupKeys, function (string $a, string $b) use ($groups): int {
            $cmp = count($groups[$b]) <=> count($groups[$a]);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($a, $b);
        });
        $groupKeys = array_slice($groupKeys, 0, $limit);

        $crossCheck = $audit->channelOrderCrossCheck($since, $limit);

        if ($this->option('json')) {
            $payload = [
                'since' => $since,
                'duplicate_groups' => array_map(
                    fn (string $key) => [
                        'group_key' => $key,
                        'transactions' => $groups[$key],
                    ],
                    $groupKeys,
                ),
                'channel_order_cross_check' => $crossCheck,
                'scanned_sell_rows' => $scanned,
                'duplicate_group_count' => count($groups),
            ];
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Scanned %d marketplace-pattern SELL rows; %d duplicate group(s) (showing up to %d).',
            $scanned,
            count($groups),
            $limit,
        ));

        if ($since !== null && $since !== '') {
            $this->line("Date filter: date >= {$since}");
        }

        $tableRows = [];
        foreach ($groupKeys as $key) {
            foreach ($groups[$key] as $member) {
                $tableRows[] = [
                    $key,
                    $member['id'],
                    $member['invoice'],
                    $member['date'] ?? '—',
                    $member['submit_type'] ?? '—',
                    $member['submit_label'],
                    $member['total'],
                    $member['sender_id'] ?? '—',
                    $member['receiver_id'] ?? '—',
                ];
            }
        }

        if ($tableRows === []) {
            $this->line('No duplicate groups found.');
        } else {
            $this->table(
                [
                    'group_key',
                    'txn_id',
                    'invoice',
                    'date',
                    'submit_type',
                    'submit_label',
                    'total',
                    'sender_id',
                    'receiver_id',
                ],
                $tableRows,
            );
        }

        if ($crossCheck !== []) {
            $this->newLine();
            $this->info('marketplace_channel_orders cross-check (posted_transaction_id + another SELL in same group):');
            $this->table(
                ['channel', 'order_ref', 'group_key', 'posted_txn', 'other_txn_ids', 'expected_invoice'],
                array_map(fn (array $row) => [
                    $row['channel'],
                    $row['order_ref'],
                    $row['group_key'],
                    $row['posted_transaction_id'],
                    implode(',', $row['other_transaction_ids']),
                    $row['expected_sell_invoice'] ?? '—',
                ], $crossCheck),
            );
        }

        return self::SUCCESS;
    }
}