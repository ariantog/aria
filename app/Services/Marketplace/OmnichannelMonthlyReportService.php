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
     *     date_from: Carbon,
     *     date_to: Carbon,
     *     channel: string,
     *     warehouse_id: int,
     *     per_page: int,
     *     gudang_pindah: bool,
     *     order_ref: ?string,
     *     item_sku: ?string,
     *     status: list<string>,
     * }
     */
    public function parseFilters(Request $request): array
    {
        $tz = config('app.timezone');
        $now = Carbon::now($tz);
        $defaultFrom = $now->copy()->startOfMonth()->toDateString();
        $defaultTo = $now->copy()->endOfMonth()->toDateString();

        $dateFrom = $this->parseReportDate($request->query('date_from'), $defaultFrom)->startOfDay();
        $dateTo = $this->parseReportDate($request->query('date_to'), $defaultTo);
        if (is_string($request->query('date_to')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($request->query('date_to')))) {
            $dateTo = $dateTo->copy()->endOfDay();
        } else {
            $dateTo = $dateTo->copy()->endOfDay();
        }

        if ($dateFrom->gt($dateTo)) {
            [$dateFrom, $dateTo] = [$dateTo->copy()->startOfDay(), $dateFrom->copy()->endOfDay()];
        }

        $orderRef = trim((string) $request->query('order_ref', ''));
        $orderRef = $orderRef !== '' ? $orderRef : null;

        $itemSku = trim((string) $request->query('item_sku', ''));
        $itemSku = $itemSku !== '' ? $itemSku : null;

        $statusParam = $request->query('status', []);
        if (! is_array($statusParam)) {
            $statusParam = filled($statusParam) ? explode(',', (string) $statusParam) : [];
        }
        /** @var list<string> $status */
        $status = array_values(array_filter(array_map(
            static fn ($token) => strtolower(trim((string) $token)),
            $statusParam,
        )));

        $channel = strtolower(trim((string) $request->query('channel', 'all')));
        if (! in_array($channel, ['all', 'shopee', 'tiktok', 'tokopedia'], true)) {
            $channel = 'all';
        }

        $warehouseId = max(0, (int) $request->query('warehouse_id', 0));
        $perPage = min(max((int) $request->query('per_page', 25), 10), 100);
        $gudangPindahRaw = strtolower(trim((string) $request->query('gudang_pindah', '')));
        $gudangPindah = in_array($gudangPindahRaw, ['1', 'true', 'yes', 'on'], true);

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'channel' => $channel,
            'warehouse_id' => $warehouseId,
            'per_page' => $perPage,
            'gudang_pindah' => $gudangPindah,
            'order_ref' => $orderRef,
            'item_sku' => $itemSku,
            'status' => $status,
        ];
    }

    private function parseReportDate(mixed $value, string $fallback): Carbon
    {
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value))) {
            return Carbon::parse(trim($value), config('app.timezone'));
        }

        return Carbon::parse($fallback, config('app.timezone'));
    }

    /**
     * Same order scope as export-data (all ops buckets, marketplace order date window).
     *
     * @param  array<string, mixed>  $reportFilters
     * @return array<string, mixed>
     */
    public function inboxFilters(array $reportFilters): array
    {
        /** @var Carbon $dateFrom */
        $dateFrom = $reportFilters['date_from'];
        /** @var Carbon $dateTo */
        $dateTo = $reportFilters['date_to'];

        $payload = [
            'view' => 'orders',
            'date_from' => $dateFrom->toDateString(),
            'date_to' => $dateTo->toDateString(),
            'channel' => $reportFilters['channel'] ?? 'all',
            'warehouse_id' => (int) ($reportFilters['warehouse_id'] ?? 0),
            'ops_bucket' => MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
            'gudang_pindah' => ! empty($reportFilters['gudang_pindah']) ? '1' : '',
        ];

        if (filled($reportFilters['order_ref'] ?? null)) {
            $payload['order_ref'] = (string) $reportFilters['order_ref'];
        }
        if (filled($reportFilters['item_sku'] ?? null)) {
            $payload['item_sku'] = (string) $reportFilters['item_sku'];
        }
        if (! empty($reportFilters['status'])) {
            $payload['status'] = $reportFilters['status'];
        }

        $filterRequest = Request::create('/', 'GET', $payload);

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
    public function lineRowsForPaginator(?LengthAwarePaginator $orders, ?User $viewer, array $reportFilters = []): array
    {
        if ($orders === null || $orders->count() === 0) {
            return [];
        }

        $itemSku = filled($reportFilters['item_sku'] ?? null)
            ? (string) $reportFilters['item_sku']
            : null;

        return $this->export->displayRowsForOrders($orders->getCollection(), $viewer, $itemSku);
    }

    /**
     * @param  array<string, mixed>  $reportFilters
     */
    public function csvDownloadFilename(array $reportFilters): string
    {
        /** @var Carbon $dateFrom */
        $dateFrom = $reportFilters['date_from'];
        /** @var Carbon $dateTo */
        $dateTo = $reportFilters['date_to'];

        return 'omnichannel-monthly-report-'.$dateFrom->toDateString().'_'.$dateTo->toDateString().'.csv';
    }

    public function tableReady(): bool
    {
        return Schema::hasTable('marketplace_channel_orders');
    }
}