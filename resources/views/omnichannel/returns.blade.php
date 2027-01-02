@extends('layouts.app')

@section('title', 'Marketplace returns')

@section('content')
@php
use App\Support\OmnichannelChannelOrderDetailUrl;
use Illuminate\Support\Facades\Schema;

$showPaymentMethodColumn = Schema::hasColumn('marketplace_channel_orders', 'order_payment_method');
$returnsTableColspan = $showPaymentMethodColumn ? 8 : 7;

$breadcrumbs = [
    ['title' => 'Marketplace returns', 'href' => route('omnichannel.returns.index')],
];
$th = 'px-2 py-2 text-[10px] font-semibold tracking-wide text-gray-500 uppercase';
$td = 'px-2 py-2 align-top text-sm';
$status = $filters['status'] ?? 'pending_verification';
$workflowStatusMode = $filters['workflow_status']['mode'] ?? 'default';
$workflowStatusTokens = $filters['workflow_status_tokens'] ?? [];
$buildReturnsQuery = function (?string $tabStatus = null, ?string $channelOverride = null, ?string $invoiceOverride = null) use ($filters, $workflowStatusMode, $workflowStatusTokens) {
  $params = [
      'channel' => $channelOverride ?? (($filters['channel'] ?? 'all') !== 'all' ? $filters['channel'] : null),
      'invoice' => $invoiceOverride ?? ($filters['invoice'] ?? null),
      'order_ref' => filled($filters['order_ref'] ?? null) ? $filters['order_ref'] : null,
      'order_status' => $filters['order_status'] ?? null,
      'date_from' => $filters['date_from'] ?? null,
      'date_to' => $filters['date_to'] ?? null,
      'shop_ref' => $filters['shop_ref'] ?? null,
      'warehouse_id' => (int) ($filters['warehouse_id'] ?? 0) > 0 ? (int) $filters['warehouse_id'] : null,
      'shipping_agent' => filled($filters['shipping_agent'] ?? null) ? $filters['shipping_agent'] : null,
      'per_page' => $filters['per_page'] ?? null,
  ];
  if ($tabStatus !== null) {
      $params['status'] = $tabStatus;
  } elseif ($workflowStatusMode === 'union' && $workflowStatusTokens !== []) {
      $params['status'] = $workflowStatusTokens;
  } elseif ($workflowStatusMode === 'default') {
      $params['status'] = null;
  } else {
      $params['status'] = $filters['status'] ?? null;
  }

  return array_filter($params, fn ($v) => $v !== null && $v !== '' && $v !== []);
};
$buildTabUrl = fn (string $tabStatus) => route('omnichannel.returns.index', $buildReturnsQuery($tabStatus));
$buildListUrl = fn (array $extra = []) => route('omnichannel.returns.index', array_filter(array_merge($buildReturnsQuery(), $extra), fn ($v) => $v !== null && $v !== '' && $v !== []));
$cards = [
    ['key' => 'pending_verification', 'title' => 'Menunggu verifikasi', 'border' => 'border-amber-500', 'bg' => 'bg-amber-50 text-amber-800'],
    ['key' => 'verified', 'title' => 'Terverifikasi', 'border' => 'border-blue-500', 'bg' => 'bg-blue-50 text-blue-800'],
    ['key' => 'posted', 'title' => 'Sudah diposting', 'border' => 'border-green-500', 'bg' => 'bg-green-50 text-green-800'],
    ['key' => 'dismissed', 'title' => 'Di-skip', 'border' => 'border-gray-400', 'bg' => 'bg-gray-50 text-gray-600'],
    ['key' => 'all', 'title' => 'Semua', 'border' => 'border-gray-400', 'bg' => 'bg-gray-50 text-gray-700'],
];
@endphp

<div class="flex flex-col gap-4 p-2 sm:gap-6 sm:p-4" data-testid="omnichannel-returns-page">
    <div class="flex flex-col justify-between gap-3 md:flex-row md:items-end">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Marketplace returns</h1>
            <p class="mt-1 max-w-3xl text-sm text-gray-600">
                Shopee, TikTok Shop, dan Tokopedia.
                <strong class="font-semibold text-gray-800">Verify</strong> mengonfirmasi barang fisik dan membuat transaksi RETURN (stok gudang bertambah).
                Marketplace listing deduct is <strong class="font-semibold text-gray-800">manual only</strong> — use
                <strong class="font-semibold text-gray-800">Push marketplace listing</strong> (Shopee + TikTok sellable) and
                <strong class="font-semibold text-gray-800">Push Jubelio stock</strong> (hub adjustment after RETURN is posted) are separate actions.
            </p>
        </div>
    </div>

    @include('omnichannel.partials.returns-filters', [
        'filters' => $filters,
        'workflowStatusTokens' => $workflowStatusTokens,
        'workflowStatusOptions' => $workflowStatusOptions ?? [],
        'statusOptions' => $statusOptions ?? [],
        'warehouseOptions' => $warehouseOptions ?? [],
        'shopOptions' => $shopOptions ?? collect(),
        'showShopFilter' => $showShopFilter ?? false,
        'showShippingAgentFilter' => $showShippingAgentFilter ?? false,
        'shippingAgentOptions' => $shippingAgentOptions ?? [],
        'defaultOpen' => true,
        'resetQuery' => [],
    ])

    @if(session('success'))
    <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900" data-testid="omnichannel-returns-flash-success">{{ session('success') }}</div>
    @endif
    @if(session('error'))
    <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" data-testid="omnichannel-returns-flash-error">{{ session('error') }}</div>
    @endif
    @if(session('warning'))
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ session('warning') }}</div>
    @endif

    @if(!$tableReady)
    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-6 text-sm text-amber-900">Tabel marketplace belum tersedia — jalankan migrasi.</div>
    @else
    @php
        $deferTabStats = (bool) ($deferTabStats ?? false);
        $statsQuery = array_filter([
            'channel' => ($filters['channel'] ?? 'all') !== 'all' ? $filters['channel'] : null,
            'order_status' => $filters['order_status'] ?? null,
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
            'shop_ref' => $filters['shop_ref'] ?? null,
            'warehouse_id' => (int) ($filters['warehouse_id'] ?? 0) > 0 ? (int) $filters['warehouse_id'] : null,
            'shipping_agent' => filled($filters['shipping_agent'] ?? null) ? $filters['shipping_agent'] : null,
        ], fn ($v) => $v !== null && $v !== '');
    @endphp
    <div class="flex flex-col gap-1"
         @if($deferTabStats)
         x-data="{
             stats: @js($stats),
             loading: true,
             error: false,
             statsUrl: @js(route('omnichannel.returns.stats', $statsQuery)),
             loadStats() {
                 fetch(this.statsUrl, {
                     headers: {
                         Accept: 'application/json',
                         'X-Requested-With': 'XMLHttpRequest',
                     },
                     credentials: 'same-origin',
                 })
                     .then((response) => {
                         if (! response.ok) {
                             throw new Error('stats failed');
                         }
                         return response.json();
                     })
                     .then((data) => {
                         this.stats = data;
                         this.loading = false;
                     })
                     .catch(() => {
                         this.loading = false;
                         this.error = true;
                     });
             },
             isLoading() {
                 return this.loading;
             },
             hasError() {
                 return this.error && ! this.loading;
             },
             displayCount(key) {
                 if (this.loading) {
                     return '';
                 }
                 if (this.error || this.stats[key] === null || this.stats[key] === undefined) {
                     return '—';
                 }
                 return new Intl.NumberFormat().format(this.stats[key]);
             },
         }"
         x-init="loadStats()"
         @endif>
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
        @foreach($cards as $card)
        @php
            $isActive = match (true) {
                $workflowStatusMode === 'default' && $card['key'] === 'pending_verification' => true,
                $workflowStatusMode === 'union' && $workflowStatusTokens === [] && $card['key'] === 'all' => true,
                $workflowStatusMode === 'union' && count($workflowStatusTokens) === 1 && ($workflowStatusTokens[0] ?? null) === $card['key'] => true,
                $workflowStatusMode === 'legacy' && $status === $card['key'] => true,
                default => false,
            };
        @endphp
        <a href="{{ $buildTabUrl($card['key']) }}"
           class="rounded-lg border-l-4 {{ $card['border'] }} {{ $card['bg'] }} p-3 shadow-sm {{ $isActive ? 'ring-2 ring-offset-1 ring-gray-400' : '' }}"
           data-testid="omnichannel-returns-tab-{{ $card['key'] }}">
            <p class="text-[10px] font-semibold uppercase opacity-80">{{ $card['title'] }}</p>
            @if($deferTabStats)
            <p class="text-2xl font-bold tabular-nums">
                <span x-show="isLoading()" x-cloak class="inline-flex items-center gap-1.5" data-testid="omnichannel-returns-tab-stats-loading">
                    <span class="inline-block h-7 w-12 animate-pulse rounded bg-black/10"></span>
                    <svg class="h-4 w-4 animate-spin text-current opacity-60" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                    </svg>
                </span>
                <span x-show="! isLoading()" x-text="displayCount(@js($card['key']))"></span>
            </p>
            @else
            <p class="text-2xl font-bold">{{ ($statsSkipped ?? false) || ! isset($stats[$card['key']]) || $stats[$card['key']] === null ? '—' : number_format($stats[$card['key']]) }}</p>
            @endif
        </a>
        @endforeach
    </div>
    @if($deferTabStats)
    <p x-show="hasError()" x-cloak class="text-[11px] text-gray-500" data-testid="omnichannel-returns-tab-stats-error">Tab counts unavailable — refresh or use Filter to retry.</p>
    @endif
    </div>

    <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm">
        <table class="w-full min-w-[56rem] text-left" data-testid="omnichannel-returns-table">
            <thead class="border-b border-gray-100 bg-gray-50">
                <tr>
                    <th class="{{ $th }}">Channel</th>
                    <th class="{{ $th }}">Order</th>
                    <th class="{{ $th }}">Status platform</th>
                    <th class="{{ $th }}">Sell invoice</th>
                    @if($showPaymentMethodColumn)
                    <th class="{{ $th }}" data-testid="omnichannel-returns-payment-method-header">Metode pembayaran</th>
                    @endif
                    <th class="{{ $th }}">Workflow</th>
                    <th class="{{ $th }}">Terakhir event</th>
                    <th class="{{ $th }} text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($rows as $row)
                @php
                    $workflowStatus = $workflow->workflowStatus($row);
                    $sellInvoice = $eligibility->resolveSellInvoice($row);
                    $reject = $rejectByOrderId[$row->id] ?? null;
                    $existingReturnId = $existingReturnByOrderId[$row->id] ?? null;
                    $postedReturnId = (int) ($row->posted_return_transaction_id ?? 0);
                    $linkedReturnId = $postedReturnId > 0 ? $postedReturnId : $existingReturnId;
                    $channelLabel = strtolower((string) $row->channel) === 'tiktok'
                        && strtoupper((string) ($row->commerce_platform ?? '')) === 'TOKOPEDIA'
                        ? 'Tokopedia'
                        : ucfirst((string) $row->channel);
                    $channelFilterKey = strtolower((string) $row->channel) === 'tiktok'
                        && strtoupper((string) ($row->commerce_platform ?? '')) === 'TOKOPEDIA'
                        ? 'tokopedia'
                        : strtolower((string) $row->channel);
                    $channelFilterUrl = $buildListUrl(['channel' => $channelFilterKey]);
                    $orderDetailUrl = filled($row->order_ref ?? null)
                        ? OmnichannelChannelOrderDetailUrl::pageUrl(
                            (string) $row->channel,
                            (string) $row->order_ref,
                            $row->commerce_platform ?? null,
                        )
                        : null;
                    $ordersListUrl = filled($row->order_ref ?? null)
                        ? route('omnichannel.orders.index', [
                            'view' => 'orders',
                            'order_ref' => (string) $row->order_ref,
                        ])
                        : null;
                    $invoiceFilterUrl = filled($row->order_ref ?? null)
                        ? $buildListUrl(['invoice' => (string) $row->order_ref])
                        : null;
                    $platformStatusFilterUrl = filled($row->order_status ?? null)
                        ? $buildListUrl(['order_status' => (string) $row->order_status])
                        : null;
                    $sellTxnId = (int) ($sellTxnIdByOrderId[$row->id] ?? 0);
                    $sellTxnUrl = $sellTxnId > 0 ? route('transactions.show', $sellTxnId) : null;
                    $canVerifyReturn = (bool) (($passesReturnGateForVerifyByOrderId[$row->id] ?? false)
                        || ($requiresCompletedReturnConfirmByOrderId[$row->id] ?? false));
                    $showVerifyAction = (bool) ($showVerifyPartialByOrderId[$row->id] ?? false);
                    $needsCompletedReturnConfirm = (bool) ($requiresCompletedReturnConfirmByOrderId[$row->id] ?? false);
                    $manualSellOffer = $manualSellOfferByOrderId[$row->id] ?? null;
                    $sellExistsForRow = (bool) ($sellExistsByOrderId[$row->id] ?? false);
                    $marketplaceReturn = $marketplaceReturnByOrderId[$row->id] ?? null;
                @endphp
                <tr class="hover:bg-gray-50/80" data-testid="omnichannel-returns-row-{{ $row->id }}">
                    <td class="{{ $td }}">
                        <a href="{{ $channelFilterUrl }}"
                           class="font-medium text-blue-700 hover:underline"
                           data-testid="omnichannel-returns-channel-link-{{ $row->id }}">{{ $channelLabel }}</a>
                    </td>
                    <td class="{{ $td }} font-mono text-xs break-all">
                        @if($orderDetailUrl)
                        <a href="{{ $orderDetailUrl }}"
                           class="font-medium text-blue-700 hover:underline"
                           data-testid="omnichannel-returns-order-ref-link-{{ $row->id }}">{{ $row->order_ref }}</a>
                        @else
                        {{ $row->order_ref }}
                        @endif
                    </td>
                    <td class="{{ $td }}">
                        @if($platformStatusFilterUrl)
                        <a href="{{ $platformStatusFilterUrl }}"
                           class="text-blue-700 hover:underline"
                           title="Filter by platform status"
                           data-testid="omnichannel-returns-platform-status-link-{{ $row->id }}">{{ $row->order_status }}</a>
                        @else
                        {{ $row->order_status }}
                        @endif
                        @if($marketplaceReturn)
                        <span @class([
                                  'mt-1 block text-[11px] font-medium',
                                  'text-amber-900' => $marketplaceReturn['brings_goods_back'],
                                  'text-gray-500' => ! $marketplaceReturn['brings_goods_back'],
                              ])
                              title="{{ $marketplaceReturn['status'] ?? '—' }} · return {{ $marketplaceReturn['return_ref'] }}"
                              data-testid="omnichannel-returns-marketplace-return-{{ $row->id }}">
                            Retur {{ $channelLabel }}: {{ $marketplaceReturn['status_label'] }}
                            @if($marketplaceReturn['type_label'] && ! $marketplaceReturn['brings_goods_back'] && ($marketplaceReturn['type'] ?? null) === 'REFUND')
                            ({{ $marketplaceReturn['type_label'] }})
                            @endif
                            @if($marketplaceReturn['updated_at'])
                            <span class="font-normal text-gray-500">· {{ $marketplaceReturn['updated_at']->format('Y-m-d H:i') }}</span>
                            @endif
                        </span>
                        @endif
                    </td>
                    <td class="{{ $td }} font-mono text-xs break-all">
                        @if($sellInvoice !== '' && $sellTxnUrl)
                        <a href="{{ $sellTxnUrl }}"
                           class="font-medium text-blue-700 hover:underline"
                           data-testid="omnichannel-returns-sell-invoice-link-{{ $row->id }}">{{ $sellInvoice }}</a>
                        @elseif($sellInvoice !== '')
                        {{ $sellInvoice }}
                        @else
                        —
                        @endif
                    </td>
                    @if($showPaymentMethodColumn)
                    <td class="{{ $td }} text-xs text-gray-800"
                        data-testid="omnichannel-returns-payment-method-{{ $row->id }}">
                        {{ filled($row->order_payment_method ?? null) ? $row->order_payment_method : '—' }}
                    </td>
                    @endif
                    <td class="{{ $td }}">
                        @if($workflowStatus === 'posted')
                            <span class="rounded bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">Posted</span>
                            @if($postedReturnId > 0)
                                <a href="{{ route('transactions.show', $postedReturnId) }}" class="mt-1 block text-[11px] font-medium text-blue-700 hover:underline" data-testid="omnichannel-returns-txn-link-{{ $row->id }}">{{ in_array($postedReturnId, $flexiMoveBackTxnIds, true) ? 'MOVE balik FLEXI' : 'RETURN' }} #{{ $postedReturnId }}</a>
                            @endif
                        @elseif($workflowStatus === 'dismissed')
                            <span class="rounded bg-gray-200 px-2 py-0.5 text-xs font-medium text-gray-700">Di-skip</span>
                            @if($row->returnDismissedBy)
                                <span class="block text-[11px] text-gray-500">{{ $row->returnDismissedBy->username }}</span>
                            @endif
                        @elseif($workflowStatus === 'verified')
                            <span class="rounded bg-blue-100 px-2 py-0.5 text-xs font-medium text-blue-800">Verified</span>
                            @if($row->returnVerifiedBy)
                                <span class="block text-[11px] text-gray-500">{{ $row->returnVerifiedBy->username }}</span>
                            @endif
                        @else
                            <span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900">Pending verify</span>
                        @endif
                        @if($linkedReturnId && $workflowStatus !== 'posted')
                            <a href="{{ route('transactions.show', $linkedReturnId) }}" class="mt-1 block text-[11px] font-medium text-blue-700 hover:underline" data-testid="omnichannel-returns-detected-txn-{{ $row->id }}">RETURN #{{ $linkedReturnId }} terdeteksi</a>
                        @endif
                        @if($showVerifyAction && ! $sellExistsForRow)
                            <p class="mt-1 text-[11px] text-gray-500" data-testid="omnichannel-returns-flexi-move-back-hint-{{ $row->id }}">Order FLEXI tanpa SELL — Verify mengembalikan unit dari gudang FLEXI ke gudang asal.</p>
                        @elseif($reject && ! in_array($workflowStatus, ['posted', 'dismissed'], true))
                            <p class="mt-1 text-[11px] text-gray-500">{{ $reject }}</p>
                        @endif
                    </td>
                    <td class="{{ $td }} text-xs text-gray-600">
                        @if($ordersListUrl && $row->last_event_at)
                        <a href="{{ $ordersListUrl }}"
                           class="text-blue-700 hover:underline"
                           title="Buka di Current orders"
                           data-testid="omnichannel-returns-orders-link-{{ $row->id }}">{{ $row->last_event_at->format('Y-m-d H:i') }}</a>
                        @else
                        {{ optional($row->last_event_at)->format('Y-m-d H:i') ?? '—' }}
                        @endif
                    </td>
                    <td class="{{ $td }} text-right">
                        <div class="flex flex-wrap justify-end gap-1">
                            @if($manualSellOffer !== null && ($manualSellOffer['can_offer'] ?? false) && ! $sellExistsForRow)
                                @if(filled($manualSellOffer['url'] ?? null))
                                <form method="POST" action="{{ $manualSellOffer['url'] }}" class="inline">
                                    @csrf
                                    <button type="submit"
                                            class="rounded border border-emerald-600 bg-emerald-50 px-2 py-1 text-xs font-medium text-emerald-900 hover:bg-emerald-100"
                                            data-testid="omnichannel-returns-manual-sell-{{ $row->id }}">
                                        Buat SELL manual
                                    </button>
                                </form>
                                @elseif(filled($manualSellOffer['block_reason'] ?? null))
                                <span class="text-[10px] text-gray-600" data-testid="omnichannel-returns-manual-sell-hint-{{ $row->id }}">{{ $manualSellOffer['block_reason'] }}</span>
                                @endif
                            @endif
                            @if($showVerifyAction)
                            <form method="POST" action="{{ route('omnichannel.returns.verify', $row) }}"
                                  @class(['inline' => ! $needsCompletedReturnConfirm, 'w-full max-w-xs text-left' => $needsCompletedReturnConfirm])
                                  title="Konfirmasi fisik dan post RETURN (stok bertambah)">
                                @csrf
                                @if($needsCompletedReturnConfirm)
                                <p class="mb-1 text-[10px] text-amber-900/90"
                                   data-testid="omnichannel-returns-completed-hint-{{ $row->id }}">
                                    Status platform <strong>{{ $row->order_status }}</strong> (mis. <strong>IN_TRANSIT</strong> / dalam pengiriman atau <strong>COMPLETED</strong>) — detektor webhook/API belum menemukan jejak retur otomatis.
                                </p>
                                <label class="mb-1 flex items-start gap-1.5 text-[10px] text-amber-950">
                                    <input type="checkbox"
                                           name="confirm_completed_return"
                                           value="1"
                                           class="mt-0.5 rounded border-amber-400 text-amber-700 focus:ring-amber-500"
                                           data-testid="omnichannel-returns-confirm-completed-{{ $row->id }}">
                                    <span>Saya konfirmasi barang retur fisik diterima (override ops TikTok).</span>
                                </label>
                                @endif
                                <button type="submit"
                                        class="rounded border border-amber-300 bg-amber-50 px-2 py-1 text-xs font-medium text-amber-900 hover:bg-amber-100"
                                        data-testid="omnichannel-returns-verify-{{ $row->id }}">
                                    Verify
                                </button>
                            </form>
                            @endif
                            @if(($showPartialReturnByOrderId[$row->id] ?? false))
                            @php
                                $partialEnabled = (bool) ($canPartialReturnByOrderId[$row->id] ?? false);
                                $partialRejectHint = $partialRejectReasonByOrderId[$row->id] ?? null;
                                $partialTitle = $partialEnabled
                                    ? 'Buka form RETURN — hapus baris yang tidak diterima fisik, lalu submit manual'
                                    : ($partialRejectHint ?? 'Partial RETURN belum bisa diprefill');
                            @endphp
                            <a href="{{ route('omnichannel.returns.partial-return', $row) }}"
                               @class([
                                   'rounded border px-2 py-1 text-xs font-medium',
                                   'border-violet-300 bg-violet-50 text-violet-900 hover:bg-violet-100' => $partialEnabled,
                                   'border-violet-200 bg-violet-50/60 text-violet-700 opacity-80 hover:bg-violet-100/80' => ! $partialEnabled,
                               ])
                               title="{{ $partialTitle }}"
                               data-testid="omnichannel-returns-partial-{{ $row->id }}"
                               @if(! $partialEnabled) aria-disabled="true" @endif>
                                Partial
                            </a>
                            @if($showVerifyAction && $partialRejectHint && ! $partialEnabled)
                            <span class="w-full text-right text-[10px] text-violet-800/80" data-testid="omnichannel-returns-partial-hint-{{ $row->id }}">{{ $partialRejectHint }}</span>
                            @endif
                            @endif
                            @if($existingReturnId && $workflowStatus !== 'posted' && $workflowStatus !== 'dismissed')
                            <form method="POST" action="{{ route('omnichannel.returns.link-existing', $row) }}" class="inline"
                                  onsubmit="return confirm('Tandai sudah diposting ke RETURN #{{ $existingReturnId }}? Tidak ada transaksi atau stok baru.');">
                                @csrf
                                <button type="submit"
                                        class="rounded border border-indigo-300 bg-indigo-50 px-2 py-1 text-xs font-medium text-indigo-900 hover:bg-indigo-100"
                                        data-testid="omnichannel-returns-link-existing-{{ $row->id }}">
                                    Tandai sudah diposting
                                </button>
                            </form>
                            @endif
                            @if(($canDismissWithoutSellByOrderId[$row->id] ?? false))
                            <form method="POST" action="{{ route('omnichannel.returns.dismiss', $row) }}" class="inline"
                                  onsubmit="return confirm('Tutup retur tanpa SELL/RETURN di Aria? Stok fisik dan on_order tidak berubah.');">
                                @csrf
                                <button type="submit"
                                        class="rounded border border-gray-400 bg-gray-50 px-2 py-1 text-xs font-medium text-gray-900 hover:bg-gray-100"
                                        data-testid="omnichannel-returns-dismiss-no-sell-{{ $row->id }}">
                                    Tutup (tanpa SELL)
                                </button>
                            </form>
                            @elseif($dismissReady && $workflowStatus === 'pending_verification')
                            <form method="POST" action="{{ route('omnichannel.returns.dismiss', $row) }}" class="inline"
                                  onsubmit="return confirm('Skip baris ini dari antrian tanpa posting RETURN?');">
                                @csrf
                                <button type="submit"
                                        class="rounded border border-gray-300 bg-white px-2 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                                        data-testid="omnichannel-returns-dismiss-{{ $row->id }}">
                                    Skip
                                </button>
                            </form>
                            @endif
                            @if($dismissReady && $workflowStatus === 'dismissed')
                            <form method="POST" action="{{ route('omnichannel.returns.undismiss', $row) }}" class="inline"
                                  title="Kembalikan baris ini ke antrian verifikasi. Stok tidak berubah.">
                                @csrf
                                <button type="submit"
                                        class="rounded border border-gray-300 bg-white px-2 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50"
                                        data-testid="omnichannel-returns-undismiss-{{ $row->id }}">
                                    Batalkan skip
                                </button>
                            </form>
                            @endif
                            @if(($canPushJubelioStockByOrderId[$row->id] ?? false))
                            @php
                                $jubStatus = $jubelioStockStatusByOrderId[$row->id] ?? [];
                                $jubFailed = ($jubStatus['status'] ?? null) === 'failed';
                            @endphp
                            <form method="POST" action="{{ route('omnichannel.returns.push-jubelio-stock', $row) }}" class="inline flex flex-col items-end gap-0.5"
                                  title="Push posted RETURN receiver stock to Jubelio hub (AdjustStock) — not marketplace listing APIs">
                                @csrf
                                <button type="submit"
                                        class="rounded border px-2 py-1 text-xs font-medium {{ $jubFailed ? 'border-red-300 bg-red-50 text-red-900 hover:bg-red-100' : 'border-indigo-300 bg-indigo-50 text-indigo-900 hover:bg-indigo-100' }}"
                                        data-testid="omnichannel-returns-push-jubelio-stock-{{ $row->id }}">
                                    {{ $jubFailed ? 'Retry Jubelio stock' : 'Push Jubelio stock' }}
                                </button>
                                @if(!empty($jubStatus['error']))
                                <span class="max-w-xs text-right text-[10px] text-red-700" data-testid="omnichannel-returns-jubelio-stock-error-{{ $row->id }}">
                                    {{ $jubStatus['error'] }}
                                </span>
                                @elseif(($jubStatus['status'] ?? null) === 'success' && !empty($jubStatus['last_at']))
                                <span class="text-[10px] text-green-700" data-testid="omnichannel-returns-jubelio-stock-ok-{{ $row->id }}">
                                    OK · {{ $jubStatus['last_at'] }}
                                </span>
                                @endif
                            </form>
                            @endif
                            @if(($canPushMarketplaceListingByOrderId[$row->id] ?? false))
                            @php
                                $mpStatus = $marketplaceListingStatusByOrderId[$row->id] ?? [];
                                $mpFailed = ($mpStatus['status'] ?? null) === 'failed';
                            @endphp
                            <form method="POST" action="{{ route('omnichannel.returns.push-marketplace-listing', $row) }}" class="inline flex flex-col items-end gap-0.5"
                                  title="Push Aria sellable to Shopee + TikTok listing APIs for line SKUs — does not post RETURN, Jubelio hub, or change warehouse stock">
                                @csrf
                                <button type="submit"
                                        class="rounded border px-2 py-1 text-xs font-medium {{ $mpFailed ? 'border-red-300 bg-red-50 text-red-900 hover:bg-red-100' : 'border-teal-300 bg-teal-50 text-teal-900 hover:bg-teal-100' }}"
                                        data-testid="omnichannel-returns-push-marketplace-listing-{{ $row->id }}">
                                    {{ $mpFailed ? 'Retry marketplace listing' : 'Push marketplace listing' }}
                                </button>
                                @if(!empty($mpStatus['error']))
                                <span class="max-w-xs text-right text-[10px] text-red-700" data-testid="omnichannel-returns-marketplace-listing-error-{{ $row->id }}">
                                    {{ $mpStatus['error'] }}
                                </span>
                                @elseif(($mpStatus['status'] ?? null) === 'success' && !empty($mpStatus['last_at']))
                                <span class="text-[10px] text-green-700" data-testid="omnichannel-returns-marketplace-listing-ok-{{ $row->id }}">
                                    OK · {{ $mpStatus['last_at'] }}
                                </span>
                                @endif
                            </form>
                            @endif
                        </div>
                        @if($showVerifyAction)
                        <p class="mt-1 text-[10px] text-gray-400">Verify = fisik + RETURN semua baris · Partial = form manual</p>
                        @endif
                    </td>
                </tr>
                @if(($lineExclusionsReady ?? false) && $workflowStatus === 'pending_verification' && !empty($returnLinesByOrderId[$row->id] ?? []))
                <tr data-testid="omnichannel-returns-lines-row-{{ $row->id }}">
                    <td colspan="{{ $returnsTableColspan }}" class="border-t border-gray-100 bg-gray-50/80 px-3 py-3">
                        <form method="POST" action="{{ route('omnichannel.returns.line-exclusions', $row) }}" class="space-y-2"
                              data-testid="omnichannel-returns-line-exclusions-form-{{ $row->id }}">
                            @csrf
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-xs font-medium text-gray-700">Line items — Verify RETURN</p>
                                <p class="text-[10px] text-gray-500">Excluded lines are not posted on Verify; process them in Jubelio.</p>
                            </div>
                            <div class="overflow-x-auto rounded-lg border border-gray-200 bg-white">
                                <table class="w-full min-w-[32rem] text-left text-xs">
                                    <thead class="border-b border-gray-100 bg-gray-50 text-[10px] uppercase text-gray-500">
                                        <tr>
                                            <th class="px-2 py-1.5">SKU</th>
                                            <th class="px-2 py-1.5">Aria code</th>
                                            <th class="px-2 py-1.5 text-right">Qty</th>
                                            <th class="px-2 py-1.5 text-right">Exclude (Jubelio)</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                        @foreach($returnLinesByOrderId[$row->id] as $lineRow)
                                        <tr data-testid="omnichannel-returns-line-{{ $row->id }}-{{ $loop->index }}">
                                            <td class="px-2 py-1.5 font-mono">{{ $lineRow['sku'] }}</td>
                                            <td class="px-2 py-1.5 font-mono text-gray-600">{{ $lineRow['item_code'] ?? '—' }}</td>
                                            <td class="px-2 py-1.5 text-right tabular-nums">{{ rtrim(rtrim(number_format((float) $lineRow['qty'], 2, '.', ''), '0'), '.') }}</td>
                                            <td class="px-2 py-1.5 text-right">
                                                <label class="inline-flex cursor-pointer items-center gap-1.5 text-[11px] text-gray-700">
                                                    <input type="checkbox"
                                                           name="excluded_keys[]"
                                                           value="{{ $lineRow['key'] }}"
                                                           @checked($lineRow['excluded'] ?? false)
                                                           class="rounded border-gray-300 text-amber-600 focus:ring-amber-500"
                                                           data-testid="omnichannel-returns-line-exclude-{{ $row->id }}-{{ $loop->index }}">
                                                    @if($lineRow['excluded'] ?? false)
                                                    <span class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-900">Excluded</span>
                                                    @endif
                                                </label>
                                            </td>
                                        </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <button type="submit"
                                    class="h-8 rounded-lg border border-gray-300 bg-white px-3 text-xs font-medium text-gray-800 hover:bg-gray-50"
                                    data-testid="omnichannel-returns-save-line-exclusions-{{ $row->id }}">
                                Save line exclusions
                            </button>
                        </form>
                    </td>
                </tr>
                @endif
                @empty
                <tr>
                    <td colspan="{{ $returnsTableColspan }}" class="px-4 py-10 text-center text-sm text-gray-500">Tidak ada return pada filter ini.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($rows && $rows->hasPages())
    <div class="text-sm">{{ $rows->links() }}</div>
    @endif
    @endif
</div>
@endsection