<?php

namespace App\Services\Marketplace;

use App\Models\Addrbook;
use App\Models\MarketplaceChannelOrder;
use App\Models\Transaction;
use App\Models\MarketplaceOrderShadow;
use App\Models\MarketplaceWebhookEvent;
use App\Models\User;
use App\Services\TikTokShop\TikTokShopOpenApiService;
use App\Support\SpreadsheetIdentifierCells;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CTS-style omnichannel order line export (sheet Data1) — one row per linked Aria SKU line.
 */
class OmnichannelOrderDataExport
{
    /** Skip PhpSpreadsheet column autosize above this many data rows (autosize is O(rows×cols) and causes gateway timeouts). */
    public const AUTOSIZE_MAX_DATA_ROWS = 500;

    private const ORDER_QUERY_CHUNK = 200;

    /** @var list<string> Columns for monthly report / CSV (subset of {@see HEADERS}). */
    public const REPORT_CSV_HEADERS = [
        'Tanggal',
        'No Pesanan',
        'REF',
        'SKU',
        'Channel',
        'Lokasi',
        'Kurir',
        'Status',
        'QTY',
        'Total baris',
        'Total invoice (setelah diskon)',
        'Gudang pindah',
        'Perpindahan gudang',
    ];

    /** @var list<string> */
    public const HEADERS = [
        'Tanggal',
        'No Pesanan',
        'REF',
        'SKU',
        'Channel',
        'Nama Toko',
        'Lokasi',
        'Pelanggan',
        'No Telp',
        'Kurir',
        'Status',
        'QTY',
        'Harga',
        'Diskon',
        'Pajak',
        'Diskon Lainnya',
        'Potongan Biaya',
        'Biaya Lainnya',
        'Ongkir',
        'Asuransi',
        'Total',
        'Grand Total',
    ];

    /** @var array<string, MarketplaceOrderShadow|null> */
    private array $shadowByOrderRef = [];

    /** @var array<string, string|null> */
    private array $shopNameByKey = [];

    /** @var array<int, string>|null */
    private ?array $warehouseOptionsForViewer = null;

    /** @var array<string, int>|null */
    private ?array $shopRefToWarehouseMapCached = null;

    /** @var array<int, string> */
    private array $warehouseNameById = [];

    /** @var array<string, CarbonInterface> */
    private array $ariaFirstReceivedCache = [];

    public function __construct(
        private MarketplaceWebhookInboxQuery $inboxQuery,
        private OmnichannelPostSellLineResolver $lineResolver,
        private OmnichannelPostSellItemMatcher $itemMatcher,
        private MarketplaceSellPostGuard $sellPostGuard,
        private OmnichannelPostSellPlatformTotalResolver $platformTotalResolver,
        private OmnichannelOrderDataExportFinancialBuilder $financialBuilder,
        private OmnichannelOrderDataExportStatusMapper $statusMapper,
        private MarketplaceWebhookShopWarehouseResolver $shopResolver,
        private OmnichannelUserWarehouseScope $warehouseScope,
        private MarketplaceShippingAgentResolver $shippingAgentResolver,
        private MarketplaceChannelOrderWarehouseRelocation $warehouseRelocation,
        private OmnichannelReceivedTimes $receivedTimes,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return Generator<int, list<mixed>>
     */
    public function rows(array $filters, ?User $viewer = null): Generator
    {
        foreach ($this->sortedOrderChunksForExport($filters, $viewer) as $buffer) {
            yield from $this->yieldRowsForOrderBuffer($buffer, $viewer);
        }
    }

    /**
     * @param  list<MarketplaceChannelOrder>  $orders
     * @return Generator<int, list<mixed>>
     */
    private function yieldRowsForOrderBuffer(array $orders, ?User $viewer): Generator
    {
        $this->primeAriaFirstReceivedCache($orders);

        foreach ($orders as $order) {
            $this->primeShadowForOrder($order);
            foreach ($this->rowsForOrder($order, $viewer) as $row) {
                yield $row;
            }
        }
    }

    public static function shouldAutoSizeColumnDimensions(int $dataRowCount): bool
    {
        return $dataRowCount <= self::AUTOSIZE_MAX_DATA_ROWS;
    }

    /**
     * @param  iterable<int, MarketplaceChannelOrder>  $orders
     * @return list<array<string, mixed>>
     */
    public function displayRowsForOrders(iterable $orders, ?User $viewer = null, ?string $itemSkuFilter = null): array
    {
        $out = [];
        foreach ($orders as $order) {
            $this->primeShadowForOrder($order);
            $lineIndex = 0;
            foreach ($this->rowsForOrder($order, $viewer, $itemSkuFilter) as $row) {
                $invoiceFinalPaid = $this->invoiceFinalPaidForExportLine($order, $row, $lineIndex);
                $out[] = $this->mapNumericRowToDisplay($row, $order, $invoiceFinalPaid);
                $lineIndex++;
            }
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $row
     * @return list<mixed>
     */
    public function mapNumericRowToReportCsv(array $row, mixed $invoiceFinalPaid = null): array
    {
        $tanggal = $row[0] instanceof CarbonInterface
            ? $this->formatExportTanggal($row[0])
            : (string) $row[0];

        $invoiceTotalCell = '';
        if ($invoiceFinalPaid !== null && is_numeric($invoiceFinalPaid)) {
            $invoiceTotalCell = $invoiceFinalPaid;
        }

        return [
            $tanggal,
            SpreadsheetIdentifierCells::csvExcelSafeIdentifier($row[1]),
            SpreadsheetIdentifierCells::csvExcelSafeIdentifier($row[2]),
            SpreadsheetIdentifierCells::csvExcelSafeIdentifier($row[3]),
            $row[4],
            $row[6],
            $row[9],
            $row[10],
            $row[11],
            $row[19],
            $invoiceTotalCell,
        ];
    }

    /**
     * @param  list<mixed>  $row
     * @return list<mixed>
     */
    public function mapNumericRowToMonthlyReportCsv(
        array $row,
        MarketplaceChannelOrder $order,
        mixed $invoiceFinalPaid = null,
    ): array {
        $summary = $this->warehouseRelocation->reportSummaryForOrder($order);

        return array_merge($this->mapNumericRowToReportCsv($row, $invoiceFinalPaid), [
            $summary['yes'] ? 'Ya' : 'Tidak',
            $summary['detail'] ?? '',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Generator<int, list<mixed>>
     */
    public function monthlyReportCsvRows(array $filters, ?User $viewer = null): Generator
    {
        $itemSkuFilter = filled($filters['item_sku'] ?? null)
            ? trim((string) $filters['item_sku'])
            : null;

        foreach ($this->sortedOrderChunksForExport($filters, $viewer) as $buffer) {
            $this->primeAriaFirstReceivedCache($buffer);
            foreach ($buffer as $order) {
                $this->primeShadowForOrder($order);
                $lineIndex = 0;
                foreach ($this->rowsForOrder($order, $viewer, $itemSkuFilter) as $row) {
                    $invoiceFinalPaid = $this->invoiceFinalPaidForExportLine($order, $row, $lineIndex);
                    yield $this->mapNumericRowToMonthlyReportCsv($row, $order, $invoiceFinalPaid);
                    $lineIndex++;
                }
            }
        }
    }

    /**
     * @param  list<mixed>  $row
     * @return array<string, mixed>
     */
    private function mapNumericRowToDisplay(array $row, MarketplaceChannelOrder $order, mixed $invoiceFinalPaid): array
    {
        $tanggal = $row[0] instanceof Carbon ? $row[0] : Carbon::parse($row[0]);
        $relocation = $this->warehouseRelocation->reportSummaryForOrder($order);

        return [
            'ordered_at' => $tanggal,
            'invoice' => (string) $row[1],
            'order_ref' => (string) $row[2],
            'sku' => (string) $row[3],
            'channel' => (string) $row[4],
            'channel_slug' => strtolower((string) $order->channel),
            'commerce_platform' => $order->commerce_platform,
            'gudang' => (string) $row[6],
            'kurir' => $this->resolveKurirForOrder($order),
            'status' => (string) $row[10],
            'qty' => $row[11],
            'line_total' => $row[19],
            'invoice_final_paid' => is_numeric($invoiceFinalPaid) ? (float) $invoiceFinalPaid : null,
            'gudang_pindah' => $relocation['yes'],
            'gudang_pindah_detail' => $relocation['detail'],
        ];
    }

    /**
     * Order-level payable after discounts — shown on the first exported line row only (UI + CSV).
     *
     * @param  list<mixed>  $row
     */
    private function invoiceFinalPaidForExportLine(
        MarketplaceChannelOrder $order,
        array $row,
        int $lineIndex,
    ): ?float {
        if ($lineIndex > 0) {
            return null;
        }

        $marketplaceGrand = is_numeric($row[21] ?? null) ? (float) $row[21] : 0.0;

        return $this->resolveOrderInvoiceFinalPaid($order, $marketplaceGrand);
    }

    private function resolveOrderInvoiceFinalPaid(MarketplaceChannelOrder $order, float $marketplaceGrand): float
    {
        $postedId = $this->sellPostGuard->verifiedPostedSellTransactionId($order);
        if ($postedId !== null) {
            $total = Transaction::query()->whereKey($postedId)->value('total');
            if ($total !== null) {
                return abs((float) $total);
            }
        }

        $invoice = $this->sellPostGuard->resolveExistingSellInvoice($order);
        if ($invoice !== null) {
            $total = Transaction::query()
                ->where('type', Transaction::TYPE_SELL)
                ->where('invoice', $invoice)
                ->value('total');
            if ($total !== null) {
                return abs((float) $total);
            }
        }

        return $marketplaceGrand;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function download(array $filters, ?User $viewer = null): StreamedResponse
    {
        $filename = $this->downloadFilename($filters);

        return new StreamedResponse(function () use ($filters, $viewer): void {
            set_time_limit(0);

            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Data1');
            $sheet->fromArray(self::HEADERS, null, 'A1');
            $lastCol = 'V';
            $sheet->getStyle('A1:'.$lastCol.'1')->getFont()->setBold(true);

            $rowNum = 2;
            $dataRowCount = 0;
            foreach ($this->rows($filters, $viewer) as $row) {
                $this->writeSpreadsheetDataRow($sheet, $rowNum, $row);
                $rowNum++;
                $dataRowCount++;
            }

            if (self::shouldAutoSizeColumnDimensions($dataRowCount)) {
                foreach (range('A', $lastCol) as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }
            } else {
                $this->applyDefaultColumnWidths($sheet, $lastCol);
            }

            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    private function applyDefaultColumnWidths(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $lastCol): void
    {
        $widths = [
            'A' => 18,
            'B' => 16,
            'C' => 14,
            'D' => 22,
            'E' => 14,
            'F' => 16,
            'G' => 16,
            'H' => 14,
            'I' => 14,
            'J' => 16,
            'K' => 12,
            'L' => 8,
            'M' => 12,
            'N' => 10,
            'O' => 10,
            'P' => 12,
            'Q' => 12,
            'R' => 12,
            'S' => 10,
            'T' => 10,
            'U' => 12,
            'V' => 14,
        ];

        foreach (range('A', $lastCol) as $col) {
            $dimension = $sheet->getColumnDimension($col);
            $dimension->setAutoSize(false);
            $dimension->setWidth($widths[$col] ?? 12);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function downloadFilename(array $filters): string
    {
        return 'CTS '.$this->filenameDateSuffix($filters).'.xlsx';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function filenameDateSuffix(array $filters): string
    {
        $raw = filled($filters['date_to'] ?? null)
            ? (string) $filters['date_to']
            : (filled($filters['date_from'] ?? null)
                ? (string) $filters['date_from']
                : now()->toDateString());

        return Carbon::parse($raw)->format('md Hi');
    }

    /**
     * @return Generator<int, list<mixed>>
     */
    private function rowsForOrder(MarketplaceChannelOrder $order, ?User $viewer, ?string $itemSkuFilter = null): Generator
    {
        $channel = strtolower((string) $order->channel);
        $lines = $this->lineResolver->persistedLinesForOrder($order);
        if ($lines === []) {
            return;
        }

        $platformTotal = $this->platformTotalResolver->totalAmountForOrder($order, allowLiveMarketplaceApi: false);
        $shopeeRow = $this->shopeeOrderRowFor($order);
        $tiktokRow = $this->tiktokOrderRowFor($order);

        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $feeBundle = $this->financialBuilder->orderFeesFromShopeeRow($shopeeRow, $lines, $platformTotal);
        } else {
            $feeBundle = $this->financialBuilder->orderFeesFromTikTokRow($tiktokRow, $lines, $platformTotal);
        }

        $catalog = $feeBundle['_catalog'] ?? $this->financialBuilder->catalogLinesFromResolved($lines);
        unset($feeBundle['_catalog']);

        $moneyLines = $this->financialBuilder->allocateLines($catalog, $feeBundle);
        if ($moneyLines === []) {
            return;
        }

        $invoice = $this->sellPostGuard->resolveNativeInvoice($order);
        $tanggal = $this->formatExportTanggal($this->ariaFirstReceivedAtForOrder($order));
        $shopName = $this->shopNameForOrder($order);
        $lokasi = $this->warehouseLabelForOrder($order, $viewer);
        $buyer = $this->buyerNameFor($channel, $shopeeRow, $tiktokRow);
        $phone = $this->buyerPhoneFor($channel, $shopeeRow, $tiktokRow);
        $exportChannel = $this->exportChannelLabel($order);
        $status = $this->statusMapper->map($order);
        $kurir = $this->resolveKurirForOrder($order, $shopeeRow, $tiktokRow);

        foreach ($moneyLines as $index => $money) {
            $line = $catalog[$index] ?? null;
            if ($line === null) {
                continue;
            }

            $sku = $this->resolveAriaSku($channel, $line, $lines);
            if ($sku === '') {
                continue;
            }

            if ($itemSkuFilter !== null && $itemSkuFilter !== ''
                && ! str_contains(strtoupper($sku), strtoupper($itemSkuFilter))) {
                continue;
            }

            yield [
                $tanggal,
                $invoice,
                (string) $order->order_ref,
                $sku,
                $exportChannel,
                $shopName,
                $lokasi,
                $buyer,
                $phone,
                $kurir,
                $status,
                $money['qty'],
                $money['harga'],
                $money['diskon'],
                $money['pajak'],
                $money['diskon_lainnya'],
                $money['potongan_biaya'],
                $money['biaya_lainnya'],
                $money['ongkir'],
                $money['asuransi'],
                $money['total'],
                $money['grand_total'],
            ];
        }
    }

    /**
     * @param  array{sku: string, qty: float, unit_price: float, line_key: string}  $catalogLine
     * @param  list<array<string, mixed>>  $resolvedLines
     */
    private function resolveAriaSku(string $channel, array $catalogLine, array $resolvedLines): string
    {
        foreach ($resolvedLines as $candidate) {
            if (strtoupper((string) ($candidate['sku'] ?? '')) !== $catalogLine['sku']) {
                continue;
            }
            $matched = $this->itemMatcher->match($channel, [$candidate]);
            if ($matched['error'] === null && isset($matched['items'][0]['code'])) {
                return strtoupper(trim((string) $matched['items'][0]['code']));
            }
        }

        $matched = $this->itemMatcher->match($channel, [
            ['sku' => $catalogLine['sku'], 'qty' => $catalogLine['qty']],
        ]);
        if ($matched['error'] === null && isset($matched['items'][0]['code'])) {
            return strtoupper(trim((string) $matched['items'][0]['code']));
        }

        return $catalogLine['sku'];
    }

    private function exportChannelLabel(MarketplaceChannelOrder $order): string
    {
        $channel = strtolower((string) $order->channel);
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return 'SHOPEE';
        }

        $commerce = strtoupper(trim((string) ($order->commerce_platform ?? '')));
        if ($commerce === 'TOKOPEDIA') {
            if ($channel === MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
                return 'Shop | Tokopedia';
            }

            return 'TOKOPEDIA';
        }

        return 'TIKTOK';
    }

    private function shopNameForOrder(MarketplaceChannelOrder $order): string
    {
        $channel = strtolower((string) $order->channel);
        $shopRef = trim((string) ($order->shop_ref ?? ''));
        $key = $channel.'|'.$shopRef;
        if (array_key_exists($key, $this->shopNameByKey)) {
            return (string) ($this->shopNameByKey[$key] ?? '');
        }

        $name = '';
        if ($shopRef !== '' && Schema::hasTable('marketplace_warehouse_syncs')) {
            $row = \App\Models\MarketplaceWarehouseSync::query()
                ->where('channel', $channel)
                ->where('shop_ref', $shopRef)
                ->where('shop_name', '!=', '')
                ->orderByDesc('id')
                ->first(['shop_name']);
            if ($row !== null && filled($row->shop_name)) {
                $name = (string) $row->shop_name;
            }
        }

        $this->shopNameByKey[$key] = $name;

        return $name;
    }

    private function warehouseLabelForOrder(MarketplaceChannelOrder $order, ?User $viewer): string
    {
        $this->primeWarehouseResolverContext($viewer);
        $name = $this->shopResolver->warehouseNameForListRow(
            $order,
            $this->shopRefToWarehouseMapCached ?? [],
            $this->warehouseOptionsForViewer ?? [],
        );

        if ($name !== null && $name !== '') {
            return $name;
        }

        $warehouseId = (int) ($order->aria_warehouse_id ?? 0);
        if ($warehouseId > 0) {
            if (! array_key_exists($warehouseId, $this->warehouseNameById)) {
                $label = Addrbook::query()->whereKey($warehouseId)->value('name');
                $this->warehouseNameById[$warehouseId] = filled($label) ? (string) $label : '';
            }

            if ($this->warehouseNameById[$warehouseId] !== '') {
                return $this->warehouseNameById[$warehouseId];
            }
        }

        return '';
    }

    private function primeWarehouseResolverContext(?User $viewer): void
    {
        if ($this->warehouseOptionsForViewer !== null) {
            return;
        }

        $this->warehouseOptionsForViewer = $this->warehouseScope->filterWarehouseOptionsForUser(
            $this->shopResolver->warehouseOptions(),
            $viewer,
        );
        $this->shopRefToWarehouseMapCached = $this->shopResolver->shopRefToWarehouseMap();
    }

    /**
     * @param  array<string, mixed>|null  $shopeeRow
     * @param  array<string, mixed>|null  $tiktokRow
     */
    private function buyerNameFor(string $channel, ?array $shopeeRow, ?array $tiktokRow): string
    {
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && is_array($shopeeRow)) {
            $recipient = is_array($shopeeRow['recipient_address'] ?? null) ? $shopeeRow['recipient_address'] : [];
            $name = trim((string) ($recipient['name'] ?? $shopeeRow['buyer_username'] ?? ''));

            return $this->maskName($name);
        }

        if (is_array($tiktokRow)) {
            $recipient = is_array($tiktokRow['recipient_address'] ?? null) ? $tiktokRow['recipient_address'] : [];
            $name = trim((string) ($recipient['name'] ?? $recipient['full_name'] ?? ''));

            return $this->maskName($name);
        }

        return '';
    }

    /**
     * @param  array<string, mixed>|null  $shopeeRow
     * @param  array<string, mixed>|null  $tiktokRow
     */
    private function buyerPhoneFor(string $channel, ?array $shopeeRow, ?array $tiktokRow): string
    {
        $phone = '';
        if ($channel === MarketplaceWebhookRecorder::CHANNEL_SHOPEE && is_array($shopeeRow)) {
            $recipient = is_array($shopeeRow['recipient_address'] ?? null) ? $shopeeRow['recipient_address'] : [];
            $phone = trim((string) ($recipient['phone'] ?? ''));
        } elseif (is_array($tiktokRow)) {
            $recipient = is_array($tiktokRow['recipient_address'] ?? null) ? $tiktokRow['recipient_address'] : [];
            $phone = trim((string) ($recipient['phone_number'] ?? $recipient['phone'] ?? ''));
        }

        return $phone;
    }

    private function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) <= 2) {
            return $name;
        }

        if (preg_match('/\*+/', $name)) {
            return $name;
        }

        $first = mb_substr($name, 0, 1);
        $last = mb_substr($name, -1);

        return $first.str_repeat('*', max(1, mb_strlen($name) - 2)).$last;
    }

    /**
     * Kurir label shared by CTS export and monthly report — prefers marketplace detail over stored normalized agent.
     *
     * @param  array<string, mixed>|null  $shopeeRow
     * @param  array<string, mixed>|null  $tiktokRow
     */
    private function resolveKurirForOrder(
        MarketplaceChannelOrder $order,
        ?array $shopeeRow = null,
        ?array $tiktokRow = null,
    ): string {
        $this->primeShadowForOrder($order);
        $channel = strtolower((string) $order->channel);
        $shopeeRow ??= $this->shopeeOrderRowFor($order);
        $tiktokRow ??= $this->tiktokOrderRowFor($order);

        return $this->shippingAgentResolver->resolveKurirForExport(
            $channel,
            $shopeeRow,
            $tiktokRow,
            filled($order->shipping_agent ?? null) ? (string) $order->shipping_agent : null,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function shopeeOrderRowFor(MarketplaceChannelOrder $order): ?array
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            return null;
        }

        $shadow = $this->shadowForOrder((string) $order->order_ref);
        if ($shadow === null) {
            return null;
        }

        $row = $shadow->channel_payload['response']['order_list'][0] ?? null;

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tiktokOrderRowFor(MarketplaceChannelOrder $order): ?array
    {
        if (strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_TIKTOK) {
            return null;
        }

        if (! Schema::hasTable('marketplace_webhook_events')) {
            return null;
        }

        $events = MarketplaceWebhookEvent::query()
            ->where('channel', MarketplaceWebhookRecorder::CHANNEL_TIKTOK)
            ->where('order_ref', $order->order_ref)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(15)
            ->get();

        $openApi = app(TikTokShopOpenApiService::class);
        foreach ($events as $event) {
            if (! is_array($event->payload)) {
                continue;
            }
            $orderRow = $openApi->extractFirstOrder($event->payload);
            if (is_array($orderRow) && $orderRow !== []) {
                return $orderRow;
            }
        }

        return null;
    }

    private function primeShadowForOrder(MarketplaceChannelOrder $order): void
    {
        $ref = trim((string) $order->order_ref);
        if ($ref === '' || isset($this->shadowByOrderRef[$ref])) {
            return;
        }

        if (! Schema::hasTable('marketplace_order_shadows')
            || strtolower((string) $order->channel) !== MarketplaceWebhookRecorder::CHANNEL_SHOPEE) {
            $this->shadowByOrderRef[$ref] = null;

            return;
        }

        $this->shadowByOrderRef[$ref] = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->where('external_order_sn', $ref)
            ->first();
    }

    private function shadowForOrder(string $orderRef): ?MarketplaceOrderShadow
    {
        return $this->shadowByOrderRef[$orderRef] ?? null;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<MarketplaceChannelOrder>
     */
    private function prepareOrdersExportQuery(array $filters, ?User $viewer): Builder
    {
        $query = $this->inboxQuery->ordersQuery($filters, $viewer);
        $this->stripPaginationFromQuery($query);
        // lazyById chunks on id; list sort (ops-bucket priority, last_event_at) would skip lower-id rows.
        $query->reorder('id');

        return $query;
    }

    /**
     * MOR / CTS exports: newest Tanggal (Aria first received) first, same as maintainer sample files.
     *
     * @return list<int>
     */
    private function exportOrderIdsSortedByTanggalDesc(array $filters, ?User $viewer): array
    {
        $query = $this->inboxQuery->ordersQuery($filters, $viewer);
        $this->stripPaginationFromQuery($query);

        $table = $query->getModel()->getTable();
        $idColumn = $table.'.id';

        $query->reorder()
            ->orderByDesc($table.'.first_received_at')
            ->orderByDesc($table.'.last_event_at')
            ->orderByDesc($idColumn);

        return $query->pluck($idColumn)->all();
    }

    /**
     * @return Generator<int, list<MarketplaceChannelOrder>>
     */
    private function sortedOrderChunksForExport(array $filters, ?User $viewer): Generator
    {
        $ids = $this->exportOrderIdsSortedByTanggalDesc($filters, $viewer);
        if ($ids === []) {
            return;
        }

        foreach (array_chunk($ids, self::ORDER_QUERY_CHUNK) as $idChunk) {
            $query = $this->inboxQuery->ordersQuery($filters, $viewer);
            $this->stripPaginationFromQuery($query);

            $idColumn = $query->getModel()->getQualifiedKeyName();
            $query->whereIn($idColumn, $idChunk);

            /** @var array<int, MarketplaceChannelOrder> $byId */
            $byId = $query->get()->keyBy('id')->all();

            $buffer = [];
            foreach ($idChunk as $id) {
                if (isset($byId[$id])) {
                    $buffer[] = $byId[$id];
                }
            }

            if ($buffer !== []) {
                yield $buffer;
            }
        }
    }

    private function stripPaginationFromQuery(Builder $query): void
    {
        $query->getQuery()->limit = null;
        $query->getQuery()->offset = null;
    }

    private function orderCacheKey(MarketplaceChannelOrder $order): string
    {
        return strtolower(trim((string) $order->channel)).'|'.trim((string) $order->order_ref);
    }

    /**
     * @param  list<MarketplaceChannelOrder>  $orders
     */
    private function primeAriaFirstReceivedCache(array $orders): void
    {
        $missing = [];
        foreach ($orders as $order) {
            $key = $this->orderCacheKey($order);
            if (! isset($this->ariaFirstReceivedCache[$key])) {
                $missing[] = $order;
            }
        }

        if ($missing === []) {
            return;
        }

        foreach ($this->receivedTimes->earliestAriaReceivedAtForChannelOrders($missing) as $key => $at) {
            $this->ariaFirstReceivedCache[$key] = $at;
        }
    }

    private function ariaFirstReceivedAtForOrder(MarketplaceChannelOrder $order): CarbonInterface
    {
        $key = $this->orderCacheKey($order);
        if (! isset($this->ariaFirstReceivedCache[$key])) {
            $this->primeAriaFirstReceivedCache([$order]);
        }

        if (isset($this->ariaFirstReceivedCache[$key])) {
            return $this->ariaFirstReceivedCache[$key];
        }

        foreach ([$order->first_received_at, $order->last_event_at] as $moment) {
            if ($moment !== null) {
                return Carbon::parse($moment);
            }
        }

        return now();
    }

    private function formatExportTanggal(CarbonInterface $moment): string
    {
        return $moment->copy()->timezone(OmnichannelReceivedTimes::TZ)->format('d.m.Y H:i');
    }

    /**
     * @param  list<mixed>  $row
     */
    private function writeSpreadsheetDataRow(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $rowNum, array $row): void
    {
        $textColumnIndexes = [0, 1, 2, 3, 8];

        foreach ($row as $index => $value) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $coordinate = $column.$rowNum;

            if (in_array($index, $textColumnIndexes, true)) {
                SpreadsheetIdentifierCells::setText($sheet, $coordinate, $value);

                continue;
            }

            if (is_int($value) || is_float($value)) {
                $sheet->setCellValue($coordinate, $value);

                continue;
            }

            $sheet->setCellValue($coordinate, $value);
        }
    }
}
