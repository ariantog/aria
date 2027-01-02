<?php

namespace App\Http\Controllers;

use App\Models\MarketplaceChannelOrder;
use App\Models\MarketplaceOrderShadow;
use App\Models\Omnichannel;
use App\Services\Marketplace\MarketplaceWebhookRecorder;
use App\Services\Marketplace\OmnichannelCompareDashboardStats;
use App\Services\Marketplace\OmnichannelOrdersPageRefreshService;
use App\Services\Marketplace\OmnichannelReceivedTimes;
use App\Services\Marketplace\ShopeeOrderShadowRecorder;
use App\Services\Shopee\ShopeeAdminOpenApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class OmnichannelController extends Controller
{
    public function index(
        Request $request,
        ShopeeAdminOpenApiService $shopeeAdmin,
        OmnichannelReceivedTimes $receivedTimes,
        OmnichannelCompareDashboardStats $compareStats,
    ): View {
        Gate::authorize(Omnichannel::getPermissions()['view']);

        $compareFilter = $request->query('compare');
        $lineFilter = $request->query('line');
        $invoiceSearch = trim((string) $request->query('invoice', ''));

        $query = MarketplaceOrderShadow::query()
            ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
            ->orderByDesc('last_event_at')
            ->orderByDesc('id');

        if (is_string($compareFilter) && $compareFilter !== '') {
            $query->where('compare_status', $compareFilter);
        }

        if (is_string($lineFilter) && $lineFilter !== '') {
            $query->where('line_compare_status', $lineFilter);
        }

        if ($invoiceSearch !== '') {
            $query->where(function ($q) use ($invoiceSearch) {
                $q->where('external_order_sn', 'like', '%'.$invoiceSearch.'%')
                    ->orWhere('jubelio_invoice', 'like', '%'.$invoiceSearch.'%');
            });
        }

        $shadows = $query->paginate(25)->withQueryString();

        $compareCounts = $compareStats->counts();
        $stats = [
            'matched' => $compareCounts['matched'],
            'mismatch' => $compareCounts['mismatch'],
            'jubelio_missing' => $compareCounts['jubelio_missing'],
            'native_only' => $compareCounts['native_only'],
            'pending' => $compareCounts['pending'],
            'line_mismatch' => $compareCounts['line_mismatch'],
        ];

        $jubelioPending = (int) $compareCounts['jubelio_pending_sell'];

        $shopeeAdminConnection = $shopeeAdmin->getConnectionStatus();
        $ingressByShadowId = $receivedTimes->forShadows($shadows);

        return view('omnichannel.index', [
            'shadows' => $shadows,
            'ingressByShadowId' => $ingressByShadowId,
            'stats' => $stats,
            'filters' => [
                'compare' => $compareFilter,
                'line' => $lineFilter,
                'invoice' => $invoiceSearch,
            ],
            'jubelioPending' => $jubelioPending,
            'jubelioActive' => (bool) config('services.jubelio.active'),
            'shopeePushConfigured' => filled(config('services.shopee_push.partner_key')),
            'shopeeShadowEnabled' => (bool) config('services.shopee_push.shadow_enabled'),
            'shopeeAdminConnection' => $shopeeAdminConnection,
            'shopeeAdminConfigured' => $shopeeAdmin->isConfigured(),
            'shopeeAdminOAuthError' => $shopeeAdmin->formatOAuthErrorForUser($shopeeAdmin->getLastOAuthError()),
            'canJubelio' => Gate::check(\App\Models\Jubelio::getPermissions()['view']),
            'flash' => [
                'success' => session('success'),
                'error' => session('error') ?? session('errorMessage'),
            ],
        ]);
    }

    public function refreshShopee(
        Request $request,
        string $ordersn,
        ShopeeOrderShadowRecorder $shadowRecorder,
        OmnichannelOrdersPageRefreshService $pageRefresh,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanOrders($request->user()), 403);

        $channelOrder = Schema::hasTable('marketplace_channel_orders')
            ? MarketplaceChannelOrder::query()
                ->where('channel', MarketplaceWebhookRecorder::CHANNEL_SHOPEE)
                ->where('order_ref', $ordersn)
                ->first()
            : null;

        $flash = 'success';
        $message = 'Detail order diperbarui dari API Shopee.';
        if ($channelOrder !== null) {
            [$flash, $message] = $pageRefresh->refreshOneForUser($channelOrder);
        } else {
            $shadow = MarketplaceOrderShadow::query()
                ->where('channel', MarketplaceOrderShadow::CHANNEL_SHOPEE)
                ->where('external_order_sn', $ordersn)
                ->first();

            if ($shadow === null) {
                abort(404);
            }

            $shadowRecorder->recordFromPush(
                $shadow->shop_id,
                $ordersn,
                $shadow->channel_status,
                (int) ($shadow->last_push_code ?? 3),
            );
        }

        return redirect()
            ->route('omnichannel.shopee.show', $ordersn)
            ->with($flash, $message);
    }
}
