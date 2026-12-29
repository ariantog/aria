@php
require resource_path('views/partials/form-control-class-vars.php');
$diag = is_array($diagnostics ?? null) ? $diagnostics : [];
$rows = is_array($driftRows ?? null) ? $driftRows : [];
$meta = is_array($driftMeta ?? null) ? $driftMeta : [];
$warehouseOptions = is_array($warehouseOptions ?? null) ? $warehouseOptions : [];
$fmtQty = static function (float|int|string|null $n): string {
    $f = (float) ($n ?? 0);
    if (abs($f - round($f)) < 0.0001) {
        return (string) (int) round($f);
    }
    return rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
};
$filterWarehouseId = $filters['warehouse_id'] ?? null;
$filterSku = $filters['sku'] ?? '';
$filterLimit = $filters['limit'] ?? 100;
@endphp

<section class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-tools-on-order-reconcile">
    <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
        <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Selisih on order</h2>
        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
            Bandingkan kolom <code>on_order</code> di gudang dengan total reservasi marketplace aktif, lalu perbaiki per baris atau sekaligus.
        </p>
    </div>

    <div class="space-y-4 p-3 sm:p-4">
        <form method="post" action="{{ route('omnichannel.tools.preview-drift') }}"
              class="rounded-lg border border-gray-200 p-3 dark:border-gray-700"
              data-testid="omnichannel-tools-preview-form">
            @csrf
            <p class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Filter</p>
            <div class="mt-2 flex flex-wrap items-end gap-2">
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Gudang</span>
                    <select name="warehouse_id"
                            class="{{ $formControlClassSm }} min-w-[10rem]"
                            data-testid="omnichannel-tools-filter-warehouse-id">
                        <option value="">Semua gudang fisik</option>
                        @foreach($warehouseOptions as $opt)
                        <option value="{{ $opt['id'] }}" @selected((int) ($filterWarehouseId ?? 0) === (int) $opt['id'])>{{ $opt['label'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">SKU</span>
                    <input type="text" name="sku" value="{{ old('sku', $filterSku) }}" placeholder="Awalan kode barang"
                           class="{{ $formControlClassSm }} w-44" data-testid="omnichannel-tools-filter-sku" autocomplete="off" />
                </label>
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Batas baris</span>
                    <input type="number" name="limit" min="1" max="500" value="{{ old('limit', $filterLimit) }}"
                           class="{{ $formControlClassSm }} w-24" data-testid="omnichannel-tools-filter-limit" />
                </label>
                <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-tools-preview-submit">
                    Tampilkan selisih
                </button>
            </div>
            <p class="mt-2 text-[10px] text-gray-500">Default 100 baris. SKU mencocokkan awalan <code>items.code</code>.</p>
        </form>

        @if(! empty($meta['sku_no_match']))
        <p class="text-sm text-amber-800 dark:text-amber-200" data-testid="omnichannel-tools-sku-no-match">Tidak ada SKU yang cocok dengan filter tersebut.</p>
        @elseif($rows !== [])
        <div x-data="{
                  picks: {},
                  rowKeys: @js(collect($rows)->map(fn ($dr, $i) => ['key' => $i, 'negative' => (bool) ($dr['delta_negative'] ?? false)])->values()->all()),
                  init() {
                      this.rowKeys.forEach((r) => { this.picks[r.key] = false; });
                  },
                  selectedCount() {
                      return Object.values(this.picks).filter(Boolean).length;
                  },
                  allSelected() {
                      return this.rowKeys.length > 0 && this.selectedCount() === this.rowKeys.length;
                  },
                  toggleAll(checked) {
                      this.rowKeys.forEach((r) => { this.picks[r.key] = checked; });
                  },
                  hasNegativeSelected() {
                      return this.rowKeys.some((r) => this.picks[r.key] && r.negative);
                  },
                  confirmBulkSubmit(event) {
                      const n = this.selectedCount();
                      if (n < 1) {
                          event.preventDefault();
                          alert('Pilih minimal satu baris.');
                          return;
                      }
                      const msg = this.hasNegativeSelected()
                          ? 'Turunkan on_order ke nilai ledger untuk ' + n + ' baris?'
                          : 'Perbaiki on_order untuk ' + n + ' baris terpilih?';
                      if (!confirm(msg)) {
                          event.preventDefault();
                      }
                  }
              }">
            <form method="post" action="{{ route('omnichannel.tools.fix-on-order-drift') }}"
                  id="omnichannel-tools-drift-bulk-form"
                  data-testid="omnichannel-tools-drift-bulk-form"
                  @submit="confirmBulkSubmit($event)">
            @csrf
            <input type="hidden" name="warehouse_id" value="{{ $filterWarehouseId ?? '' }}" />
            <input type="hidden" name="sku" value="{{ $filterSku }}" />
            <input type="hidden" name="limit" value="{{ $filterLimit }}" />
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700" data-testid="omnichannel-tools-drift-table-wrap">
                <p class="border-b border-gray-100 bg-gray-50 px-3 py-2 text-xs text-gray-600 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-400">
                    {{ (int) ($meta['count'] ?? count($rows)) }} baris selisih
                </p>
                <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700" data-testid="omnichannel-tools-drift-table">
                    <thead class="bg-gray-50 text-left text-[10px] font-semibold uppercase text-gray-500 dark:bg-gray-900/50">
                        <tr>
                            <th class="px-3 py-2">
                                <label class="inline-flex items-center gap-1.5 font-normal normal-case">
                                    <input type="checkbox"
                                           class="rounded border-gray-300"
                                           data-testid="omnichannel-tools-drift-select-all"
                                           :checked="allSelected()"
                                           @change="toggleAll($event.target.checked)" />
                                    <span class="text-[10px] uppercase">Pilih semua</span>
                                </label>
                            </th>
                            <th class="px-3 py-2">SKU</th>
                            <th class="px-3 py-2">Gudang</th>
                            <th class="px-3 py-2">Qty fisik</th>
                            <th class="px-3 py-2">On order sekarang</th>
                            <th class="px-3 py-2">On order seharusnya</th>
                            <th class="px-3 py-2">Selisih</th>
                            <th class="px-3 py-2">Perbaiki</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach($rows as $i => $dr)
                        <tr class="text-gray-800 dark:text-gray-200" data-testid="omnichannel-tools-drift-row-{{ $dr['warehouse_id'] }}-{{ $dr['item_id'] }}">
                            <td class="px-3 py-1.5">
                                <input type="checkbox"
                                       name="pairs[{{ $i }}][pick]"
                                       value="1"
                                       class="rounded border-gray-300"
                                       data-testid="omnichannel-tools-drift-pick-{{ $dr['warehouse_id'] }}-{{ $dr['item_id'] }}"
                                       x-model="picks[{{ $i }}]" />
                                <input type="hidden" name="pairs[{{ $i }}][warehouse_id]" value="{{ $dr['warehouse_id'] }}" />
                                <input type="hidden" name="pairs[{{ $i }}][item_id]" value="{{ $dr['item_id'] }}" />
                            </td>
                            <td class="px-3 py-1.5 font-mono text-xs">
                                @if(filled($dr['item_show_url'] ?? null))
                                <a href="{{ $dr['item_show_url'] }}"
                                   class="text-blue-600 hover:underline dark:text-blue-400"
                                   data-testid="omnichannel-tools-drift-item-{{ $dr['item_id'] ?? 0 }}">{{ $dr['item_code'] }}</a>
                                @else
                                {{ $dr['item_code'] }}
                                @endif
                            </td>
                            <td class="px-3 py-1.5">
                                @if(filled($dr['warehouse_url'] ?? null))
                                <a href="{{ $dr['warehouse_url'] }}"
                                   class="text-blue-600 hover:underline dark:text-blue-400"
                                   data-testid="omnichannel-tools-drift-warehouse-{{ $dr['warehouse_id'] }}">{{ $dr['warehouse_name'] ?? ('#'.$dr['warehouse_id']) }}</a>
                                @else
                                #{{ $dr['warehouse_id'] }}
                                @endif
                            </td>
                            <td class="px-3 py-1.5">{{ $dr['physical_qty'] ?? '0' }}</td>
                            <td class="px-3 py-1.5">{{ $dr['current_on_order'] }}</td>
                            <td class="px-3 py-1.5">{{ $dr['target_on_order'] }}</td>
                            <td class="px-3 py-1.5 font-medium @if(! empty($dr['delta_negative'])) text-red-700 dark:text-red-400 @endif">{{ $dr['delta'] }}</td>
                            <td class="px-3 py-1.5">
                                <button type="submit"
                                        form="omnichannel-tools-fix-row-{{ $i }}"
                                        class="h-8 rounded-lg border border-gray-300 bg-white px-2 text-xs font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                                        data-testid="omnichannel-tools-drift-fix-row-{{ $dr['warehouse_id'] }}-{{ $dr['item_id'] }}"
                                        onclick="return confirm(@js(! empty($dr['delta_negative']) ? 'Turunkan on_order ke nilai ledger untuk baris ini?' : 'Perbaiki on_order untuk baris ini?'));">
                                    Perbaiki
                                </button>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="sticky bottom-0 z-10 mt-3 flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 bg-white/95 px-3 py-2 shadow-sm backdrop-blur dark:border-gray-700 dark:bg-gray-900/95">
                <button type="submit"
                        class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:opacity-50"
                        :disabled="selectedCount() < 1"
                        data-testid="omnichannel-tools-drift-bulk-fix">
                    <span>Perbaiki terpilih (</span><span x-text="selectedCount()"></span><span>)</span>
                </button>
            </div>
            </form>
            @foreach($rows as $i => $dr)
            <form method="post" action="{{ route('omnichannel.tools.fix-on-order-drift') }}" id="omnichannel-tools-fix-row-{{ $i }}" class="hidden">
                @csrf
                <input type="hidden" name="warehouse_id" value="{{ $filterWarehouseId ?? '' }}" />
                <input type="hidden" name="sku" value="{{ $filterSku }}" />
                <input type="hidden" name="limit" value="{{ $filterLimit }}" />
                <input type="hidden" name="pairs[0][pick]" value="1" />
                <input type="hidden" name="pairs[0][warehouse_id]" value="{{ $dr['warehouse_id'] }}" />
                <input type="hidden" name="pairs[0][item_id]" value="{{ $dr['item_id'] }}" />
            </form>
            @endforeach
        </div>
        @elseif(! empty($meta['drift_preview_deferred']))
        <p class="text-sm text-gray-600 dark:text-gray-400" data-testid="omnichannel-tools-drift-deferred">
            Pilih filter (opsional) lalu klik <strong>Tampilkan selisih</strong> untuk memuat tabel.
        </p>
        @else
        <p class="text-sm text-gray-600 dark:text-gray-400" data-testid="omnichannel-tools-no-drift">Tidak ada selisih pada filter ini.</p>
        @endif

        @if(filled($meta['empty_ledger_hint'] ?? null))
        <p class="rounded border border-amber-200 bg-amber-50 px-2 py-1.5 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">{{ $meta['empty_ledger_hint'] }}</p>
        @endif

        @if(auth()->user()?->is_superadmin)
        <details class="rounded-lg border border-gray-200 dark:border-gray-700" data-testid="omnichannel-tools-advanced-options">
            <summary class="cursor-pointer px-3 py-2.5 text-sm font-medium text-gray-800 dark:text-gray-200">Opsi lanjutan (maintainer)</summary>
            <div class="space-y-4 border-t border-gray-100 p-3 dark:border-gray-700">
                <div class="rounded-lg border border-gray-100 bg-gray-50/80 p-3 text-xs text-gray-700 dark:border-gray-700 dark:bg-gray-900/40 dark:text-gray-300" data-testid="omnichannel-tools-diagnostics">
                    <p class="font-medium text-gray-800 dark:text-gray-200">Diagnostik (gudang fisik / forAvailableStock)</p>
                    <ul class="mt-2 list-inside list-disc space-y-1">
                        <li>Baris ledger reservasi: {{ (int) ($diag['reservation_ledger_rows'] ?? 0) }}
                            · raw Σ qty: {{ $fmtQty($diag['reservation_qty_raw_sum'] ?? 0) }}
                            · aktif Σ (target reconcile): {{ $fmtQty($diag['reservation_qty_active_sum'] ?? 0) }}</li>
                        <li><code>warehouse_item.on_order</code> Σ: {{ $fmtQty($diag['warehouse_item_on_order_sum'] ?? 0) }}
                            ({{ (int) ($diag['warehouse_item_pairs_on_order_gt_zero'] ?? 0) }} pasangan &gt; 0)</li>
                        <li>Order channel terbuka (eligible AWB, gudang terpetakan):
                            @if(! empty($diag['open_orders_diagnostic_skipped']))
                            <span class="text-gray-500">—</span>
                            <span class="text-[10px] text-gray-500">(pilih gudang di filter utama untuk hitung per gudang)</span>
                            @else
                            {{ is_numeric($diag['open_channel_orders_awb_eligible'] ?? null) ? (int) $diag['open_channel_orders_awb_eligible'] : '—' }}
                            · tanpa baris reservasi: {{ is_numeric($diag['open_orders_without_reservation_rows'] ?? null) ? (int) $diag['open_orders_without_reservation_rows'] : '—' }}
                            @if(! empty($diag['open_orders_scan_cap_reached']))
                            <span class="text-amber-700 dark:text-amber-300">(≥{{ number_format(10000) }} order dipindai — angka minimum)</span>
                            @endif
                            @endif
                        </li>
                    </ul>
                </div>

                <form method="post" action="{{ route('omnichannel.tools.backfill-reservations') }}"
                      class="rounded-lg border border-gray-200 p-3 dark:border-gray-700"
                      data-testid="omnichannel-tools-backfill-form"
                      onsubmit="return confirm(document.querySelector('[data-testid=omnichannel-tools-backfill-execute]')?.checked
                          ? 'Eksekusi backfill akan menulis reservasi + on_order (path webhook). Lanjut?'
                          : 'Dry-run backfill — tidak ada tulis DB. Lanjut?');">
                    @csrf
                    <input type="hidden" name="warehouse_id" value="{{ $filterWarehouseId ?? '' }}" />
                    <input type="hidden" name="limit" value="{{ $filterLimit }}" />
                    <p class="text-xs font-medium uppercase text-gray-500">Backfill reservasi</p>
                    <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Buat baris ledger hilang dari order terbuka (line tersimpan). Fetch API hanya saat eksekusi.</p>
                    <div class="mt-2 flex flex-wrap items-center gap-4 text-sm">
                        <label class="inline-flex items-center gap-2">
                            <input type="checkbox" name="fetch_order_lines" value="1" class="rounded border-gray-300" data-testid="omnichannel-tools-backfill-fetch" />
                            <span>Fetch order lines (API live)</span>
                        </label>
                        <label class="inline-flex items-center gap-2">
                            <input type="checkbox" name="execute" value="1" class="rounded border-gray-300" data-testid="omnichannel-tools-backfill-execute" />
                            <span>Eksekusi (tulis DB)</span>
                        </label>
                    </div>
                    <div class="mt-2 flex flex-wrap items-end gap-2">
                        <label class="flex flex-col gap-1">
                            <span class="text-xs font-medium uppercase text-gray-500">Konfirmasi eksekusi</span>
                            <input type="text" name="execute_confirm" placeholder="BACKFILL" autocomplete="off"
                                   class="{{ $formControlClassSm }} w-40" data-testid="omnichannel-tools-backfill-confirm" />
                        </label>
                        <button type="submit" class="h-9 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" data-testid="omnichannel-tools-backfill-submit">
                            Jalankan backfill
                        </button>
                    </div>
                </form>

                <form method="post" action="{{ route('omnichannel.tools.sync-on-order-from-ledger') }}"
                      class="rounded-lg border border-indigo-200 bg-indigo-50/40 p-3 dark:border-indigo-900/50 dark:bg-indigo-950/20"
                      data-testid="omnichannel-tools-ledger-sync-form"
                      x-data="{
                          execute: false,
                          canSubmitLedgerSync() {
                              if (!this.execute) return true;
                              return (this.$refs.ledgerSyncConfirm?.value ?? '').trim() === 'SYNC';
                          }
                      }">
                    @csrf
                    <input type="hidden" name="warehouse_id" value="{{ $filterWarehouseId ?? '' }}" />
                    <input type="hidden" name="sku" value="{{ $filterSku }}" />
                    <input type="hidden" name="limit" value="{{ $filterLimit }}" />
                    <p class="text-xs font-medium uppercase text-indigo-900 dark:text-indigo-200">Sync on_order dari ledger aktif</p>
                    <p class="mt-1 text-xs text-gray-700 dark:text-gray-300">
                        Bulk ledger sync untuk seluruh drift pada filter gudang (bukan per baris terpilih).
                    </p>
                    <div class="mt-2 flex flex-wrap items-center gap-4 text-sm">
                        <label class="inline-flex items-center gap-2">
                            <input type="checkbox" name="execute" value="1" class="rounded border-gray-300" x-model="execute" data-testid="omnichannel-tools-ledger-sync-execute" />
                            <span>Eksekusi tulis on_order</span>
                        </label>
                    </div>
                    <div class="mt-2 flex flex-wrap items-end gap-2">
                        <label class="flex flex-col gap-1">
                            <span class="text-xs font-medium uppercase text-gray-500">Konfirmasi SYNC</span>
                            <input type="text" name="execute_confirm" x-ref="ledgerSyncConfirm" placeholder="SYNC" autocomplete="off"
                                   class="{{ $formControlClassSm }} w-32" data-testid="omnichannel-tools-ledger-sync-confirm" />
                        </label>
                        <button type="submit"
                                class="h-9 rounded-lg px-4 text-sm font-medium text-white"
                                :class="execute ? 'bg-indigo-700 hover:bg-indigo-800' : 'bg-blue-700 hover:bg-blue-800'"
                                :disabled="!canSubmitLedgerSync()"
                                @click="if (execute && !confirm('Yakin menyetel on_order dari ledger aktif? Quantity fisik tidak berubah.')) { $event.preventDefault(); }"
                                data-testid="omnichannel-tools-ledger-sync-submit">
                            <span x-text="execute ? 'Sync dari ledger' : 'Preview ledger sync (dry-run)'"></span>
                        </button>
                    </div>
                </form>

                <form method="post" action="{{ route('omnichannel.tools.apply-reconcile') }}"
                      class="rounded-lg border border-red-200 bg-red-50/30 p-3 dark:border-red-900/50 dark:bg-red-950/20"
                      data-testid="omnichannel-tools-apply-form"
                      x-data="{
                          execute: false,
                          force: false,
                          canSubmitApply() {
                              if (!this.execute) return true;
                              const apply = (this.$refs.applyConfirm?.value ?? '').trim() === 'APPLY';
                              const forceOk = !this.force || (this.$refs.forceConfirm?.value ?? '').trim() === 'FORCE';
                              return apply && forceOk;
                          }
                      }">
                    @csrf
                    <input type="hidden" name="warehouse_id" value="{{ $filterWarehouseId ?? '' }}" />
                    <input type="hidden" name="sku" value="{{ $filterSku }}" />
                    <input type="hidden" name="limit" value="{{ $filterLimit }}" />
                    <p class="text-xs font-medium uppercase text-red-800 dark:text-red-300">Apply reconcile (bulk dry-run / APPLY+FORCE)</p>
                    <p class="mt-1 text-xs text-gray-700 dark:text-gray-300">Tanpa force: hanya menaikkan <code>on_order</code>. Force mengizinkan penurunan untuk semua drift pada filter.</p>
                    <div class="mt-2 flex flex-wrap items-center gap-4 text-sm">
                        <label class="inline-flex items-center gap-2">
                            <input type="checkbox" name="force" value="1" class="rounded border-gray-300" x-model="force" data-testid="omnichannel-tools-apply-force" />
                            <span>Force (izinkan turun)</span>
                        </label>
                        <label class="inline-flex items-center gap-2">
                            <input type="checkbox" name="execute" value="1" class="rounded border-gray-300" x-model="execute" data-testid="omnichannel-tools-apply-execute" />
                            <span>Eksekusi tulis on_order</span>
                        </label>
                    </div>
                    <div class="mt-2 flex flex-wrap items-end gap-2">
                        <label class="flex flex-col gap-1">
                            <span class="text-xs font-medium uppercase text-gray-500">Konfirmasi APPLY</span>
                            <input type="text" name="execute_confirm" x-ref="applyConfirm" placeholder="APPLY" autocomplete="off"
                                   class="{{ $formControlClassSm }} w-32" data-testid="omnichannel-tools-apply-confirm" />
                        </label>
                        <label class="flex flex-col gap-1" x-show="force" x-cloak>
                            <span class="text-xs font-medium uppercase text-gray-500">Konfirmasi FORCE</span>
                            <input type="text" name="force_confirm" x-ref="forceConfirm" placeholder="FORCE" autocomplete="off"
                                   class="{{ $formControlClassSm }} w-32" data-testid="omnichannel-tools-force-confirm" />
                        </label>
                        <button type="submit"
                                class="h-9 rounded-lg px-4 text-sm font-medium text-white"
                                :class="execute ? 'bg-red-700 hover:bg-red-800' : 'bg-blue-700 hover:bg-blue-800'"
                                :disabled="!canSubmitApply()"
                                @click="if (execute && !confirm('Yakin menulis warehouse_item.on_order?')) { $event.preventDefault(); }"
                                data-testid="omnichannel-tools-apply-submit">
                            <span x-text="execute ? 'Apply reconcile' : 'Preview apply (dry-run)'"></span>
                        </button>
                    </div>
                </form>
            </div>
        </details>
        @endif
    </div>
</section>