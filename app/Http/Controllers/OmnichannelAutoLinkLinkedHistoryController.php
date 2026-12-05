<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Models\ShopeeStock;
use App\Models\TikTokShop;
use App\Services\Marketplace\MarketplaceAutoLinkLinkedHistoryService;
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OmnichannelAutoLinkLinkedHistoryController extends Controller
{
    public function index(Request $request, MarketplaceAutoLinkLinkedHistoryService $service): View
    {
        $this->authorizePage();

        $channel = $service->normalizeChannel($request->query('channel'));

        return view('omnichannel.auto-link-linked-history', [
            'rows' => $service->paginate($channel),
            'channel' => $channel,
            'can' => [
                'shopee' => Gate::check(ShopeeStock::getPermissions()['sync']),
                'tiktok' => Gate::any([
                    TikTokShop::getPermissions()['item_link'],
                    TikTokShop::getPermissions()['view'],
                ]),
            ],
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