<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Models\ShopeeStock;
use App\Models\TikTokShop;
use App\Services\Marketplace\MarketplaceItemLinkFailuresService;
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OmnichannelItemLinkFailuresController extends Controller
{
    public function index(Request $request, MarketplaceItemLinkFailuresService $service): View
    {
        $this->authorizePage();

        $filters = [
            'warehouse_id' => $request->query('warehouse_id'),
            'channel' => $request->query('channel', MarketplaceUnlinkedItemsService::CHANNEL_BOTH),
            'stock_only' => $request->boolean('stock_only', false),
            'q' => $request->query('q', ''),
        ];

        if ($filters['warehouse_id'] === null && $service->defaultWarehouseId() !== null) {
            $filters['warehouse_id'] = $service->defaultWarehouseId();
        }

        $normalizedFilters = $service->normalizeFilters($filters);
        $rows = $service->paginate($normalizedFilters, 50);

        return view('omnichannel.item-link-failures', [
            'rows' => $rows,
            'warehouseOptions' => $service->warehouseOptions(),
            'filters' => $normalizedFilters,
            'can' => [
                'shopee' => Gate::check(ShopeeStock::getPermissions()['sync']),
                'tiktok' => Gate::any([
                    TikTokShop::getPermissions()['item_link'],
                    TikTokShop::getPermissions()['view'],
                ]),
            ],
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