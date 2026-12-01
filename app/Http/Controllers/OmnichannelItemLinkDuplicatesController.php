<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Models\ShopeeStock;
use App\Models\TikTokShop;
use App\Models\Item;
use App\Services\Marketplace\MarketplaceLinkDuplicateReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

class OmnichannelItemLinkDuplicatesController extends Controller
{
    public function index(MarketplaceLinkDuplicateReportService $report): View
    {
        $this->authorizePage();

        $grouped = $report->groupedDuplicates();
        $totalGroups = count($grouped['shopee']) + count($grouped['tiktok']) + count($grouped['jubelio']);

        return view('omnichannel.item-link-duplicates', [
            'grouped' => $grouped,
            'totalGroups' => $totalGroups,
            'canClearLinks' => Gate::check(Item::getPermissions()['edit']),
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