<div class="rounded-xl border border-blue-200 bg-white shadow-sm dark:border-blue-800 dark:bg-gray-800/50"
     data-testid="omnichannel-listing-qty-test"
     x-data="{
        mode: @js(old('mode', 'set')),
        qty: @js(old('qty', '0')),
        channel: @js(old('channel', '')),
        warehouseId: @js(old('warehouse_id', $listingQtyTestResult['warehouse_id'] ?? '')),
        canSubmit() {
            return this.warehouseId !== '' && Number(this.warehouseId) > 0
                && this.qty !== '' && Number(this.qty) >= 0;
        },
     }">
    <div class="border-b border-blue-100 px-3 py-2.5 dark:border-blue-900">
        <h2 class="text-sm font-medium text-gray-700 dark:text-gray-200">Uji push listing qty (maintainer)</h2>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
            Pilih SKU yang sudah punya <strong>link marketplace</strong> + gudang dengan mapping sync. Menulis ke API listing saja — tidak mengubah <code>warehouse_item</code>.
            Mode <strong>tambah / kurangi</strong> dihitung dari <strong>Aria sellable hint</strong> (fisik − on_order − buffer).
            @if(($allowlistItemIds ?? []) !== [])
                <span class="mt-1 block text-[10px] text-amber-800 dark:text-amber-300">
                    <code>MARKETPLACE_STOCK_PUSH_ITEM_IDS</code> ({{ implode(', ', $allowlistItemIds) }}) hanya untuk auto-sync return/webhook — panel ini tidak memerlukannya.
                </span>
            @else
                <span class="mt-1 block text-[10px] text-gray-500">Allowlist pilot kosong — auto listing sync tetap off; panel uji manual tetap bisa dipakai.</span>
            @endif
        </p>
    </div>
    <div class="p-3">
        @if(! ($canListingQtyTest ?? false))
            <p class="text-sm text-gray-600">Perlu permission <code>omnichannel-listing-push</code> atau <code>omnichannel-settings</code>.</p>
        @elseif(($pilotListingWarehouses ?? collect())->isEmpty())
            <p class="text-sm text-amber-800">Belum ada gudang dengan mapping marketplace (`marketplace_warehouse_syncs` / legacy sync).</p>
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
                    <div class="flex min-w-[12rem] flex-col gap-1" data-testid="listing-qty-item">
                        <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">SKU (linked)</span>
                        @include('jubelio.partials.lookup-combobox', [
                            'endpoint' => $listingQtyItemSearchUrl,
                            'placeholder' => 'Cari kode / nama SKU…',
                            'hiddenField' => 'item_id',
                            'initialId' => old('item_id', $listingQtyTestResult['item_id'] ?? null),
                            'initialName' => $listingQtySelectedItem
                                ? ($listingQtySelectedItem->code.' — '.$listingQtySelectedItem->name)
                                : null,
                        ])
                        @error('item_id')
                        <p class="text-[10px] text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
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
                @if(($pilotListingItems ?? collect())->isNotEmpty())
                <p class="text-[10px] text-gray-500">
                    Shortcut pilot allowlist:
                    @foreach($pilotListingItems as $shortcut)
                        <span class="font-mono">{{ $shortcut->code }}</span>@if(! $loop->last), @endif
                    @endforeach
                    — gunakan pencarian di atas.
                </p>
                @endif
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