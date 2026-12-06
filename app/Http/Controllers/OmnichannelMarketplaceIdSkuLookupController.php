<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Models\ShopeeStock;
use App\Models\TikTokShop;
use App\Services\Marketplace\MarketplaceIdSkuLookupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class OmnichannelMarketplaceIdSkuLookupController extends Controller
{
    public function index(Request $request, MarketplaceIdSkuLookupService $lookup): View
    {
        $this->authorizePage();

        $q = trim((string) $request->query('q', ''));
        $result = $lookup->lookup($q);

        return view('omnichannel.marketplace-id-sku-lookup', [
            'q' => $q,
            'result' => $result,
            'tableReady' => $lookup->tableReady(),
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