<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\TikTokShop;
use App\Services\TikTokShop\TikTokShopItemAutoLinkService;
use App\Services\TikTokShop\TikTokShopItemSearchService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TikTokShopItemAutoLinkController extends Controller
{
    public function index(TikTokShopItemAutoLinkService $service): View
    {
        $this->authorizeAutoLink();

        return view('tiktok-shop.item-auto-link.index', [
            'runner' => $service->runner(),
            'stats' => $service->dashboardStats(),
            'attempts' => $service->recentDebugAttempts(),
            'searchReady' => app(TikTokShopItemSearchService::class)->isReady(),
            'cronEnabled' => $service->isEnabled(),
            'flash' => ['success' => session('success'), 'error' => session('error')],
        ]);
    }

    public function pause(TikTokShopItemAutoLinkService $service): RedirectResponse
    {
        $this->authorizeAutoLink();

        $service->pause();

        return back()->with('success', 'TikTok auto-link cron paused.');
    }

    public function resume(TikTokShopItemAutoLinkService $service): RedirectResponse
    {
        $this->authorizeAutoLink();

        $service->resume();

        return back()->with('success', 'TikTok auto-link cron resumed.');
    }

    public function runBatch(Request $request, TikTokShopItemAutoLinkService $service): RedirectResponse
    {
        $this->authorizeAutoLink();

        if (! $service->isEnabled()) {
            return back()->with('error', 'TikTok Shop item auto-link is disabled in application config (MARKETPLACE_TIKTOK_ITEM_AUTO_LINK_ENABLED).');
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? TikTokShopItemAutoLinkService::DEFAULT_BATCH_PER_RUN);
        $result = $service->processBatch($limit);

        return back()->with('success', sprintf(
            'Manual batch: %d processed, %d linked (%d API calls left this hour).',
            $result['processed'],
            $result['linked'],
            $result['remaining_budget'],
        ));
    }

    public function resetItem(Item $item, TikTokShopItemAutoLinkService $service): RedirectResponse
    {
        $this->authorizeAutoLink();

        $service->resetAttemptsForItem($item->id);

        return back()->with('success', 'Attempt history cleared for '.$item->code.'.');
    }

    protected function authorizeAutoLink(): void
    {
        abort_unless(Gate::any([
            TikTokShop::getPermissions()['item_link'],
            TikTokShop::getPermissions()['view'],
        ]), 403);
    }
}