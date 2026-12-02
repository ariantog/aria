<?php

namespace App\Http\Controllers;

use App\Models\Addrbook;
use App\Models\Item;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Omnichannel;
use App\Models\Shopeesync;
use App\Models\TiktokShopSync;
use App\Services\Marketplace\MarketplaceListingPushTargetResolver;
use App\Services\Marketplace\MarketplaceListingSellableCalculator;
use App\Services\Marketplace\OmnichannelListingQtyTestPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OmnichannelListingQtyPushController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(Omnichannel::userCanListingPush($request->user()), 403);

        $allowlistItemIds = array_values(array_filter(
            config('marketplace.listing_push.allowlist_item_ids', []),
            static fn ($id) => (int) $id > 0,
        ));

        $pilotListingWarehouses = $this->mappedListingWarehouses();

        $pilotListingItems = collect();
        if ($allowlistItemIds !== []) {
            $pilotListingItems = Item::query()
                ->whereIn('id', $allowlistItemIds)
                ->orderBy('code')
                ->get(['id', 'code', 'name']);
        }

        $lastListingQtyTest = session('listing_qty_test_result');
        $selectedItemId = (int) old(
            'item_id',
            is_array($lastListingQtyTest) ? ($lastListingQtyTest['item_id'] ?? 0) : 0,
        );
        $listingQtySelectedItem = null;
        if ($selectedItemId > 0) {
            $listingQtySelectedItem = Item::query()
                ->find($selectedItemId, ['id', 'code', 'name']);
        }

        return view('omnichannel.listing-qty-push', [
            'allowlistItemIds' => $allowlistItemIds,
            'pilotListingItems' => $pilotListingItems,
            'pilotListingWarehouses' => $pilotListingWarehouses,
            'listingQtySelectedItem' => $listingQtySelectedItem,
            'listingQtyItemSearchUrl' => route('omnichannel.listing-qty-push.item-search'),
            'listingQtyTestResult' => session('listing_qty_test_result'),
            'settingsAuditUrl' => route('omnichannel.settings.index', ['tab' => 'listing-sync']),
        ]);
    }

    public function itemSearch(Request $request): JsonResponse
    {
        abort_unless(Omnichannel::userCanListingPush($request->user()), 403);

        $search = trim((string) $request->query('search', ''));
        $id = (int) $request->query('id', 0);

        $query = Item::query();

        if ($id > 0) {
            $query->where('id', $id);
        } elseif ($search === '' || strlen($search) <= 2) {
            return response()->json([]);
        } else {
            $query->search($search);
        }

        $query->where(function ($q) {
            $q->where(function ($inner) {
                $inner->where('shopee_item_id', '>', 0)
                    ->where('shopee_model_id', '>', 0);
            })->orWhere(function ($inner) {
                $inner->whereNotNull('tiktok_shop_product_id')
                    ->where('tiktok_shop_product_id', '!=', '')
                    ->whereNotNull('tiktok_shop_sku_id')
                    ->where('tiktok_shop_sku_id', '!=', '');
            });
        });

        $items = $query->orderBy('code')->limit(15)->get(['id', 'code', 'name']);

        return response()->json($items->map(static fn (Item $item) => [
            'id' => $item->id,
            'name' => $item->code.' — '.$item->name,
            'code' => $item->code,
        ])->values());
    }

    public function store(
        Request $request,
        OmnichannelListingQtyTestPush $testPush,
        MarketplaceListingSellableCalculator $sellable,
        MarketplaceListingPushTargetResolver $targets,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanListingPush($request->user()), 403);

        $validated = $request->validate([
            'item_id' => ['required', 'integer', 'exists:items,id'],
            'warehouse_id' => [
                'required',
                'integer',
                Rule::exists('customers', 'id')->where(fn ($query) => $query->where('type', Addrbook::TYPE_WAREHOUSE)),
            ],
            'mode' => ['required', 'string', Rule::in(['set', 'add', 'subtract'])],
            'qty' => ['required', 'integer', 'min:0', 'max:999999'],
            'channel' => ['nullable', 'string', Rule::in(['', 'shopee', 'tiktok'])],
        ]);

        $item = Item::query()->findOrFail((int) $validated['item_id']);
        $warehouseId = (int) $validated['warehouse_id'];
        $channel = filled($validated['channel'] ?? null)
            ? strtolower((string) $validated['channel'])
            : null;

        $indexRoute = route('omnichannel.listing-qty-push.index');

        if (! $this->itemHasListingChannelLink($item, $channel)) {
            return redirect()
                ->to($indexRoute)
                ->with(
                    'error',
                    'SKU '.$item->code.' belum punya link marketplace'.($channel ? ' ('.$channel.')' : '').' — tautkan di Item Links dulu.',
                );
        }

        $warehouseTargets = $targets->targetsForWarehouse($warehouseId);
        if ($channel !== null && $channel !== '') {
            $warehouseTargets = array_values(array_filter(
                $warehouseTargets,
                static fn (array $target): bool => strtolower((string) ($target['channel'] ?? '')) === $channel,
            ));
        }
        if ($warehouseTargets === []) {
            return redirect()
                ->to($indexRoute)
                ->with(
                    'error',
                    'Gudang #'.$warehouseId.' tidak punya mapping marketplace'.($channel ? ' untuk channel '.$channel : '').'.',
                );
        }

        $result = $testPush->push(
            $item,
            $warehouseId,
            (string) $validated['mode'],
            (int) $validated['qty'],
            $channel,
        );

        $resultPayload = [
            'item_id' => $item->id,
            'item_code' => $item->code,
            'warehouse_id' => $warehouseId,
            'mode' => $validated['mode'],
            'amount' => (int) $validated['qty'],
            'target_qty' => $result['target_qty'],
            'sellable_hint' => $result['sellable_hint'],
            'audit_ids' => $result['audit_ids'],
            'channel' => $channel,
        ];

        $pushed = $result['pushed'];
        $errors = $result['errors'];

        if ($pushed > 0) {
            $message = 'Listing pilot push: target '.$result['target_qty'].' (sellable hint '.$result['sellable_hint'].') — '
                .$pushed.' lokasi ter-push.';
            if ($result['skipped'] > 0) {
                $message .= ' '.$result['skipped'].' dilewati (idempoten).';
            }

            return redirect()
                ->to($indexRoute)
                ->with('success', $message)
                ->with('listing_qty_test_result', $resultPayload);
        }

        if ($errors !== []) {
            $errorText = implode(' ', array_slice($errors, 0, 5));
        } elseif ($result['skipped'] > 0) {
            $errorText = 'Push listing gagal — '.$result['skipped'].' lokasi dilewati, tidak ada API terkirim.';
        } else {
            $errorText = 'Push listing gagal — tidak ada lokasi terkirim (hint sellable '
                .$sellable->listingQtyForWarehouseItem($item->id, $warehouseId).').';
        }

        return redirect()
            ->to($indexRoute)
            ->with('error', $errorText)
            ->with('listing_qty_test_result', $resultPayload);
    }

    /**
     * @return Collection<int, Addrbook>
     */
    private function mappedListingWarehouses(): Collection
    {
        $mappedWarehouseIds = [];
        if (Schema::hasTable('marketplace_warehouse_syncs')) {
            $mappedWarehouseIds = MarketplaceWarehouseSync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }
        if ($mappedWarehouseIds === [] && Schema::hasTable('shopee_syncs')) {
            $mappedWarehouseIds = Shopeesync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }
        if ($mappedWarehouseIds === [] && Schema::hasTable('tiktok_shop_syncs')) {
            $mappedWarehouseIds = TiktokShopSync::query()
                ->distinct()
                ->pluck('warehouse_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn (int $id) => $id > 0)
                ->all();
        }

        if ($mappedWarehouseIds === []) {
            return collect();
        }

        return Addrbook::query()
            ->where('type', Addrbook::TYPE_WAREHOUSE)
            ->whereIn('id', $mappedWarehouseIds)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function itemHasListingChannelLink(Item $item, ?string $channel): bool
    {
        $hasShopee = (int) ($item->shopee_item_id ?? 0) > 0 && (int) ($item->shopee_model_id ?? 0) > 0;
        $hasTiktok = filled($item->tiktok_shop_product_id) && filled($item->tiktok_shop_sku_id);

        return match ($channel) {
            'shopee' => $hasShopee,
            'tiktok' => $hasTiktok,
            default => $hasShopee || $hasTiktok,
        };
    }
}