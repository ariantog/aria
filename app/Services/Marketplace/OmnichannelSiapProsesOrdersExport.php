<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Carbon\Carbon;
use Generator;
use Illuminate\Database\Eloquent\Builder;

/**
 * CSV export for Current orders list (same filters as visible table, all matching rows).
 */
class OmnichannelSiapProsesOrdersExport
{
    public const CSV_HEADERS = ['No Pesanan', 'SKU', 'Qty', 'EXPEDISI'];

    public function __construct(
        private MarketplaceWebhookInboxQuery $inboxQuery,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
    ) {}

    /**
     * @param  array<string, mixed>  $filters  Parsed inbox filters (view, dates, channel, …).
     * @return Generator<int, array{0: string, 1: string, 2: int, 3: string}>
     */
    public function rows(array $filters, ?User $viewer = null): Generator
    {
        $query = $this->inboxQuery->ordersQuery($filters, $viewer);
        $this->stripPaginationFromQuery($query);
        // lazyById chunks on id; list sort (ops priority, last_event_at) would skip lower-id rows.
        $query->reorder('id');

        /** @var MarketplaceChannelOrder $order */
        foreach ($query->lazyById(100, 'id') as $order) {
            $expedisi = trim((string) ($order->shipping_agent ?? ''));
            $channel = strtolower((string) $order->channel);
            $orderRef = (string) $order->order_ref;

            foreach ($this->lineResolver->linesForOrder($order) as $line) {
                $sku = $this->resolveAriaSku($channel, $line);
                if ($sku === '') {
                    continue;
                }

                $qty = $this->exportQty($line['qty'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                yield [
                    $orderRef,
                    $sku,
                    $qty,
                    $expedisi,
                ];
            }
        }
    }

    /**
     * Filename suffix DDMMYY from date_to, else date_from, else today.
     *
     * @param  array<string, mixed>  $filters
     */
    public function filenameDateSuffix(array $filters): string
    {
        $raw = filled($filters['date_to'] ?? null)
            ? (string) $filters['date_to']
            : (filled($filters['date_from'] ?? null)
                ? (string) $filters['date_from']
                : now()->toDateString());

        return Carbon::parse($raw)->format('dmy');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function downloadFilename(array $filters): string
    {
        return 'laporan pesanan '.$this->filenameDateSuffix($filters).'.csv';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function resolveAriaSku(string $channel, array $line): string
    {
        $matched = $this->itemMatcher->match($channel, [$line]);
        if ($matched['error'] === null && isset($matched['items'][0]['code'])) {
            return strtoupper(trim((string) $matched['items'][0]['code']));
        }

        return strtoupper(trim((string) ($line['sku'] ?? '')));
    }

    /**
     * Whole-unit qty for warehouse CSV (Excel must read column as number, not text).
     */
    public function exportQty(mixed $qty): int
    {
        return max(0, (int) round((float) $qty));
    }

    /**
     * @param  array{0: string, 1: string, 2: int, 3: string}  $row
     */
    public function formatCsvLine(array $row): string
    {
        return $row[0].','.$row[1].','.$row[2].','.$row[3];
    }

    private function stripPaginationFromQuery(Builder $query): void
    {
        $query->getQuery()->limit = null;
        $query->getQuery()->offset = null;
    }

}