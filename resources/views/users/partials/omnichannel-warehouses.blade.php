@if($canAssignOmnichannelWarehouses ?? false)
@php
    $allWarehouses = (bool) old('all_omnichannel_warehouses', $editUser->all_omnichannel_warehouses ?? true);
    $assignedWarehouseIds = collect($assignedOmnichannelWarehouseIds ?? old('omnichannel_warehouse_ids', []))->map(fn ($id) => (int) $id)->all();
@endphp
<div class="md:col-span-2" x-data="{ allWarehouses: {{ $allWarehouses ? 'true' : 'false' }} }">
    <div class="rounded-lg border border-gray-200 bg-gray-50 p-4" data-testid="omnichannel-warehouse-assignment">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
            <div>
                <label class="block text-sm font-medium text-gray-900">Omnichannel warehouse scope</label>
                <p class="mt-0.5 text-sm text-gray-500">When subset is on and at least one gudang is selected, limits mapped orders on Omnichannel → Current orders. Orders without a persisted gudang stay visible to everyone with access until enrich sets <code class="text-xs">aria_warehouse_id</code>.</p>
            </div>
            <label class="flex cursor-pointer items-center gap-2">
                <input type="hidden" name="all_omnichannel_warehouses" :value="allWarehouses ? 1 : 0">
                <button type="button" @click="allWarehouses = !allWarehouses"
                        :class="allWarehouses ? 'bg-blue-600' : 'bg-gray-300'"
                        class="relative inline-flex h-6 w-11 items-center rounded-full transition-colors">
                    <span :class="allWarehouses ? 'translate-x-6' : 'translate-x-1'" class="inline-block h-4 w-4 transform rounded-full bg-white transition-transform"></span>
                </button>
                <span class="text-sm font-medium text-gray-700" x-text="allWarehouses ? 'All mapped gudang' : 'Subset only'"></span>
            </label>
        </div>
        <div x-show="!allWarehouses" x-cloak class="grid grid-cols-1 gap-2 sm:grid-cols-2">
            @forelse($omnichannelWarehouseOptions ?? [] as $warehouseId => $warehouseName)
                <label class="flex cursor-pointer items-start gap-3 rounded-md border border-gray-200 bg-white p-3 hover:border-blue-300">
                    <input type="checkbox"
                           name="omnichannel_warehouse_ids[]"
                           value="{{ $warehouseId }}"
                           @checked(in_array((int) $warehouseId, $assignedWarehouseIds, true))
                           class="mt-0.5 h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                    <span class="text-sm font-medium text-gray-900">{{ $warehouseName }}</span>
                </label>
            @empty
                <p class="text-sm text-gray-500 sm:col-span-2">No mapped omnichannel warehouses yet — configure Shopee/TikTok sync mappings first.</p>
            @endforelse
        </div>
        @error('all_omnichannel_warehouses')<p class="mt-2 text-xs text-red-600">{{ $message }}</p>@enderror
        @error('omnichannel_warehouse_ids')<p class="mt-2 text-xs text-red-600">{{ $message }}</p>@enderror
        @error('omnichannel_warehouse_ids.*')<p class="mt-2 text-xs text-red-600">{{ $message }}</p>@enderror
    </div>
</div>
@endif