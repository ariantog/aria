<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceChannelOrder;
use App\Models\User;
use Carbon\Carbon;
use Generator;
use Illuminate\Database\Eloquent\Builder;

/**
 * CSV export for Current orders → Siap proses (unprocessed) warehouse picking.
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
     * @return Generator<int, array{0: string, 1: string, 2: string, 3: string}>
     */
    public function rows(array $filters, ?User $viewer = null): Generator
    {
        $filters['view'] = 'orders';
        $filters['ops_bucket'] = MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED;

        $query = $this->inboxQuery->ordersQuery($filters, $viewer);
        $this->stripPaginationFromQuery($query);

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

                $qty = (float) ($line['qty'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                yield [
                    $orderRef,
                    $sku,
                    $this->formatQty($qty),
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
        return 'laporan siap proses '.$this->filenameDateSuffix($filters).'.csv';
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

    private function formatQty(float $qty): string
    {
        if (abs($qty - round($qty)) < 0.0001) {
            return (string) (int) round($qty);
        }

        return rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
    }

    private function stripPaginationFromQuery(Builder $query): void
    {
        $query->getQuery()->limit = null;
        $query->getQuery()->offset = null;
    }
}