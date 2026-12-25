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
        private ItemMarketplaceLinkResolver $marketplaceLinkResolver,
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
            $orderRef = (string) $order->order_ref;

            foreach ($this->aggregatedSkuQtyRowsForOrder($order) as $row) {
                yield [
                    $orderRef,
                    $row['sku'],
                    $row['qty'],
                    $expedisi,
                ];
            }
        }
    }

    /**
     * DB/shadow lines only (no live marketplace API). Rolls up to one CSV row per resolved Aria SKU:
     * sum qty across distinct marketplace catalog signatures, max when the same signature repeats.
     *
     * @return list<array{sku: string, qty: int}>
     */
    public function aggregatedSkuQtyRowsForOrder(MarketplaceChannelOrder $order): array
    {
        $channel = strtolower((string) $order->channel);
        $shopRef = filled($order->shop_ref) ? (string) $order->shop_ref : null;
        /** @var array<string, array<string, int>> $qtyBySkuThenSignature */
        $qtyBySkuThenSignature = [];

        foreach ($this->lineResolver->persistedLinesForOrder($order) as $line) {
            $sku = $this->resolveAriaSku($channel, $line, $shopRef);
            if ($sku === '') {
                continue;
            }

            $qty = $this->exportQty($line['qty'] ?? 0);
            if ($qty <= 0) {
                continue;
            }

            $signature = $this->exportLineCatalogSignature($channel, $line);
            $qtyBySkuThenSignature[$sku][$signature] = max(
                $qtyBySkuThenSignature[$sku][$signature] ?? 0,
                $qty,
            );
        }

        $rows = [];
        foreach ($qtyBySkuThenSignature as $sku => $signatureQtys) {
            $rows[] = [
                'sku' => $sku,
                'qty' => (int) array_sum($signatureQtys),
            ];
        }

        usort($rows, fn (array $a, array $b) => strcmp($a['sku'], $b['sku']));

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function exportLineCatalogSignature(string $channel, array $line): string
    {
        if ($channel === 'tiktok') {
            $productId = trim((string) ($line['tiktok_shop_product_id'] ?? ''));
            $skuId = trim((string) ($line['tiktok_shop_sku_id'] ?? ''));
            if ($productId !== '' && $skuId !== '') {
                return 'tt:'.$productId.':'.$skuId;
            }
        }

        if ($channel === 'shopee') {
            $itemId = (int) ($line['shopee_item_id'] ?? 0);
            $modelId = (int) ($line['shopee_model_id'] ?? 0);
            if ($itemId > 0 && $modelId > 0) {
                return 'sp:'.$itemId.':'.$modelId;
            }
        }

        return 'sku:'.strtoupper(trim((string) ($line['sku'] ?? '')));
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
    private function resolveAriaSku(string $channel, array $line, ?string $shopRef = null): string
    {
        $matched = $this->itemMatcher->match($channel, [$line], $shopRef);
        if ($matched['error'] === null && isset($matched['items'][0]['code'])) {
            return strtoupper(trim((string) $matched['items'][0]['code']));
        }

        $linked = $this->marketplaceLinkResolver->resolveItemForLine($channel, $line, $shopRef ?? '');
        if ($linked !== null) {
            return strtoupper(trim((string) $linked->code));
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
