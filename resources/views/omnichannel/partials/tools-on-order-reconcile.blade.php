@php
require resource_path('views/partials/form-control-class-vars.php');
$diag = is_array($diagnostics ?? null) ? $diagnostics : [];
$rows = is_array($driftRows ?? null) ? $driftRows : [];
$meta = is_array($driftMeta ?? null) ? $driftMeta : [];
$fmtQty = static function (float|int|string|null $n): string {
    $f = (float) ($n ?? 0);
    if (abs($f - round($f)) < 0.0001) {
        return (string) (int) round($f);
    }
    return rtrim(rtrim(number_format($f, 2, '.', ''), '0'), '.');
};
@endphp

<section class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-tools-on-order-reconcile">
    <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
        <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">On order reconcile</h2>
        <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
            Menyelaraskan <code>warehouse_item.on_order</code> dengan ledger <code>marketplace_on_order_reservations</code> saja
            — tidak membangun dari riwayat transaksi. Default <strong>dry-run</strong> sampai Anda konfirmasi apply/backfill.
        </p>
        <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">
            Jika ledger kosong untuk order terbuka, jalankan <strong>Backfill reservasi</strong> dulu (opsional fetch line dari API).
        </p>
    </div>

    <div class="space-y-4 p-3 sm:p-4">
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
                    <span class="text-[10px] text-gray-500">(isi <code>warehouse_id</code> lalu Preview untuk hitung per gudang; diabaikan pada muatan awal agar halaman cepat)</span>
                    @else
                    {{ is_numeric($diag['open_channel_orders_awb_eligible'] ?? null) ? (int) $diag['open_channel_orders_awb_eligible'] : '—' }}
                    · tanpa baris reservasi: {{ is_numeric($diag['open_orders_without_reservation_rows'] ?? null) ? (int) $diag['open_orders_without_reservation_rows'] : '—' }}
                    @if(! empty($diag['open_orders_scan_cap_reached']))
                    <span class="text-amber-700 dark:text-amber-300">(≥{{ number_format(10000) }} order dipindai — angka minimum; naikkan filter gudang)</span>
                    @endif
                    @endif
                </li>
            </ul>
            @if(filled($meta['empty_ledger_hint'] ?? null))
            <p class="mt-2 rounded border border-amber-200 bg-amber-50 px-2 py-1.5 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">{{ $meta['empty_ledger_hint'] }}</p>
            @endif
        </div>

        <form method="post" action="{{ route('omnichannel.tools.preview-drift') }}" class="rounded-lg border border-gray-200 p-3 dark:border-gray-700" data-testid="omnichannel-tools-preview-form">
            @csrf
            <p class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">Preview drift</p>
            <div class="mt-2 flex flex-wrap items-end gap-2">
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-medium uppercase text-gray-500">warehouse_id</span>
                    <input type="number" name="warehouse_id" min="1" value="{{ old('warehouse_id', $filters['warehouse_id'] ?? '') }}"
                           class="{{ $formControlClassSm }} w-28" data-testid="omnichannel-tools-filter-warehouse-id" />
                </label>
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-medium uppercase text-gray-500">item_id</span>
                    <input type="number" name="item_id" min="1" value="{{ old('item_id', $filters['item_id'] ?? '') }}"
                           class="{{ $formControlClassSm }} w-28" data-testid="omnichannel-tools-filter-item-id" />
                </label>
                <label class="flex flex-col gap-1">
                    <span class="text-xs font-medium uppercase text-gray-500">limit</span>
                    <input type="number" name="limit" min="1" max="500" value="{{ old('limit', $filters['limit'] ?? '') }}"
                           class="{{ $formControlClassSm }} w-24" data-testid="omnichannel-tools-filter-limit" />
                </label>
                <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-tools-preview-submit">
                    Preview
                </button>
            </div>
            <p class="mt-2 text-[10px] text-gray-500">Memuat halaman dengan filter; tabel drift di bawah selalu dry-run (baca saja).</p>
        </form>

        @if($rows !== [])
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700" data-testid="omnichannel-tools-drift-table-wrap">
            <p class="border-b border-gray-100 bg-gray-50 px-3 py-2 text-xs text-gray-600 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-400">
                {{ (int) ($meta['count'] ?? count($rows)) }} baris drift
                @if((int) ($meta['requires_force_count'] ?? 0) > 0)
                · {{ (int) $meta['requires_force_count'] }} butuh force untuk menurunkan
                @endif
            </p>
            <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                <thead class="bg-gray-50 text-left text-[10px] font-semibold uppercase text-gray-500 dark:bg-gray-900/50">
                    <tr>
                        <th class="px-3 py-2">SKU</th>
                        <th class="px-3 py-2">Gudang</th>
                        <th class="px-3 py-2">Current</th>
                        <th class="px-3 py-2">Target</th>
                        <th class="px-3 py-2">Δ</th>
                        <th class="px-3 py-2">Force?</th>
                        <th class="px-3 py-2">Stale excl.</th>
                        <th class="px-3 py-2">Cancel excl.</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach($rows as $dr)
                    <tr class="text-gray-800 dark:text-gray-200">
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
                        <td class="px-3 py-1.5">{{ $dr['current_on_order'] }}</td>
                        <td class="px-3 py-1.5">{{ $dr['target_on_order'] }}</td>
                        <td class="px-3 py-1.5 font-medium">{{ $dr['delta'] }}</td>
                        <td class="px-3 py-1.5">{{ ($dr['requires_force'] ?? false) ? 'ya' : '—' }}</td>
                        <td class="px-3 py-1.5">{{ $dr['stale_reservation_qty'] ?? '—' }}</td>
                        <td class="px-3 py-1.5">{{ $dr['cancelled_reservation_qty'] ?? '—' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @elseif(! empty($meta['drift_preview_deferred']))
        <p class="text-sm text-gray-600 dark:text-gray-400" data-testid="omnichannel-tools-drift-deferred">
            Tabel drift tidak dimuat otomatis. Isi <code class="text-xs">warehouse_id</code> / <code class="text-xs">item_id</code> / <code class="text-xs">limit</code> lalu klik <strong>Preview</strong> (default 100 baris).
        </p>
        @else
        <p class="text-sm text-gray-600 dark:text-gray-400" data-testid="omnichannel-tools-no-drift">Tidak ada drift pada filter ini.</p>
        @endif

        <form method="post" action="{{ route('omnichannel.tools.backfill-reservations') }}"
              class="rounded-lg border border-gray-200 p-3 dark:border-gray-700"
              data-testid="omnichannel-tools-backfill-form"
              onsubmit="return confirm(document.querySelector('[data-testid=omnichannel-tools-backfill-execute]')?.checked
                  ? 'Eksekusi backfill akan menulis reservasi + on_order (path webhook). Lanjut?'
                  : 'Dry-run backfill — tidak ada tulis DB. Lanjut?');">
            @csrf
            <input type="hidden" name="warehouse_id" value="{{ $filters['warehouse_id'] ?? '' }}" />
            <input type="hidden" name="limit" value="{{ $filters['limit'] ?? '' }}" />
            <p class="text-xs font-medium uppercase text-gray-500">Backfill reservasi</p>
            <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Buat baris ledger hilang dari order terbuka (line tersimpan). Centang fetch hanya saat eksekusi — memanggil API TikTok/Shopee.</p>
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
            <input type="hidden" name="warehouse_id" value="{{ $filters['warehouse_id'] ?? '' }}" />
            <input type="hidden" name="item_id" value="{{ $filters['item_id'] ?? '' }}" />
            <input type="hidden" name="limit" value="{{ $filters['limit'] ?? '' }}" />
            <p class="text-xs font-medium uppercase text-indigo-900 dark:text-indigo-200">Sync on_order dari ledger aktif</p>
            <p class="mt-1 text-xs text-gray-700 dark:text-gray-300">
                Menyetel <code>warehouse_item.on_order</code> langsung ke Σ <code>marketplace_on_order_reservations</code> aktif
                (sama dengan <code>php artisan omnichannel:sync-on-order-from-ledger</code>).
                Orphan <code>on_order &gt; 0</code> tanpa reservasi aktif diturunkan ke <strong>0</strong>.
                <strong>Tidak</strong> mengubah <code>warehouse_item.quantity</code> fisik.
                Hanya memproses pasangan yang drift (cepat untuk WTC / banyak SKU).
            </p>
            <p class="mt-1 text-[10px] text-gray-500">Filter gudang / item_id dari form Preview di atas ikut dipakai (kosong = semua gudang fisik).</p>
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
            <input type="hidden" name="warehouse_id" value="{{ $filters['warehouse_id'] ?? '' }}" />
            <input type="hidden" name="item_id" value="{{ $filters['item_id'] ?? '' }}" />
            <input type="hidden" name="limit" value="{{ $filters['limit'] ?? '' }}" />
            <p class="text-xs font-medium uppercase text-red-800 dark:text-red-300">Apply reconcile</p>
            <p class="mt-1 text-xs text-gray-700 dark:text-gray-300">Tanpa force: hanya menaikkan <code>on_order</code> menuju target. Force mengizinkan penurunan/pembersihan.</p>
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
</section>