@php
/** @var array<string, mixed>|null $stockPost */
$stockPost = $stockPost ?? null;
/** @var array<string, mixed>|null $manualPost */
$manualPost = $manualPost ?? null;
/** @var array<string, mixed>|null $flexiManualPost */
$flexiManualPost = $flexiManualPost ?? null;
$canMarkFinished = $canMarkFinished ?? false;
@endphp
@if(is_array($stockPost) && !empty($stockPost['show']))
<div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800/30"
     data-testid="omnichannel-order-stock-post-panel">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="text-[10px] font-semibold uppercase text-gray-500">Stock &amp; post</p>
        <span class="flex flex-wrap gap-2">
            <a href="{{ route('omnichannel.orders.stock-post-panduan-pdf') }}"
               class="text-[10px] font-medium text-blue-700 hover:underline"
               data-testid="omnichannel-stock-post-panel-panduan-pdf">Panduan tombol (PDF)</a>
            <a href="{{ route('omnichannel.orders.errors-panduan-pdf') }}"
               class="text-[10px] font-medium text-amber-800 hover:underline"
               data-testid="omnichannel-stock-post-panel-errors-panduan-pdf">Panduan error SKU &amp; stok (PDF)</a>
        </span>
    </div>
    <p class="mt-1 text-[11px] text-gray-600">
        <span class="font-medium">Native post</span> memeriksa stok fisik (<code class="text-[10px]">warehouse_item.quantity</code>) saja — bukan sellable listing.
        Sellable marketplace ≈ fisik − on_order − buffer listing (buffer dari Omnichannel → Settings).
    </p>

    @if(!empty($stockPost['post_sell_waiting']))
    <div class="mt-2 rounded border border-sky-200 bg-sky-50 px-2 py-1.5 text-[11px] text-sky-900"
         data-testid="omnichannel-order-post-sell-waiting">
        {{ $stockPost['post_sell_block_reason'] }}
    </div>
    @elseif(!empty($stockPost['post_sell_block_reason']))
    <div class="mt-2 rounded border border-amber-200 bg-amber-50 px-2 py-1.5 text-[11px] text-amber-900"
         data-testid="omnichannel-order-post-sell-block-reason">
        <p>
            <span class="font-medium">Native post diblokir:</span> {{ $stockPost['post_sell_block_reason'] }}
        </p>
        @include('omnichannel.partials.order-post-fix-actions-buttons', [
            'actions' => $stockPost['order_fix_actions'] ?? [],
            'size' => 'md',
            'wrapperTestId' => 'omnichannel-order-post-fix-actions',
        ])
    </div>
    @elseif(!empty($stockPost['can_repair_post_sell_status']) && !empty($stockPost['repair_post_sell_status_url']))
    <div class="mt-2 rounded border border-amber-100 bg-amber-50/50 px-2 py-1.5 text-[11px] text-amber-900"
         data-testid="omnichannel-order-post-sell-repair-hint">
        <p class="text-gray-700">Flag KPI native post mungkin usang — perbarui dari database &amp; diagnose live.</p>
    </div>
    @endif

    @if(!empty($stockPost['can_repair_post_sell_status']) && !empty($stockPost['repair_post_sell_status_url']))
    <form method="POST"
          action="{{ $stockPost['repair_post_sell_status_url'] }}"
          class="mt-2"
          data-testid="omnichannel-repair-post-sell-status-form">
        @csrf
        <button type="submit"
                class="inline-flex h-8 items-center rounded-lg border border-amber-300 bg-white px-3 text-[11px] font-medium text-amber-900 hover:bg-amber-50"
                data-testid="omnichannel-repair-post-sell-status">
            Perbarui status native post
        </button>
    </form>
    @endif

  @if(!empty($stockPost['warehouse']['name']))
    <p class="mt-2 text-[11px] text-gray-600">
        Gudang:
        @if(!empty($stockPost['warehouse']['url']))
        <a href="{{ $stockPost['warehouse']['url'] }}"
           class="font-semibold text-blue-700 hover:underline"
           data-testid="omnichannel-order-stock-post-warehouse-link">{{ $stockPost['warehouse']['name'] }}</a>
        @else
        <strong>{{ $stockPost['warehouse']['name'] }}</strong>
        @endif
        <span class="text-gray-400">(#{{ $stockPost['warehouse']['id'] ?? '—' }})</span>
    </p>
    @endif

    @if(!empty($stockPost['order_fix_actions']) && empty($stockPost['post_sell_block_reason']))
    @include('omnichannel.partials.order-post-fix-actions-strip', [
        'actions' => $stockPost['order_fix_actions'],
        'stripTestId' => 'omnichannel-order-post-fix-actions-strip',
    ])
    @endif

    @if(empty($stockPost['lines']))
    <p class="mt-2 text-[11px] text-gray-500">Tidak ada baris reservasi/shadow untuk order ini — perkaya line sebelum post.</p>
    @else
    <div class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[36rem] text-left text-[11px]" data-testid="omnichannel-order-stock-post-table">
            <thead>
                <tr class="border-b border-gray-100 text-[10px] uppercase text-gray-500">
                    <th class="py-1 pr-2">Line MP</th>
                    <th class="py-1 pr-2">SKU Aria</th>
                    <th class="py-1 pr-2 text-right">Fisik</th>
                    <th class="py-1 pr-2 text-right">on_order</th>
                    <th class="py-1 pr-2 text-right">Reservasi order</th>
                    <th class="py-1 pr-2 text-right">Sellable†</th>
                    <th class="py-1 pr-2 text-right">Butuh</th>
                </tr>
            </thead>
            <tbody>
                @foreach($stockPost['lines'] as $line)
                <tr class="border-b border-gray-50 align-top" data-testid="omnichannel-order-stock-post-line">
                    <td class="py-1.5 pr-2 font-mono text-[10px]">{{ $line['marketplace_line_id'] ?? '—' }}</td>
                    <td class="py-1.5 pr-2">
                        @if(!empty($line['item_code_url']))
                        <a href="{{ $line['item_code_url'] }}"
                           class="font-mono text-blue-600 hover:underline @if(!empty($line['item_code'])) font-medium @endif"
                           data-testid="omnichannel-order-stock-post-sku-link">{{ !empty($line['item_code']) ? $line['item_code'] : $line['marketplace_sku'] }}</a>
                        @elseif(!empty($line['item_code']))
                        <span class="font-mono font-medium">{{ $line['item_code'] }}</span>
                        @elseif(!empty($line['marketplace_sku']))
                        <span class="font-mono text-gray-500">{{ $line['marketplace_sku'] }}</span>
                        @else
                        —
                        @endif
                        @if(!empty($line['match_error']))
                        <p class="mt-0.5 text-[10px] text-red-700">{{ $line['match_error'] }}</p>
                        @endif
                        @if(!empty($line['fix_actions']))
                        <div class="mt-1 flex flex-wrap gap-1.5" data-testid="omnichannel-line-post-fix-actions">
                            @foreach($line['fix_actions'] as $action)
                            <a href="{{ $action['url'] }}"
                               title="{{ $action['description'] ?? '' }}"
                               data-testid="omnichannel-line-fix-{{ $action['id'] }}"
                               class="@if(($action['style'] ?? 'primary') === 'secondary') inline-flex h-7 items-center rounded-md border border-gray-300 bg-white px-2 text-[10px] font-medium text-gray-700 hover:bg-gray-50 @else inline-flex h-7 items-center rounded-md bg-blue-700 px-2 text-[10px] font-medium text-white hover:bg-blue-800 @endif">
                                {{ $action['label'] }}
                            </a>
                            @endforeach
                        </div>
                        @elseif(!empty($line['item_links_url']))
                        <a href="{{ $line['item_links_url'] }}"
                           class="mt-1 inline-flex h-7 items-center rounded-md bg-blue-700 px-2 text-[10px] font-medium text-white hover:bg-blue-800">Hubungkan di Item links</a>
                        @endif
                        @if(!empty($line['physical_short_for_native_post']))
                        <p class="mt-0.5 text-[10px] text-amber-800">Fisik &lt; qty order — native post akan ditolak.</p>
                        @endif
                        @if(!empty($line['on_order_actions']['show']))
                        @php $oa = $line['on_order_actions']; @endphp
                        <div class="mt-1.5 rounded border border-amber-200 bg-amber-50/80 px-2 py-1.5"
                             data-testid="omnichannel-order-on-order-actions">
                            @if(!empty($oa['global_drift']))
                            <p class="text-[10px] text-amber-900">
                                Drift on_order gudang
                                @if($oa['target_on_order'] !== null)
                                — target ledger {{ number_format((float) $oa['target_on_order'], 2, '.', '') }}
                                (Δ {{ number_format((float) ($oa['delta_on_order'] ?? 0), 2, '.', '') }})
                                @endif
                            </p>
                            @endif
                            @if(!empty($oa['stale_order_reservation']))
                            <p class="text-[10px] text-amber-900">Reservasi order ini masih tersimpan setelah native post (usang).</p>
                            @endif
                            <div class="mt-1 flex flex-wrap gap-1.5">
                                @if(!empty($oa['can_reconcile_sku']) && !empty($oa['reconcile_url']))
                                <form method="POST"
                                      action="{{ $oa['reconcile_url'] }}"
                                      class="inline"
                                      data-testid="omnichannel-reconcile-on-order-line-form"
                                      onsubmit="@if(!empty($oa['reconcile_requires_force']))return confirm('Turunkan on_order ke nilai ledger? Centang Force di Tools jika perlu konfirmasi FORCE.');@elseif(!empty($oa['reconcile_one_click']))return confirm('Selaraskan on_order SKU ini dengan Σ reservasi aktif (ledger)?');@else return confirm('Jalankan reconcile SKU ini?');@endif">
                                    @csrf
                                    <input type="hidden" name="warehouse_id" value="{{ (int) $oa['warehouse_id'] }}">
                                    <input type="hidden" name="item_id" value="{{ (int) $oa['item_id'] }}">
                                    @if(!empty($oa['reconcile_requires_force']))
                                    <input type="hidden" name="force" value="1">
                                    <input type="text"
                                           name="force_confirm"
                                           placeholder="FORCE"
                                           class="mr-1 h-7 w-16 rounded border border-gray-300 px-1 text-[10px]"
                                           data-testid="omnichannel-reconcile-force-confirm"
                                           aria-label="Ketik FORCE">
                                    @endif
                                    <button type="submit"
                                            class="inline-flex h-7 items-center rounded-md bg-amber-800 px-2 text-[10px] font-medium text-white hover:bg-amber-900"
                                            data-testid="omnichannel-reconcile-on-order-line-submit">
                                        Reconcile SKU
                                    </button>
                                </form>
                                @endif
                                @if(!empty($stockPost['can_release_stale_reservations']) && !empty($oa['stale_order_reservation']) && !empty($stockPost['release_stale_reservations_url']))
                                <form method="POST"
                                      action="{{ $stockPost['release_stale_reservations_url'] }}"
                                      class="inline"
                                      data-testid="omnichannel-release-stale-reservations-form"
                                      onsubmit="return confirm('Hapus baris reservasi usang untuk order ini saja? Lalu reconcile SKU jika kolom on_order masih salah.')">
                                    @csrf
                                    <input type="hidden" name="item_id" value="{{ (int) $oa['item_id'] }}">
                                    <button type="submit"
                                            class="inline-flex h-7 items-center rounded-md border border-amber-400 bg-white px-2 text-[10px] font-medium text-amber-900 hover:bg-amber-50"
                                            data-testid="omnichannel-release-stale-reservations-submit">
                                        Hapus reservasi usang
                                    </button>
                                </form>
                                @endif
                                @if(!empty($stockPost['tools_on_order_url']) && !empty($oa['tools_url']))
                                <a href="{{ $oa['tools_url'] }}"
                                   class="inline-flex h-7 items-center rounded-md border border-gray-300 bg-white px-2 text-[10px] font-medium text-gray-700 hover:bg-gray-50"
                                   data-testid="omnichannel-on-order-tools-link">Tools (SKU)</a>
                                @endif
                            </div>
                        </div>
                        @endif
                    </td>
                    <td class="py-1.5 pr-2 text-right font-mono">
                        @if($line['physical_qty'] !== null)
                        {{ number_format((float) $line['physical_qty'], 2, '.', '') }}
                        @else
                        —
                        @endif
                    </td>
                    <td class="py-1.5 pr-2 text-right font-mono">
                        @if($line['on_order'] !== null)
                        {{ number_format((float) $line['on_order'], 2, '.', '') }}
                        @else
                        —
                        @endif
                    </td>
                    <td class="py-1.5 pr-2 text-right font-mono">
                        @if($line['reservation_qty'] !== null)
                        {{ number_format((float) $line['reservation_qty'], 2, '.', '') }}
                        @else
                        —
                        @endif
                    </td>
                    <td class="py-1.5 pr-2 text-right font-mono text-gray-700">
                        @if($line['sellable_listing_hint'] !== null)
                        {{ number_format((float) $line['sellable_listing_hint'], 2, '.', '') }}
                        @else
                        —
                        @endif
                    </td>
                    <td class="py-1.5 text-right font-mono">{{ number_format((float) ($line['qty_needed'] ?? 0), 2, '.', '') }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        <p class="mt-1 text-[10px] text-gray-500">
            † Sellable listing = fisik − on_order − buffer {{ (int) ($stockPost['listing_buffer'] ?? 0) }} (Shopee low-stock threshold).
            Drift on_order: pakai <strong>Reconcile SKU</strong> di baris (ledger) — bulk/backfill di
            @if(!empty($stockPost['tools_on_order_url']))
            <a href="{{ $stockPost['tools_on_order_url'] }}" class="text-blue-700 hover:underline">Omnichannel → Tools</a>.
            @else
            Omnichannel → Tools (izin <code class="text-[10px]">omnichannel-tools</code>).
            @endif
        </p>
    </div>
    @endif

    @if(!empty($stockPost['ops_manually_finished_at']))
    <p class="mt-3 rounded border border-green-200 bg-green-50 px-2 py-1.5 text-[11px] text-green-900"
       data-testid="omnichannel-order-ops-manually-finished-badge">
        <span class="font-medium">Ditandai selesai</span> oleh ops
        <span class="text-green-800">({{ $stockPost['ops_manually_finished_at'] }})</span>
        @if(!empty($stockPost['ops_manually_finished_note']))
        <span data-testid="omnichannel-order-ops-manually-finished-note">{{ $stockPost['ops_manually_finished_note'] }}</span>
        @endif
    </p>
    @elseif($canMarkFinished && !empty($stockPost['can_mark_finished']) && !empty($stockPost['mark_finished_url']))
    <div class="mt-3 border-t border-gray-100 pt-3 dark:border-gray-700"
         data-testid="omnichannel-order-mark-finished-actions">
        <form method="POST"
              action="{{ $stockPost['mark_finished_url'] }}"
              onsubmit="return confirm('{{ ($stockPost['finish_mode'] ?? null) === 'without_sell' ? 'Tutup order ini TANPA SELL? Penjualannya tidak akan tercatat otomatis.' : 'Tandai order ini selesai? Tidak ada SELL / retur yang diposting.' }}')">
            @csrf
            @if(($stockPost['finish_mode'] ?? null) === 'check')
            <p class="mb-2 max-w-md text-[11px] text-gray-600" data-testid="omnichannel-order-finish-check-hint">Order ini belum dikirim. Aria cek dulu ke marketplace: kalau sudah batal, error hilang dan stoknya kembali; kalau masih aktif, order tidak ditutup.</p>
            @endif
            @if(($stockPost['finish_mode'] ?? null) === 'without_sell')
            <div class="mb-2 max-w-md rounded border border-amber-300 bg-amber-50 px-2 py-1.5 text-[11px] text-amber-950"
                 data-testid="omnichannel-order-finish-without-sell-warning">
                <p><strong>Order ini belum punya SELL.</strong> Kalau barangnya sudah keluar, jangan ditutup: klik <strong>Sudah diserahkan kurir</strong> supaya SELL diposting otomatis (order batal: <strong>Buat Transaksi Manual</strong>).</p>
                <label class="mt-1 flex items-start gap-1.5">
                    <input type="checkbox" name="without_sell" value="1" required
                           class="mt-0.5 h-3.5 w-3.5 rounded border-gray-300"
                           data-testid="omnichannel-order-finish-without-sell-checkbox">
                    <span><strong>Tutup tanpa SELL.</strong> Penjualannya tidak akan tercatat otomatis, dan unitnya tetap di on order.</span>
                </label>
            </div>
            @endif
            <label class="block text-[10px] text-gray-600" for="omnichannel-mark-finished-note">Catatan ops (opsional)</label>
            <input type="text"
                   name="note"
                   id="omnichannel-mark-finished-note"
                   maxlength="255"
                   class="mt-1 w-full max-w-md rounded border border-gray-300 px-2 py-1 text-[11px]"
                   placeholder="mis. Invoice sudah ada di Aria">
            <button type="submit"
                    class="mt-2 inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-4 text-[11px] font-medium text-gray-800 hover:bg-gray-50"
                    data-testid="omnichannel-mark-finished-submit">
                Tandai selesai
            </button>
        </form>
    </div>
    @endif

    @if(is_array($flexiManualPost) && !empty($flexiManualPost['can_offer']))
    <div class="mt-3 border-t border-orange-100 pt-3 dark:border-orange-900/40" data-testid="omnichannel-order-flexi-manual-post-actions">
        @if(!empty($flexiManualPost['can_post']) && !empty($flexiManualPost['post_url']))
        <form method="POST"
              action="{{ $flexiManualPost['post_url'] }}"
              onsubmit="return confirm('Buka form SELL FLEXI dari gudang staging dengan data escrow Shopee?')">
            @csrf
            <button type="submit"
                    class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-orange-700 px-4 text-[11px] font-medium text-white hover:bg-orange-800"
                    data-testid="omnichannel-flexi-manual-post-sell">
                Buat Transaksi Manual (FLEXI)
            </button>
        </form>
        <p class="mt-1 text-[10px] text-gray-600">Stok &amp; sender = gudang staging FLEXI (bukan gudang online pickup). Nominal SELL memakai penghasilan IDR dari escrow Shopee (sering baru tersedia beberapa minggu setelah order).</p>
        @else
        <p class="rounded border border-amber-200 bg-amber-50 px-2 py-1.5 text-[11px] text-amber-900"
           data-testid="omnichannel-flexi-manual-post-block">
            {{ $flexiManualPost['block_reason'] ?? 'SELL FLEXI ditahan — tunggu escrow IDR tersedia di Shopee (get_escrow_detail).' }}
        </p>
        @endif
    </div>
    @endif

    @if(is_array($manualPost) && !empty($manualPost['can_offer']))
    <div class="mt-3 border-t border-gray-100 pt-3 dark:border-gray-700" data-testid="omnichannel-order-manual-post-actions">
        @if(!empty($manualPost['can_post']) && !empty($manualPost['post_url']))
        <form method="POST"
              action="{{ $manualPost['post_url'] }}"
              onsubmit="return confirm('Proses order ini menjadi transaksi SELL Aria? (Manual native post)')">
            @csrf
            <button type="submit"
                    class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-blue-700 px-4 text-[11px] font-medium text-white hover:bg-blue-800"
                    data-testid="omnichannel-manual-post-sell">
                Buat Transaksi Manual
            </button>
        </form>
        @else
        <button type="button"
                disabled
                title="{{ $manualPost['block_reason'] ?? 'Native post diblokir' }}"
                class="inline-flex h-9 cursor-not-allowed items-center gap-1.5 rounded-lg bg-blue-700 px-4 text-[11px] font-medium text-white opacity-50"
                data-testid="omnichannel-manual-post-sell">
            Buat Transaksi Manual
        </button>
        @if(!empty($manualPost['block_reason']))
        <p class="mt-1 text-[10px] text-amber-800">{{ $manualPost['block_reason'] }}</p>
        @endif
        @if(!empty($stockPost['order_fix_actions']))
        @include('omnichannel.partials.order-post-fix-actions-strip', [
            'actions' => $stockPost['order_fix_actions'],
            'stripTestId' => 'omnichannel-manual-post-order-fix-actions-strip',
        ])
        @endif
        @if(!empty($manualPost['can_repair_post_sell_status']) && !empty($manualPost['repair_post_sell_status_url']))
        <form method="POST"
              action="{{ $manualPost['repair_post_sell_status_url'] }}"
              class="mt-2"
              data-testid="omnichannel-manual-post-repair-status-form">
            @csrf
            <button type="submit"
                    class="inline-flex h-8 items-center rounded-lg border border-amber-300 bg-white px-3 text-[10px] font-medium text-amber-900 hover:bg-amber-50"
                    data-testid="omnichannel-manual-post-repair-status">
                Perbarui status native post
            </button>
        </form>
        @endif
        @endif
        @if(!empty($manualPost['can_manual_sell_entry']) && !empty($manualPost['manual_sell_entry_url']))
        <form method="POST"
              action="{{ $manualPost['manual_sell_entry_url'] }}"
              class="mt-2"
              onsubmit="return confirm('Buka form SELL manual dengan invoice dan baris order ini? (submit_type manual — bukan native post otomatis)')">
            @csrf
            <button type="submit"
                    class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-blue-700 bg-white px-4 text-[11px] font-medium text-blue-800 hover:bg-blue-50"
                    data-testid="omnichannel-manual-sell-entry">
                Buat SELL manual
            </button>
        </form>
        <p class="mt-1 text-[10px] text-gray-600">Untuk order dibatalkan / tanpa SELL native — kurangi stok fisik lewat transaksi manual, lalu verifikasi retur di Returns.</p>
        @elseif(!empty($manualPost['manual_sell_entry_block']))
        <p class="mt-2 text-[10px] text-amber-800" data-testid="omnichannel-manual-sell-entry-block">{{ $manualPost['manual_sell_entry_block'] }}</p>
        @endif
        @if(!empty($manualPost['can_partial_return_entry']) && !empty($manualPost['partial_return_entry_url']))
        <form method="POST"
              action="{{ $manualPost['partial_return_entry_url'] }}"
              class="mt-2"
              onsubmit="return confirm('Buka form RETURN partial (RT-invoice sell) dengan qty bisa diedit?')">
            @csrf
            <button type="submit"
                    class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-violet-700 bg-white px-4 text-[11px] font-medium text-violet-800 hover:bg-violet-50"
                    data-testid="omnichannel-partial-return-entry">
                Buat RETURN partial
            </button>
        </form>
        <p class="mt-1 text-[10px] text-gray-600">Contoh: customer beli 2pc sama SKU, retur 1pc — ubah qty di form transaksi.</p>
        @elseif(filled($manualPost['partial_return_entry_block'] ?? null))
        <p class="mt-2 text-[10px] text-violet-900/80" data-testid="omnichannel-partial-return-entry-block">{{ $manualPost['partial_return_entry_block'] }}</p>
        @endif
    </div>
    @elseif(is_array($manualPost) && (!empty($manualPost['can_manual_sell_entry']) || filled($manualPost['manual_sell_entry_block'] ?? null) || !empty($manualPost['can_partial_return_entry']) || filled($manualPost['partial_return_entry_block'] ?? null)))
    <div class="rounded-xl border border-gray-200 bg-white p-3 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
         data-testid="omnichannel-order-manual-sell-entry-only">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500">Stok &amp; SELL manual</h3>
        @if(!empty($manualPost['can_manual_sell_entry']) && !empty($manualPost['manual_sell_entry_url']))
        <form method="POST"
              action="{{ $manualPost['manual_sell_entry_url'] }}"
              class="mt-2"
              onsubmit="return confirm('Buka form SELL manual dengan invoice dan baris order ini?')">
            @csrf
            <button type="submit"
                    class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-blue-700 px-4 text-[11px] font-medium text-white hover:bg-blue-800"
                    data-testid="omnichannel-manual-sell-entry">
                Buat SELL manual
            </button>
        </form>
        @elseif(filled($manualPost['manual_sell_entry_block'] ?? null))
        <p class="mt-2 text-[11px] text-amber-800" data-testid="omnichannel-manual-sell-entry-block">{{ $manualPost['manual_sell_entry_block'] }}</p>
        @endif
        @if(!empty($manualPost['can_partial_return_entry']) && !empty($manualPost['partial_return_entry_url']))
        <form method="POST" action="{{ $manualPost['partial_return_entry_url'] }}" class="mt-2">
            @csrf
            <button type="submit"
                    class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-violet-700 bg-violet-50 px-4 text-[11px] font-medium text-violet-900 hover:bg-violet-100"
                    data-testid="omnichannel-partial-return-entry">
                Buat RETURN partial
            </button>
        </form>
        @endif
    </div>
    @endif
</div>
@elseif(is_array($manualPost) && (!empty($manualPost['can_partial_return_entry']) || filled($manualPost['partial_return_entry_block'] ?? null)))
<div class="rounded-xl border border-violet-200 bg-violet-50/40 p-3 shadow-sm dark:border-violet-900/40 dark:bg-violet-950/20"
     data-testid="omnichannel-order-partial-return-entry-only">
    <h3 class="text-xs font-semibold uppercase tracking-wide text-violet-900/80">RETURN partial</h3>
    @if(!empty($manualPost['can_partial_return_entry']) && !empty($manualPost['partial_return_entry_url']))
    <form method="POST"
          action="{{ $manualPost['partial_return_entry_url'] }}"
          class="mt-2"
          onsubmit="return confirm('Buka form RETURN partial (RT-invoice sell) dengan qty bisa diedit?')">
        @csrf
        <button type="submit"
                class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-violet-700 bg-white px-4 text-[11px] font-medium text-violet-800 hover:bg-violet-50"
                data-testid="omnichannel-partial-return-entry">
            Buat RETURN partial
        </button>
    </form>
    <p class="mt-1 text-[10px] text-gray-600">Contoh: customer beli 2pc sama SKU, retur 1pc — ubah qty di form transaksi.</p>
    @elseif(filled($manualPost['partial_return_entry_block'] ?? null))
    <p class="mt-2 text-[10px] text-violet-900/80" data-testid="omnichannel-partial-return-entry-block">{{ $manualPost['partial_return_entry_block'] }}</p>
    @endif
</div>
@endif