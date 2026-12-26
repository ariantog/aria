<?php

namespace App\Services\Marketplace;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class OmnichannelMonthlyReportService
{
    public function __construct(
        private MarketplaceWebhookInboxQuery $inboxQuery,
        private OmnichannelOrderDataExport $export,
    ) {}

    /**
     * @return array{
     *     year_month: string,
     *     channel: string,
     *     warehouse_id: int,
     *     per_page: int,
     *     gudang_pindah: bool,
     *     month_start: Carbon,
     *     month_end: Carbon,
     * }
     */
    public function parseFilters(Request $request): array
    {
        $yearMonth = trim((string) $request->query('year_month', now()->format('Y-m')));
        if (! preg_match('/^(\d{4})-(\d{2})$/', $yearMonth, $matches)) {
            $yearMonth = now()->format('Y-m');
            $matches = [];
            preg_match('/^(\d{4})-(\d{2})$/', $yearMonth, $matches);
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        if ($month < 1 || $month > 12) {
            $yearMonth = now()->format('Y-m');
            $year = (int) now()->format('Y');
            $month = (int) now()->format('m');
        }

        $monthStart = Carbon::create($year, $month, 1, 0, 0, 0, config('app.timezone'))->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();

        $channel = strtolower(trim((string) $request->query('channel', 'all')));
        if (! in_array($channel, ['all', 'shopee', 'tiktok', 'tokopedia'], true)) {
            $channel = 'all';
        }

        $warehouseId = max(0, (int) $request->query('warehouse_id', 0));
        $perPage = min(max((int) $request->query('per_page', 25), 10), 100);
        $gudangPindahRaw = strtolower(trim((string) $request->query('gudang_pindah', '')));
        $gudangPindah = in_array($gudangPindahRaw, ['1', 'true', 'yes', 'on'], true);

        return [
            'year_month' => sprintf('%04d-%02d', $year, $month),
            'channel' => $channel,
            'warehouse_id' => $warehouseId,
            'per_page' => $perPage,
            'gudang_pindah' => $gudangPindah,
            'month_start' => $monthStart,
            'month_end' => $monthEnd,
        ];
    }

    /**
     * Same order scope as export-data (all ops buckets, marketplace order date window).
     *
     * @param  array<string, mixed>  $reportFilters
     * @return array<string, mixed>
     */
    public function inboxFilters(array $reportFilters): array
    {
        /** @var Carbon $monthStart */
        $monthStart = $reportFilters['month_start'];
        /** @var Carbon $monthEnd */
        $monthEnd = $reportFilters['month_end'];

        $filterRequest = Request::create('/', 'GET', [
            'view' => 'orders',
            'date_from' => $monthStart->toDateString(),
            'date_to' => $monthEnd->toDateString(),
            'channel' => $reportFilters['channel'] ?? 'all',
            'warehouse_id' => (int) ($reportFilters['warehouse_id'] ?? 0),
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
            'gudang_pindah' => ! empty($reportFilters['gudang_pindah']) ? '1' : '',
        ]);

        return $this->inboxQuery->parseFilters($filterRequest);
    }

    /**
     * @param  array<string, mixed>  $reportFilters
     */
    public function paginatedOrders(array $reportFilters, ?User $viewer): ?LengthAwarePaginator
    {
        if (! Schema::hasTable('marketplace_channel_orders')) {
            return null;
        }

        $inbox = $this->inboxFilters($reportFilters);
        $perPage = (int) ($reportFilters['per_page'] ?? 25);

        return $this->inboxQuery
            ->ordersQuery($inbox, $viewer)
            ->reorder()
            ->orderByDesc('first_received_at')
            ->orderByDesc('last_event_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $reportFilters
     * @return list<array<string, mixed>>
     */
    public function lineRowsForPaginator(?LengthAwarePaginator $orders, ?User $viewer): array
    {
        if ($orders === null || $orders->count() === 0) {
            return [];
        }

        return $this->export->displayRowsForOrders($orders->getCollection(), $viewer);
    }

    /**
     * @param  array<string, mixed>  $reportFilters
     */
    public function csvDownloadFilename(array $reportFilters): string
    {
        $yearMonth = (string) ($reportFilters['year_month'] ?? now()->format('Y-m'));

        return 'omnichannel-monthly-report-'.$yearMonth.'.csv';
    }

    public function tableReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders');
    }
}