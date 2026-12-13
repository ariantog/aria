<?php

namespace App\Http\Controllers;

use App\Models\Addrbook;
use App\Models\MarketplaceWarehouseSync;
use App\Models\Omnichannel;
use App\Models\ShopeePickupAddressMapping;
use App\Models\ShopeeStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ShopeePickupAddressMappingController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeView();

        $shopRef = trim((string) $request->query('shop_ref', ''));

        $query = ShopeePickupAddressMapping::query()
            ->with('warehouse')
            ->orderBy('shop_ref')
            ->orderBy('warehouse_id');

        if ($shopRef !== '') {
            $query->where('shop_ref', $shopRef);
        }

        $mappings = $query->paginate(50)->withQueryString();

        return view('marketplace.shopee-pickup-addresses.index', [
            'mappings' => $mappings,
            'shopOptions' => $this->shopeeShopOptions(),
            'filters' => ['shop_ref' => $shopRef],
            'flash' => [
                'success' => session('success'),
                'error' => session('error') ?? session('errorMessage'),
            ],
        ]);
    }

    public function create(): View
    {
        $this->authorizeEdit();

        return view('marketplace.shopee-pickup-addresses.form', [
            'mapping' => new ShopeePickupAddressMapping,
            'shopOptions' => $this->shopeeShopOptions(),
            'warehouses' => $this->ariaWarehouses(),
            'isEdit' => false,
            'flash' => ['success' => null, 'error' => session('errorMessage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeEdit();

        $validated = $this->validateMapping($request);

        ShopeePickupAddressMapping::query()->create($validated);

        return redirect()
            ->route('marketplace.shopee-pickup-addresses.index')
            ->with('success', 'Mapping pickup address disimpan.');
    }

    public function edit(ShopeePickupAddressMapping $shopeePickupAddressMapping): View
    {
        $this->authorizeEdit();

        return view('marketplace.shopee-pickup-addresses.form', [
            'mapping' => $shopeePickupAddressMapping,
            'shopOptions' => $this->shopeeShopOptions(),
            'warehouses' => $this->ariaWarehouses(),
            'isEdit' => true,
            'flash' => ['success' => null, 'error' => session('errorMessage')],
        ]);
    }

    public function update(Request $request, ShopeePickupAddressMapping $shopeePickupAddressMapping): RedirectResponse
    {
        $this->authorizeEdit();

        $validated = $this->validateMapping($request);
        $shopeePickupAddressMapping->update($validated);

        return redirect()
            ->route('marketplace.shopee-pickup-addresses.index')
            ->with('success', 'Mapping pickup address diperbarui.');
    }

    public function destroy(ShopeePickupAddressMapping $shopeePickupAddressMapping): RedirectResponse
    {
        $this->authorizeEdit();

        $shopeePickupAddressMapping->delete();

        return redirect()
            ->route('marketplace.shopee-pickup-addresses.index')
            ->with('success', 'Mapping dihapus.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateMapping(Request $request): array
    {
        $validated = $request->validate([
            'shop_ref' => ['required', 'string', 'max:64'],
            'shop_name' => ['nullable', 'string', 'max:255'],
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'pickup_address_id' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $shopRef = trim($validated['shop_ref']);
        $shopName = trim((string) ($validated['shop_name'] ?? ''));
        if ($shopName === '' && \Illuminate\Support\Facades\Schema::hasTable('marketplace_warehouse_syncs')) {
            $shopName = (string) MarketplaceWarehouseSync::query()
                ->where('channel', MarketplaceWarehouseSync::CHANNEL_SHOPEE)
                ->where('shop_ref', $shopRef)
                ->value('shop_name');
        }

        return [
            'shop_ref' => $shopRef,
            'shop_name' => $shopName,
            'warehouse_id' => (int) $validated['warehouse_id'],
            'pickup_address_id' => (int) $validated['pickup_address_id'],
            'note' => trim((string) ($validated['note'] ?? '')),
        ];
    }

    /**
     * @return list<array{ref: string, name: string}>
     */
    private function shopeeShopOptions(): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('marketplace_warehouse_syncs')) {
            return [];
        }

        return MarketplaceWarehouseSync::query()
            ->where('channel', MarketplaceWarehouseSync::CHANNEL_SHOPEE)
            ->where('shop_ref', '!=', '')
            ->selectRaw('shop_ref, MAX(shop_name) as shop_name')
            ->groupBy('shop_ref')
            ->orderBy('shop_ref')
            ->get()
            ->map(fn ($row) => [
                'ref' => (string) $row->shop_ref,
                'name' => (string) ($row->shop_name ?? ''),
            ])
            ->values()
            ->all();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Addrbook>
     */
    private function ariaWarehouses()
    {
        return Addrbook::query()
            ->where('type', Addrbook::TYPE_WAREHOUSE)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function authorizeView(): void
    {
        if (Gate::check(ShopeeStock::getPermissions()['sync'])
            || Omnichannel::userCanSettingsEdit(auth()->user())) {
            return;
        }

        abort(403);
    }

    private function authorizeEdit(): void
    {
        if (Gate::check(ShopeeStock::getPermissions()['sync'])
            || Gate::check(Omnichannel::getPermissions()['settings-edit'])) {
            return;
        }

        abort(403);
    }
}