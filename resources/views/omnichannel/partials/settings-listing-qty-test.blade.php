<div class="rounded-xl border border-blue-200 bg-white shadow-sm dark:border-blue-800 dark:bg-gray-800/50"
     data-testid="omnichannel-listing-qty-test"
     x-data="{
        itemId: @js(old('item_id', ($listingQtyTestResult['item_id'] ?? ''))),
        warehouseId: @js(old('warehouse_id', ($listingQtyTestResult['warehouse_id'] ?? ''))),
        mode: @js(old('mode', 'set')),
        qty: @js(old('qty', '0')),
        channel: @js(old('channel', '')),
        hints: @js(collect($pilotListingItems ?? [])->mapWithKeys(fn ($item) => [
            (string) $item->id => [
                'code' => $item->code,
                'name' => $item->name,
            ],
        ])),
        sellableByWarehouse: @js([]),
        canSubmit() {
            return this.itemId !== '' && this.warehouseId !== '' && this.qty !== '' && Number(this.qty) >= 0;
        },
        selectedItemLabel() {
            const h = this.hints[String(this.itemId)];
            return h ? h.code + ' — ' + h.name : '';
        },
     }">
    <div class="border-b border-blue-100 px-3 py-2.5 dark:border-blue-900">
        <h2 class="text-sm font-medium text-gray-700 dark:text-gray-200">Pilot — uji push listing qty</h2>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
            Hanya SKU di <code class="text-[10px]">MARKETPLACE_STOCK_PUSH_ITEM_IDS</code>. Menulis ke API listing marketplace saja — tidak mengubah <code>warehouse_item</code>.
            Mode <strong>tambah / kurangi</strong> dihitung dari <strong>Aria sellable hint</strong> (fisik − on_order − buffer).
        </p>
    </div>
    <div class="p-3">
        @if(! ($canListingQtyTest ?? false))
            <p class="text-sm text-gray-600">Perlu permission <code>omnichannel-listing-push</code> atau <code>omnichannel-settings</code>.</p>
        @elseif(($allowlistItemIds ?? []) === [])
            <p class="text-sm text-amber-800">Allowlist kosong — set <code>MARKETPLACE_STOCK_PUSH_ITEM_IDS</code> di env sebelum uji.</p>
        @elseif(($pilotListingItems ?? collect())->isEmpty())
            <p class="text-sm text-amber-800">Tidak ada item pilot yang ditemukan untuk ID allowlist.</p>
        @else
            @if($listingQtyTestResult ?? null)
            <div class="mb-3 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-xs text-gray-700 dark:border-gray-600 dark:bg-gray-900/40 dark:text-gray-200"
                 data-testid="listing-qty-test-last-result">
                <p class="font-medium">Hasil push terakhir</p>
                <p class="mt-1">
                    {{ $listingQtyTestResult['item_code'] ?? 'SKU' }}
                    · gudang #{{ $listingQtyTestResult['warehouse_id'] ?? '—' }}
                    · mode <code>{{ $listingQtyTestResult['mode'] ?? '—' }}</code>
                    · amount {{ $listingQtyTestResult['amount'] ?? '—' }}
                    → target <strong>{{ $listingQtyTestResult['target_qty'] ?? '—' }}</strong>
                    (sellable hint {{ $listingQtyTestResult['sellable_hint'] ?? '—' }})
                    @if(filled($listingQtyTestResult['channel'] ?? null))
                        · channel {{ $listingQtyTestResult['channel'] }}
                    @endif
                </p>
                @if(! empty($listingQtyTestResult['audit_ids']))
                <p class="mt-1 text-[10px] text-gray-500">
                    Audit:
                    @foreach($listingQtyTestResult['audit_ids'] as $auditId)
                        <a href="#listing-push-row-{{ $auditId }}" class="font-mono text-blue-700 underline">#{{ $auditId }}</a>@if(! $loop->last), @endif
                    @endforeach
                </p>
                @endif
            </div>
            @endif

            <form method="POST" action="{{ route('omnichannel.settings.listing-qty-test') }}"
                  class="flex flex-col gap-3" data-testid="listing-qty-test-form">
                @csrf
                <div class="flex flex-wrap items-end gap-2">
                    @include('omnichannel.partials.form-field', [
                        'type' => 'select',
                        'name' => 'item_id',
                        'id' => 'listing_qty_item_id',
                        'label' => 'Pilot SKU',
                        'required' => true,
                        'testid' => 'listing-qty-item',
                        'selected' => old('item_id', $listingQtyTestResult['item_id'] ?? null),
                        'options' => collect($pilotListingItems)->mapWithKeys(fn ($item) => [
                            $item->id => $item->code.' — '.$item->name,
                        ])->all(),
                        'attributes' => 'x-model="itemId"',
                    ])
                    @include('omnichannel.partials.form-field', [
                        'type' => 'select',
                        'name' => 'warehouse_id',
                        'id' => 'listing_qty_warehouse_id',
                        'label' => 'Gudang Aria',
                        'required' => true,
                        'testid' => 'listing-qty-warehouse',
                        'selected' => old('warehouse_id', $listingQtyTestResult['warehouse_id'] ?? null),
                        'options' => ['' => '— pilih —'] + collect($pilotListingWarehouses ?? [])->mapWithKeys(fn ($wh) => [
                            $wh->id => $wh->name.' (#'.$wh->id.')',
                        ])->all(),
                        'attributes' => 'x-model="warehouseId"',
                    ])
                    @include('omnichannel.partials.form-field', [
                        'type' => 'select',
                        'name' => 'channel',
                        'id' => 'listing_qty_channel',
                        'label' => 'Channel (opsional)',
                        'testid' => 'listing-qty-channel',
                        'selected' => old('channel', $listingQtyTestResult['channel'] ?? ''),
                        'options' => [
                            '' => 'Semua mapped',
                            'shopee' => 'Shopee saja',
                            'tiktok' => 'TikTok Shop saja',
                        ],
                        'attributes' => 'x-model="channel"',
                    ])
                </div>
                <p class="text-[10px] text-gray-500" x-show="itemId && warehouseId" x-cloak>
                    SKU terpilih: <span x-text="selectedItemLabel()"></span> — sellable hint dihitung server saat submit (lihat flash / hasil terakhir).
                </p>
                <div class="flex flex-wrap items-end gap-2">
                    <input type="hidden" name="mode" x-model="mode">
                    @include('omnichannel.partials.form-field', [
                        'type' => 'number',
                        'name' => 'qty',
                        'id' => 'listing_qty_amount',
                        'label' => 'Qty / delta N',
                        'required' => true,
                        'testid' => 'listing-qty-amount',
                        'value' => old('qty', $listingQtyTestResult['amount'] ?? 0),
                        'attributes' => 'min="0" max="999999" x-model="qty"',
                        'hint' => 'Set = qty absolut; Tambah/Kurangi = N relatif sellable hint.',
                    ])
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="submit"
                            class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            data-testid="listing-qty-mode-set"
                            @click="mode = 'set'"
                            :disabled="!canSubmit()"
                            :class="{ 'opacity-50 cursor-not-allowed': !canSubmit() }">
                        Set qty
                    </button>
                    <button type="submit"
                            class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            data-testid="listing-qty-mode-add"
                            @click="mode = 'add'"
                            :disabled="!canSubmit()"
                            :class="{ 'opacity-50 cursor-not-allowed': !canSubmit() }">
                        Tambah (+N)
                    </button>
                    <button type="submit"
                            class="h-9 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            data-testid="listing-qty-mode-subtract"
                            @click="mode = 'subtract'"
                            :disabled="!canSubmit()"
                            :class="{ 'opacity-50 cursor-not-allowed': !canSubmit() }">
                        Kurangi (−N)
                    </button>
                </div>
                <p class="text-[10px] text-gray-500">API error ditampilkan di flash merah di atas halaman dan kolom audit di bawah.</p>
            </form>
        @endif
    </div>
</div>