<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Models\ShopeeStock;
use App\Models\TikTokShop;
use App\Services\Marketplace\ItemMultiLinkedSkusReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OmnichannelItemMultiLinksController extends Controller
{
    public function index(Request $request, ItemMultiLinkedSkusReportService $report): View
    {
        $this->authorizePage();

        $filters = $report->normalizeFilters([
            'channel' => $request->query('channel'),
            'min_links' => $request->query('min_links'),
            'q' => $request->query('q', ''),
        ]);

        return view('omnichannel.item-multi-links', [
            'items' => $report->paginate($filters, 50),
            'filters' => $filters,
            'tableReady' => $report->tableReady(),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    protected function authorizePage(): void
    {
        abort_unless(Gate::any([
            Omnichannel::getPermissions()['view'],
            ShopeeStock::getPermissions()['sync'],
            TikTokShop::getPermissions()['item_link'],
        ]), 403);
    }
}