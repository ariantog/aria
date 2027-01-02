@php
/** @var array<string, mixed> $detail */
$shadow = $detail['shadow'] ?? null;
$links = $detail['links'] ?? [];
$events = $detail['webhook_events'] ?? [];
$jubelio = $detail['jubelio'] ?? null;
$isTiktok = ($detail['channel'] ?? '') === 'tiktok'
    || strtoupper((string) ($detail['commerce_platform'] ?? '')) === 'TOKOPEDIA';
$tiktokLines = $detail['line_summary'] ?? [];
$channelOrder = $detail['channel_order'] ?? null;
$apiDetailLoaded = (bool) ($detail['api_detail_loaded'] ?? false);
$apiError = $detail['api_error'] ?? null;
$apiDetail = $detail['api_detail'] ?? null;
@endphp

<div class="space-y-3 p-3 text-xs text-gray-800" data-testid="omnichannel-order-detail">
    @if(!empty($detail['commerce_platform']))
    <p class="text-gray-600">
        Commerce platform:
        <strong class="uppercase" data-testid="omnichannel-order-commerce-platform">{{ $detail['commerce_platform'] }}</strong>
    </p>
    @endif

    @php
        $trackingNumbers = is_array($detail['tracking_numbers'] ?? null) ? $detail['tracking_numbers'] : [];
        if ($trackingNumbers === [] && filled($detail['tracking_number'] ?? null)) {
            $trackingNumbers = [(string) $detail['tracking_number']];
        }
    @endphp
    @if(count($trackingNumbers) > 0)
    <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-800/50"
         data-testid="omnichannel-order-tracking-panel">
        <p class="text-[10px] font-semibold uppercase text-gray-500">No. resi / AWB</p>
        @if(count($trackingNumbers) === 1)
        <p class="mt-1 font-mono text-sm font-semibold text-gray-900 dark:text-gray-100"
           data-testid="omnichannel-order-tracking-number">{{ $trackingNumbers[0] }}</p>
        @else
        <ul class="mt-1 list-inside list-disc space-y-0.5 font-mono text-sm font-semibold text-gray-900 dark:text-gray-100"
            data-testid="omnichannel-order-tracking-number">
            @foreach($trackingNumbers as $tracking)
            <li>{{ $tracking }}</li>
            @endforeach
        </ul>
        @endif
    </div>
    @endif

    @php
        $awbPrint = $detail['awb_print'] ?? null;
        $awbPrintHistory = $detail['awb_print_history'] ?? [];
    @endphp
    @if(!empty($awbPrint['user_id']))
    <p class="text-gray-600" data-testid="omnichannel-order-awb-print-detail">
        AWB terakhir dicetak oleh
        <strong>{{ $awbPrint['username'] ?? 'user #'.$awbPrint['user_id'] }}</strong>
        @if(!empty($awbPrint['printed_at']))
        <span class="text-gray-500">· {{ \Illuminate\Support\Carbon::parse($awbPrint['printed_at'])->format('Y-m-d H:i:s') }}</span>
        @endif
    </p>
    @endif
    @if(count($awbPrintHistory) > 0)
    <div class="text-gray-600" data-testid="omnichannel-order-awb-print-history">
        <p class="text-[10px] font-semibold uppercase text-gray-500">Riwayat cetak AWB</p>
        <ul class="mt-1 list-inside list-disc text-[11px] text-gray-700">
            @foreach($awbPrintHistory as $hist)
            <li>
                {{ $hist['username'] ?? 'user #'.($hist['user_id'] ?? 0) }}
                @if(!empty($hist['printed_at']))
                · {{ \Illuminate\Support\Carbon::parse($hist['printed_at'])->format('Y-m-d H:i:s') }}
                @endif
                @if(!empty($hist['is_reprint']))
                <span class="text-amber-700">(cetak ulang)</span>
                @endif
            </li>
            @endforeach
        </ul>
    </div>
    @endif

    @php
        $warehouse = $detail['warehouse'] ?? [];
        $warehouseRelocation = $detail['warehouse_relocation'] ?? null;
    @endphp
    @php
        $relocationTimeline = is_array($warehouseRelocation['entries'] ?? null)
            ? $warehouseRelocation['entries']
            : [];
        $showRelocationTimeline = count($relocationTimeline) > 0;
        $showRelocationProofJson = (bool) ($showWarehouseRelocationProofJson ?? false);
    @endphp
    @if($showRelocationTimeline)
    <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] text-amber-950"
         data-testid="omnichannel-order-warehouse-relocation-warning"
         x-data="{ openEntry: {{ count($relocationTimeline) === 1 ? '0' : 'null' }} }">
        <p class="font-semibold">Riwayat gudang berubah (ingest Shopee)</p>
        <ul class="mt-2 space-y-2" data-testid="omnichannel-order-warehouse-relocation-timeline">
            @foreach($relocationTimeline as $timelineIndex => $timelineEntry)
            <li class="rounded border border-amber-200/90 bg-white/70 px-2 py-1.5 dark:border-amber-800 dark:bg-gray-900/30"
                data-testid="omnichannel-order-warehouse-relocation-entry">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <p class="font-medium text-amber-950">
                            @if(!empty($timelineEntry['at_formatted']))
                            <span class="text-amber-900">{{ $timelineEntry['at_formatted'] }}</span>
                            <span class="text-amber-700">·</span>
                            @endif
                            <span>{{ $timelineEntry['from_aria_name'] ?? $timelineEntry['from_platform_label'] ?? '—' }}</span>
                            <span class="text-amber-700">→</span>
                            <span>{{ $timelineEntry['to_aria_name'] ?? $timelineEntry['to_platform_label'] ?? '—' }}</span>
                        </p>
                        @if(!empty($timelineEntry['from_platform_label']) || !empty($timelineEntry['to_platform_label']))
                        <p class="mt-0.5 font-mono text-[10px] text-amber-800">
                            Lokasi platform:
                            {{ $timelineEntry['from_platform_label'] ?? '—' }}
                            →
                            {{ $timelineEntry['to_platform_label'] ?? '—' }}
                        </p>
                        @endif
                        @if(!empty($timelineEntry['pickup_proof_before']) || !empty($timelineEntry['pickup_proof_after']))
                        <p class="mt-1 text-[10px] text-amber-900"
                           data-testid="omnichannel-order-warehouse-relocation-pickup-diff">
                            <span class="font-semibold">Pickup Shopee:</span>
                            <span class="{{ !empty($timelineEntry['pickup_proof_changed']) ? 'font-medium text-amber-950' : '' }}">
                                {{ $timelineEntry['pickup_proof_before'] ?? '—' }}
                                →
                                {{ $timelineEntry['pickup_proof_after'] ?? '—' }}
                            </span>
                        </p>
                        @endif
                        @if(!empty($timelineEntry['proof_json_omitted']))
                        <p class="mt-0.5 text-[10px] text-amber-800">Bukti JSON tidak disimpan (melebihi batas ukuran).</p>
                        @endif
                    </div>
                    @if($showRelocationProofJson && !empty($timelineEntry['has_proof_json']))
                    <button type="button"
                            class="shrink-0 text-[10px] font-semibold uppercase text-amber-900 underline decoration-amber-400"
                            data-testid="omnichannel-order-warehouse-relocation-entry-json-toggle"
                            @click="openEntry = openEntry === {{ $timelineIndex }} ? null : {{ $timelineIndex }}">
                        <span x-show="openEntry !== {{ $timelineIndex }}">JSON</span>
                        <span x-show="openEntry === {{ $timelineIndex }}" x-cloak>Tutup</span>
                    </button>
                    @endif
                </div>
                @if($showRelocationProofJson && !empty($timelineEntry['has_proof_json']))
                <div x-show="openEntry === {{ $timelineIndex }}" x-cloak
                     class="mt-2 grid gap-2 border-t border-amber-100 pt-2 sm:grid-cols-2"
                     data-testid="omnichannel-order-warehouse-relocation-proof-json">
                    <div>
                        <p class="text-[10px] font-semibold uppercase text-gray-500">Sebelum (before_json)</p>
                        <pre class="mt-0.5 max-h-48 overflow-auto rounded border border-gray-200 bg-gray-50 p-2 font-mono text-[10px] text-gray-800 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">{{ json_encode($timelineEntry['before_json'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    </div>
                    <div>
                        <p class="text-[10px] font-semibold uppercase text-gray-500">Sesudah (after_json)</p>
                        <pre class="mt-0.5 max-h-48 overflow-auto rounded border border-gray-200 bg-gray-50 p-2 font-mono text-[10px] text-gray-800 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">{{ json_encode($timelineEntry['after_json'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    </div>
                </div>
                @endif
            </li>
            @endforeach
        </ul>
    </div>
    @endif
    @if(!empty($warehouse['aria_name']) || !empty($warehouse['platform_label']) || !empty($warehouse['unmapped']))
    <div class="rounded-lg border border-gray-200 bg-white p-3" data-testid="omnichannel-order-warehouse">
        <p class="text-[10px] font-semibold uppercase text-gray-500">Warehouse</p>
        <dl class="mt-2 grid grid-cols-1 gap-2 text-[11px] sm:grid-cols-2">
            <div>
                <dt class="text-gray-500">Aria gudang</dt>
                <dd class="font-medium text-gray-900">
                    @if(!empty($warehouse['aria_name']) && !empty($warehouse['aria_warehouse_url']))
                    <a href="{{ $warehouse['aria_warehouse_url'] }}"
                       class="text-blue-700 hover:underline"
                       data-testid="omnichannel-order-warehouse-link">{{ $warehouse['aria_name'] }}</a>
                    @elseif(!empty($warehouse['aria_name']))
                    {{ $warehouse['aria_name'] }}
                    @elseif(!empty($warehouse['unmapped']))
                    <span class="text-gray-500">Not mapped</span>
                    @else
                    —
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-gray-500">Platform WH</dt>
                <dd class="font-mono text-gray-800">{{ $warehouse['platform_label'] ?? '—' }}</dd>
            </div>
        </dl>
    </div>
    @endif
    @php $marketplaceReturn = $detail['marketplace_return'] ?? null; @endphp
    @if(is_array($marketplaceReturn))
    <div @class([
             'rounded-lg border p-3',
             'border-amber-200 bg-amber-50' => $marketplaceReturn['brings_goods_back'] ?? false,
             'border-gray-200 bg-white' => ! ($marketplaceReturn['brings_goods_back'] ?? false),
         ])
         data-testid="omnichannel-order-marketplace-return">
        <p class="text-[10px] font-semibold uppercase text-gray-500">Retur pembeli</p>
        <dl class="mt-2 grid grid-cols-1 gap-2 text-[11px] sm:grid-cols-2">
            <div>
                <dt class="text-gray-500">Status retur di marketplace</dt>
                <dd class="font-medium text-gray-900" title="{{ $marketplaceReturn['status'] ?? '—' }}"
                    data-testid="omnichannel-order-marketplace-return-status">
                    {{ $marketplaceReturn['status_label'] ?? '—' }}
                    @if(! empty($marketplaceReturn['updated_at']))
                    <span class="font-normal text-gray-500">· {{ $marketplaceReturn['updated_at'] }}</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt class="text-gray-500">Jenis</dt>
                <dd class="font-medium text-gray-900">{{ $marketplaceReturn['type_label'] ?? '—' }}</dd>
            </div>
            <div class="sm:col-span-2">
                <dt class="text-gray-500">Di Aria</dt>
                <dd>
                    <span class="font-medium text-gray-900">{{ $marketplaceReturn['aria_label'] ?? '—' }}</span>
                    @if(! empty($marketplaceReturn['returns_url']))
                    · <a href="{{ $marketplaceReturn['returns_url'] }}" class="font-medium text-blue-700 hover:underline"
                         data-testid="omnichannel-order-marketplace-return-link">Buka di Returns</a>
                    @endif
                    @if($marketplaceReturn['brings_goods_back'] ?? false)
                    <span class="block text-gray-600">SELL dan stok tidak berubah sampai barang diterima dan di-Verify di halaman Returns.</span>
                    @endif
                </dd>
            </div>
        </dl>
    </div>
    @endif
    @php $sellPost = $detail['sell_post'] ?? null; @endphp
    @if(($detail['on_order_pending_open_count'] ?? 0) > 0)
    <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-900"
       data-testid="omnichannel-order-on-order-pending-lines">
        <span class="font-medium">{{ (int) $detail['on_order_pending_open_count'] }}</span>
        baris reservasi on_order menunggu link SKU (belum menambah stok fisik).
    </p>
    @endif

    @include('omnichannel.partials.order-stock-post-panel', [
        'stockPost' => $stockPost ?? null,
        'manualPost' => $manualPost ?? null,
        'flexiManualPost' => $flexiManualPost ?? null,
        'canMarkFinished' => $canMarkFinished ?? false,
    ])

    @if(is_array($sellPost))
    <div class="rounded-lg border border-gray-200 bg-white p-3" data-testid="omnichannel-order-sell-post-detail">
        <p class="text-[10px] font-semibold uppercase text-gray-500">Native SELL / invoice</p>
        <dl class="mt-2 grid grid-cols-1 gap-2 text-[11px] sm:grid-cols-2">
            <div>
                <dt class="text-gray-500">Invoice</dt>
                <dd class="font-mono font-medium text-gray-900">{{ $sellPost['invoice'] ?? '—' }}</dd>
            </div>
            <div>
                <dt class="text-gray-500">Submit source</dt>
                <dd class="font-medium text-gray-900" data-testid="omnichannel-order-sell-submit-source">
                    @if(! empty($sellPost['submit_type_label']))
                    {{ $sellPost['submit_type_label'] }}
                    @else
                    <span class="text-gray-400">Belum diposting</span>
                    @endif
                </dd>
            </div>
            @if(! empty($sellPost['transaction_url']))
            <div class="sm:col-span-2">
                <dt class="text-gray-500">Transaksi Aria</dt>
                <dd>
                    <a href="{{ $sellPost['transaction_url'] }}" class="font-medium text-blue-700 hover:underline">
                        SELL #{{ $sellPost['posted_transaction_id'] ?? '—' }}
                    </a>
                    @if(! empty($sellPost['posted_at']))
                    <span class="text-gray-500">· posted {{ \Illuminate\Support\Carbon::parse($sellPost['posted_at'])->format('Y-m-d H:i') }}</span>
                    @endif
                </dd>
            </div>
            @endif
        </dl>
    </div>
    @endif

    @if($showDetailLink ?? true)
    <div class="flex flex-wrap items-center gap-2">
        @if(!empty($links['detail_url']))
        <a href="{{ $links['detail_url'] }}" class="rounded-md border border-gray-300 bg-white px-2 py-1 text-[11px] font-medium text-gray-700 hover:bg-gray-50" data-testid="omnichannel-order-detail-link">Detail</a>
        @endif
        @if(!empty($links['jubelio']))
        <a href="{{ $links['jubelio'] }}" class="rounded-md border border-blue-200 bg-blue-50 px-2 py-1 text-[11px] font-medium text-blue-800 hover:bg-blue-100">Jubelio #{{ $jubelio['id'] ?? '' }}</a>
        @endif
        @if(empty($links['detail_url']) && empty($links['jubelio']))
        <span class="text-gray-500">Tidak ada tautan detail tambahan.</span>
        @endif
    </div>
    @endif

    @if($isTiktok)
    <div class="rounded-lg border border-gray-200 bg-white p-3" data-testid="omnichannel-tiktok-api-detail">
        <p class="text-[10px] font-semibold uppercase text-gray-500">TikTok Get Order Detail</p>
        @if($apiError)
        <p class="mt-1 text-[11px] text-amber-800" data-testid="omnichannel-tiktok-api-error">{{ $apiError }}</p>
        @elseif($apiDetailLoaded)
        <p class="mt-1 text-[11px] text-gray-600">Detail API dimuat (read-only).</p>
        @else
        <p class="mt-1 text-[11px] text-gray-500">Detail API belum dimuat.</p>
        @endif

        @if(is_array($channelOrder) && $channelOrder !== [])
        <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-[11px] sm:grid-cols-3">
            @if(!empty($channelOrder['status']))
            <dt class="text-gray-500">Status</dt>
            <dd class="font-mono text-gray-800">{{ $channelOrder['status'] }}</dd>
            @endif
            @if(!empty($channelOrder['commerce_platform']))
            <dt class="text-gray-500">Platform</dt>
            <dd class="font-mono uppercase text-gray-800">{{ $channelOrder['commerce_platform'] }}</dd>
            @endif
            @if(!empty($channelOrder['payment_method']))
            <dt class="text-gray-500">Bayar</dt>
            <dd class="text-gray-800">{{ $channelOrder['payment_method'] }}</dd>
            @endif
            @if(isset($channelOrder['total_amount']))
            <dt class="text-gray-500">Total</dt>
            <dd class="font-mono text-gray-800">
                @if(!empty($channelOrder['currency']))
                {{ $channelOrder['currency'] }}
                @endif
                {{ $channelOrder['total_amount'] }}
            </dd>
            @endif
        </dl>
        @endif

        @if(!empty($tiktokLines) && is_array($tiktokLines))
        <p class="mt-3 text-[10px] font-semibold uppercase text-gray-500">Baris (SKU × qty)</p>
        <div class="overflow-x-auto">
        <table class="mt-1 w-full max-w-md text-left" data-testid="omnichannel-tiktok-line-table">
            <thead>
                <tr class="border-b border-gray-100 text-[10px] uppercase text-gray-500">
                    <th class="py-1 pr-2">SKU</th>
                    <th class="py-1 text-right">Qty</th>
                </tr>
            </thead>
            <tbody>
                @foreach(array_slice($tiktokLines, 0, 50) as $line)
                <tr class="border-b border-gray-50">
                    <td class="py-1 pr-2 font-mono text-[11px]">
                        @if(!empty($line['item_url']))
                        <a href="{{ $line['item_url'] }}"
                           class="text-blue-700 hover:underline"
                           data-testid="omnichannel-order-line-item-link">{{ $line['sku'] ?? '—' }}</a>
                        @else
                        {{ $line['sku'] ?? '—' }}
                        @endif
                    </td>
                    <td class="py-1 text-right font-mono text-[11px]">{{ $line['qty'] ?? '—' }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
        </div>
        @elseif($apiDetailLoaded)
        <p class="mt-2 text-[11px] text-gray-500">Tidak ada baris SKU pada respons API (webhook mungkin tanpa item_list).</p>
        @endif

        @if($apiDetailLoaded && is_array($apiDetail))
        <details class="mt-3">
            <summary class="cursor-pointer text-[10px] font-semibold uppercase text-gray-500 hover:text-gray-700">JSON API (ringkas)</summary>
            <pre class="mt-2 max-h-48 overflow-auto rounded-lg border border-gray-200 bg-gray-50 p-2 font-mono text-[10px] leading-relaxed text-gray-800 whitespace-pre-wrap break-all">{{ json_encode($apiDetail, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
        </details>
        @endif
    </div>
    @endif

    @if($shadow)
    <div class="rounded-lg border border-gray-200 bg-white p-3" data-testid="omnichannel-shopee-stored-detail">
        <p class="text-[10px] font-semibold uppercase text-gray-500">Detail Shopee (tersimpan)</p>
        <p class="mt-1">Compare: <strong>{{ $shadow['compare_status'] ?? '—' }}</strong>
            · Baris: <strong>{{ $shadow['line_compare_status'] ?? '—' }}</strong>
            @if(!($shadow['detail_loaded'] ?? false))
            <span class="text-gray-400">— detail API belum dimuat (gunakan Ambil data terbaru).</span>
            @endif
        </p>
        @if(!empty($shadow['line_summary']) && is_array($shadow['line_summary']))
        <p class="mt-2 text-[10px] font-semibold uppercase text-gray-500">Line summary (Shopee)</p>
        <ul class="mt-1 list-inside list-disc text-gray-600">
            @foreach(array_slice(($shadow['line_summary']['lines'] ?? $shadow['line_summary']), 0, 8) as $line)
            <li>
                @if(is_array($line))
                    @if(!empty($line['item_url']))
                    <a href="{{ $line['item_url'] }}"
                       class="font-mono text-blue-700 hover:underline"
                       data-testid="omnichannel-order-line-item-link">{{ $line['sku'] ?? $line['item_code'] ?? '—' }}</a>
                    @else
                    <span class="font-mono">{{ $line['sku'] ?? $line['item_code'] ?? json_encode($line, JSON_UNESCAPED_UNICODE) }}</span>
                    @endif
                    @if(isset($line['qty']))
                    <span class="text-gray-500"> × {{ $line['qty'] }}</span>
                    @endif
                @else
                    {{ $line }}
                @endif
            </li>
            @endforeach
        </ul>
        @endif
    </div>
    @endif

    @if(!empty($detail['ingress']))
    <div class="rounded-lg border border-gray-200 bg-white p-3">
        <p class="mb-2 text-[10px] font-semibold uppercase text-gray-500">Ingress timeline</p>
        @include('omnichannel.partials.ingress-timeline', ['ingress' => $detail['ingress'], 'compact' => true])
    </div>
    @endif

    @include('omnichannel.partials.webhook-log', [
        'events' => $events,
        'channel' => $detail['channel'] ?? 'shopee',
        'statusPresenter' => $statusPresenter ?? null,
    ])
</div>