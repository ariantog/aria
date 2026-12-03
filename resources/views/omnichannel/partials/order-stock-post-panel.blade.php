@php
/** @var array<string, mixed>|null $stockPost */
$stockPost = $stockPost ?? null;
/** @var array<string, mixed>|null $manualPost */
$manualPost = $manualPost ?? null;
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

    @if(!empty($stockPost['post_sell_block_reason']))
    <div class="mt-2 rounded border border-amber-200 bg-amber-50 px-2 py-1.5 text-[11px] text-amber-900"
         data-testid="omnichannel-order-post-sell-block-reason">
        <p>
            <span class="font-medium">Native post diblokir:</span> {{ $stockPost['post_sell_block_reason'] }}
        </p>
        @if(!empty($stockPost['order_fix_actions']))
        <div class="mt-2 flex flex-wrap gap-2" data-testid="omnichannel-order-post-fix-actions">
            @foreach($stockPost['order_fix_actions'] as $action)
            <a href="{{ $action['url'] }}"
               title="{{ $action['description'] ?? '' }}"
               data-testid="omnichannel-post-fix-{{ $action['id'] }}"
               class="@if(($action['style'] ?? 'primary') === 'secondary') inline-flex h-8 items-center rounded-lg border border-gray-300 bg-white px-3 text-[11px] font-medium text-gray-700 hover:bg-gray-50 @else inline-flex h-8 items-center rounded-lg bg-blue-700 px-3 text-[11px] font-medium text-white hover:bg-blue-800 @endif">
                {{ $action['label'] }}
            </a>
            @endforeach
        </div>
        @endif
    </div>
    @endif

  @if(!empty($stockPost['warehouse']['name']))
    <p class="mt-2 text-[11px] text-gray-600">
        Gudang: <strong>{{ $stockPost['warehouse']['name'] }}</strong>
        <span class="text-gray-400">(#{{ $stockPost['warehouse']['id'] ?? '—' }})</span>
    </p>
    @endif

    @if(empty($stockPost['lines']))
    <p class="mt-2 text-[11px] text-gray-500">Tidak ada baris reservasi/shadow untuk order ini — perkaya line sebelum post.</p>
    @if(!empty($stockPost['order_fix_actions']) && empty($stockPost['post_sell_block_reason']))
    <div class="mt-2 flex flex-wrap gap-2" data-testid="omnichannel-order-post-fix-actions-empty-lines">
        @foreach($stockPost['order_fix_actions'] as $action)
        <a href="{{ $action['url'] }}"
           title="{{ $action['description'] ?? '' }}"
           data-testid="omnichannel-post-fix-{{ $action['id'] }}"
           class="@if(($action['style'] ?? 'primary') === 'secondary') inline-flex h-8 items-center rounded-lg border border-gray-300 bg-white px-3 text-[11px] font-medium text-gray-700 hover:bg-gray-50 @else inline-flex h-8 items-center rounded-lg bg-blue-700 px-3 text-[11px] font-medium text-white hover:bg-blue-800 @endif">
            {{ $action['label'] }}
        </a>
        @endforeach
    </div>
    @endif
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
                        @if(!empty($line['item_code']))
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
                @if(!empty($stockPost['can_adjust_on_order']) && !empty($line['item_id']) && !empty($stockPost['adjust_url']))
                <tr class="border-b border-gray-50 bg-gray-50/50">
                    <td colspan="7" class="py-2 px-1">
                        <div x-data="{
                            mode: 'target',
                            target: @js(number_format((float) ($line['on_order'] ?? 0), 2, '.', '')),
                            delta: '0',
                            canSubmit() {
                                if (this.mode === 'target') {
                                    return this.target !== '' && !isNaN(parseFloat(this.target));
                                }
                                return this.delta !== '' && !isNaN(parseFloat(this.delta));
                            },
                            confirmMessage() {
                                const sku = @js($line['item_code'] ?? 'SKU');
                                if (this.mode === 'target') {
                                    return 'Set on_order '+sku+' ke '+this.target+'? (hanya kolom on_order, bukan fisik)';
                                }
                                const d = parseFloat(this.delta);
                                const sign = d >= 0 ? '+' : '';
                                return 'Terapkan delta on_order '+sign+this.delta+' untuk '+sku+'?';
                            }
                        }" class="flex flex-wrap items-end gap-2">
                            <form method="POST"
                                  action="{{ $stockPost['adjust_url'] }}"
                                  class="flex flex-wrap items-end gap-2"
                                  @submit.prevent="if (confirm(confirmMessage())) { $el.submit(); }"
                                  data-testid="omnichannel-adjust-on-order-form">
                                @csrf
                                <input type="hidden" name="warehouse_id" value="{{ $line['warehouse_id'] }}">
                                <input type="hidden" name="item_id" value="{{ $line['item_id'] }}">
                                <input type="hidden" name="adjust_mode" :value="mode">
                                <div>
                                    <label class="text-[10px] font-medium uppercase text-gray-500">Mode</label>
                                    <select x-model="mode" class="mt-0.5 block h-8 rounded border border-gray-300 bg-white px-2 text-[11px]">
                                        <option value="target">Target nilai</option>
                                        <option value="delta">Delta (±)</option>
                                    </select>
                                </div>
                                <div x-show="mode === 'target'">
                                    <label class="text-[10px] font-medium uppercase text-gray-500">Target on_order</label>
                                    <input type="number" step="0.01" min="0" name="target_on_order" x-model="target"
                                           class="mt-0.5 block h-8 w-24 rounded border border-gray-300 px-2 text-[11px] font-mono">
                                </div>
                                <div x-show="mode === 'delta'">
                                    <label class="text-[10px] font-medium uppercase text-gray-500">Delta on_order</label>
                                    <input type="number" step="0.01" name="delta_on_order" x-model="delta"
                                           class="mt-0.5 block h-8 w-24 rounded border border-gray-300 px-2 text-[11px] font-mono">
                                </div>
                                <div>
                                    <label class="text-[10px] font-medium uppercase text-gray-500">Catatan</label>
                                    <input type="text" name="note" maxlength="255" placeholder="opsional"
                                           class="mt-0.5 block h-8 w-40 rounded border border-gray-300 px-2 text-[11px]">
                                </div>
                                <button type="submit"
                                        :disabled="!canSubmit()"
                                        class="h-8 rounded-lg bg-blue-700 px-3 text-[11px] font-medium text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:opacity-50"
                                        data-testid="omnichannel-adjust-on-order-submit">
                                    Sesuaikan on_order
                                </button>
                            </form>
                            @if(!empty($line['physical_short_for_native_post']))
                            <p class="text-[10px] text-gray-600">
                                Stok fisik tidak bisa diedit di sini —
                                <a href="{{ $line['jubelio_stock_check_url'] ?? route('jubelio.stock.cek') }}" class="text-blue-700 hover:underline">Cek stok</a>
                                atau
                                <a href="{{ $line['sell_create_url'] ?? route('transactions.create', ['type' => 'sell']) }}" class="text-blue-700 hover:underline">transaksi sell</a>.
                            </p>
                            @endif
                        </div>
                    </td>
                </tr>
                @endif
                @endforeach
            </tbody>
        </table>
        <p class="mt-1 text-[10px] text-gray-500">
            † Sellable listing = fisik − on_order − buffer {{ (int) ($stockPost['listing_buffer'] ?? 0) }} (Shopee low-stock threshold).
        </p>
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
        @endif
    </div>
    @endif
</div>
@endif