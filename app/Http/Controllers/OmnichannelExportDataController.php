<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Services\Marketplace\MarketplaceChannelOrderOpsBucket;
use App\Services\Marketplace\MarketplaceWebhookInboxQuery;
use App\Services\Marketplace\MarketplaceWebhookShopWarehouseResolver;
use App\Services\Marketplace\OmnichannelOrderDataExport;
use App\Services\Marketplace\OmnichannelOrdersListStatusFilter;
use App\Services\Marketplace\OmnichannelUserWarehouseScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OmnichannelExportDataController extends Controller
{
    public function index(
        Request $request,
        MarketplaceWebhookShopWarehouseResolver $shopResolver,
        OmnichannelUserWarehouseScope $warehouseScope,
        MarketplaceWebhookInboxQuery $inboxQuery,
    ): View {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $filters = $this->exportFilters($request, $inboxQuery);
        $viewer = $request->user();

        $warehouseOptions = $warehouseScope->filterWarehouseOptionsForUser(
            $shopResolver->warehouseOptions(),
            $viewer,
        );

        $statusOptions = OmnichannelOrdersListStatusFilter::filterSelectOptions();

        return view('omnichannel.export-data', [
            'filters' => $filters,
            'warehouseOptions' => $warehouseOptions,
            'statusOptions' => $statusOptions,
            'ordersTableExists' => Schema::hasTable('marketplace_channel_orders'),
        ]);
    }

    public function download(
        Request $request,
        MarketplaceWebhookInboxQuery $inboxQuery,
        OmnichannelOrderDataExport $export,
    ): StreamedResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        if (! Schema::hasTable('marketplace_channel_orders')) {
            abort(404);
        }

        $request->validate([
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
        ]);

        $filters = $this->exportFilters($request, $inboxQuery);

        return $export->download($filters, $request->user());
    }

    /**
     * @return array<string, mixed>
     */
    private function exportFilters(Request $request, MarketplaceWebhookInboxQuery $inboxQuery): array
    {
        $query = array_merge($request->query(), [
            'view' => 'orders',
            'warehouse_id' => max(0, (int) $request->query('warehouse_id', 0)),
            'ops_bucket' => $request->query->has('ops_bucket')
                ? (string) $request->query('ops_bucket')
                : MarketplaceChannelOrderOpsBucket::BUCKET_ALL,
        ]);

        $filterRequest = Request::create('/', 'GET', $query);

        return $inboxQuery->parseFilters($filterRequest);
    }
}