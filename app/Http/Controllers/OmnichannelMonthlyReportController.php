<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Services\Marketplace\MarketplaceWebhookShopWarehouseResolver;
use App\Services\Marketplace\OmnichannelMonthlyReportService;
use App\Services\Marketplace\OmnichannelOrderDataExport;
use App\Services\Marketplace\OmnichannelUserWarehouseScope;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OmnichannelMonthlyReportController extends Controller
{
    public function index(
        Request $request,
        OmnichannelMonthlyReportService $report,
        MarketplaceWebhookShopWarehouseResolver $shopResolver,
        OmnichannelUserWarehouseScope $warehouseScope,
    ): View {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $filters = $report->parseFilters($request);
        $viewer = $request->user();
        $tableReady = $report->tableReady();

        $warehouseOptions = $warehouseScope->filterWarehouseOptionsForUser(
            $shopResolver->warehouseOptions(),
            $viewer,
        );

        $orders = $tableReady ? $report->paginatedOrders($filters, $viewer) : null;
        $lineRows = $report->lineRowsForPaginator($orders, $viewer);

        return view('omnichannel.monthly-report', [
            'filters' => $filters,
            'tableReady' => $tableReady,
            'warehouseOptions' => $warehouseOptions,
            'orders' => $orders,
            'lineRows' => $lineRows,
        ]);
    }

    public function download(
        Request $request,
        OmnichannelMonthlyReportService $report,
        OmnichannelOrderDataExport $export,
    ): StreamedResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! $report->tableReady()) {
            abort(404);
        }

        $filters = $report->parseFilters($request);
        $inboxFilters = $report->inboxFilters($filters);
        $filename = $report->csvDownloadFilename($filters);

        return response()->streamDownload(function () use ($export, $inboxFilters, $request) {
            $out = fopen('php://output', 'w');
            fputcsv($out, OmnichannelOrderDataExport::REPORT_CSV_HEADERS);

            foreach ($export->rows($inboxFilters, $request->user()) as $row) {
                fputcsv($out, $export->mapNumericRowToReportCsv($row));
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}