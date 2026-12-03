<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Models\ShopeeStock;
use App\Models\TikTokShop;
use App\Services\Marketplace\MarketplaceUnlinkedItemsService;
use App\Services\Shopee\ShopeeItemAutoLinkService;
use App\Services\Shopee\ShopeeStockApiService;
use App\Services\TikTokShop\TikTokShopItemAutoLinkService;
use App\Services\Omnichannel\OmnichannelItemLinkGuidePdfService;
use App\Services\TikTokShop\TikTokShopItemSearchService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OmnichannelItemLinksController extends Controller
{
    public function index(
        Request $request,
        MarketplaceUnlinkedItemsService $service,
        ShopeeItemAutoLinkService $shopeeAutoLink,
        TikTokShopItemAutoLinkService $tiktokAutoLink,
    ): View {
        $this->authorizePage();

        $filters = [
            'warehouse_id' => $request->query('warehouse_id'),
            'channel' => $request->query('channel', MarketplaceUnlinkedItemsService::CHANNEL_BOTH),
            'stock_only' => $request->boolean('stock_only', true),
            'q' => $request->query('q', ''),
        ];

        if ($filters['warehouse_id'] === null && $service->defaultWarehouseId() !== null) {
            $filters['warehouse_id'] = $service->defaultWarehouseId();
        }

        $warehouseOptions = $service->warehouseOptions();
        $normalizedFilters = $service->normalizeFilters($filters);
        $items = $service->paginate($normalizedFilters, 50);

        $canShopeeSync = Gate::check(ShopeeStock::getPermissions()['sync']);

        $shopeeAutoLinkPanel = null;
        if ($canShopeeSync) {
            $shopeeAutoLinkPanel = [
                'runner' => $shopeeAutoLink->runner(),
                'stats' => $shopeeAutoLink->dashboardStats(),
                'stockReady' => app(ShopeeStockApiService::class)->isReady(),
            ];
        }

        $canTikTokLink = Gate::any([
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ]);

        $tiktokAutoLinkPanel = null;
        if ($canTikTokLink) {
            $tiktokAutoLinkPanel = [
                'runner' => $tiktokAutoLink->runner(),
                'stats' => $tiktokAutoLink->dashboardStats(),
                'searchReady' => app(TikTokShopItemSearchService::class)->isReady(),
            ];
        }

        return view('omnichannel.item-links', [
            'items' => $items,
            'unlinkedTotal' => $items->total(),
            'warehouseOptions' => $warehouseOptions,
            'filters' => $normalizedFilters,
            'shopeeAutoLink' => $shopeeAutoLinkPanel,
            'tiktokAutoLink' => $tiktokAutoLinkPanel,
            'can' => [
                'shopee' => $canShopeeSync,
                'tiktok' => $canTikTokLink,
            ],
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function panduanPdf(OmnichannelItemLinkGuidePdfService $guidePdf): Response
    {
        $this->authorizePage();

        return $guidePdf->download();
    }

    public function export(Request $request, MarketplaceUnlinkedItemsService $service): StreamedResponse
    {
        $this->authorizePage();

        $filters = [
            'warehouse_id' => $request->query('warehouse_id'),
            'channel' => $request->query('channel', MarketplaceUnlinkedItemsService::CHANNEL_BOTH),
            'stock_only' => $request->boolean('stock_only', true),
            'q' => $request->query('q', ''),
        ];

        $filename = 'omnichannel-unlinked-items-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () use ($service, $filters) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'code',
                'name',
                'warehouse_qty',
                'warehouse_on_order',
                'missing_fields',
                'shopee_unlinked',
                'tiktok_unlinked',
                'item_id',
            ]);

            foreach ($service->exportRows($filters) as $row) {
                fputcsv($out, [
                    $row['code'],
                    $row['name'],
                    $row['warehouse_qty'],
                    $row['warehouse_on_order'],
                    implode('|', $row['missing_fields']),
                    $row['shopee_unlinked'] ? '1' : '0',
                    $row['tiktok_unlinked'] ? '1' : '0',
                    $row['id'],
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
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