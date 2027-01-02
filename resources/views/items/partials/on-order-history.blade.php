{{--
    On-order history of one item: every time a marketplace order took units out of warehouse qty or gave
    them back (App\Services\Marketplace\MarketplaceOnOrderMoveHistory). Read-only.

    The list reads in units held by orders, which only these lines change. Warehouse qty also changes
    through purchases, returns, moves and sales to other customers, which are not in this list, so its
    numbers do not follow on from one line to the next (ari, 2027-01-03: "the qty is guaranteed to make
    users confused"). That column is therefore hidden until the user asks for it.
--}}
@props(['history'])
@php
    $fmtUnits = fn ($v) => $v === null ? '—' : format_amount($v, 2);
    $transactionsUrl = (($isAsset ?? false) ? '/assetlancar' : '/items').'/'.$item->id.'/transactions';
@endphp
<div class="mt-6" id="on-order-history" data-testid="item-on-order-history" x-data="{ showQty: false }">
    <div class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 border-b border-gray-100 px-6 py-4">
            <div class="min-w-0 flex-1">
                <h3 class="text-sm font-semibold uppercase tracking-wider text-gray-900">On-order history</h3>
                <p class="mt-1 text-xs text-gray-500">
                    Every time a marketplace order took units for itself, or let them go again. Newest first.
                </p>
                <p class="mt-1 text-xs text-gray-500" data-testid="item-on-order-history-scope">
                    Only marketplace orders are listed. Purchases, returns, moves between warehouses and sales to
                    other customers are in the
                    <a href="{{ $transactionsUrl }}" class="text-blue-700 hover:underline">Transaction tab</a>:
                    they change a warehouse's qty, never the units held by orders.
                </p>
            </div>
            @if(! $history->isEmpty())
                <label class="flex shrink-0 cursor-pointer items-center gap-2 text-xs text-gray-600">
                    <input type="checkbox" x-model="showQty" class="rounded border-gray-300 text-blue-600" data-testid="item-on-order-history-qty-toggle">
                    Show warehouse qty
                </label>
            @endif
        </div>

        @if($history->isEmpty())
            <p class="px-6 py-6 text-sm text-gray-500" data-testid="item-on-order-history-empty">
                No marketplace order has reserved this item since the history started.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-100 text-sm" data-testid="item-on-order-history-table">
                    <thead class="bg-gray-50 text-left text-[10px] font-bold uppercase tracking-widest text-gray-500">
                        <tr>
                            <th class="px-4 py-2.5">Time</th>
                            <th class="px-4 py-2.5">Warehouse</th>
                            <th class="px-4 py-2.5">Order</th>
                            <th class="px-4 py-2.5">What happened</th>
                            <th class="px-4 py-2.5 text-right">Units</th>
                            <th class="px-4 py-2.5 text-right">Held by orders</th>
                            <th class="px-4 py-2.5 text-right" x-show="showQty" x-cloak>Warehouse qty at that moment</th>
                            <th class="px-4 py-2.5">By</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($history as $line)
                            @php
                                $units = (float) $line->units;
                                $isOpening = $line->reason === \App\Models\MarketplaceOnOrderMove::REASON_OPENING;
                                $isSold = $line->reason === \App\Models\MarketplaceOnOrderMove::REASON_SOLD;
                                $unitsColour = $units > 0 ? 'text-orange-600' : ($isSold ? 'text-gray-800' : 'text-green-700');
                                $unitsNote = $isOpening ? 'already held' : ($units > 0 ? 'taken' : ($isSold ? 'sold' : 'given back'));
                            @endphp
                            <tr data-testid="item-on-order-history-row" data-reason="{{ $line->reason }}">
                                <td class="whitespace-nowrap px-4 py-2.5 text-gray-600">{{ $line->created_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td class="px-4 py-2.5 text-gray-900">{{ $line->warehouse_name }}</td>
                                <td class="px-4 py-2.5">
                                    <span class="text-[10px] font-semibold uppercase text-gray-500">{{ $line->channel_label }}</span>
                                    @if($line->order_url)
                                        <a href="{{ $line->order_url }}" class="block font-mono text-xs text-blue-700 hover:underline" data-testid="item-on-order-history-order-link">{{ $line->order_ref }}</a>
                                    @else
                                        <span class="block font-mono text-xs text-gray-800">{{ $line->order_ref }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-gray-800">
                                    {{ $line->reasonLabel() }}
                                    @if($line->transaction_id)
                                        <a href="{{ route('transactions.show', $line->transaction_id) }}" class="ml-1 text-xs text-blue-700 hover:underline" data-testid="item-on-order-history-sell-link">sale #{{ $line->transaction_id }}</a>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono font-semibold {{ $unitsColour }}" data-testid="item-on-order-history-units">
                                    {{ $units > 0 ? '+' : '−' }}{{ $fmtUnits(abs($units)) }}
                                    <span class="block text-[10px] font-normal text-gray-500">{{ $unitsNote }}</span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono text-gray-800" data-testid="item-on-order-history-held">
                                    {{ $fmtUnits($line->stock_held_before) }} → {{ $fmtUnits($line->stock_held_after) }}
                                    <span class="block text-[10px] text-gray-500">this order: {{ $fmtUnits($line->held_before) }} → {{ $fmtUnits($line->held_after) }}</span>
                                </td>
                                <td class="whitespace-nowrap px-4 py-2.5 text-right font-mono text-gray-500" x-show="showQty" x-cloak data-testid="item-on-order-history-qty">
                                    @if($line->quantity_before === null)
                                        —
                                    @elseif($isOpening)
                                        {{ $fmtUnits($line->quantity_after) }}
                                    @else
                                        {{ $fmtUnits($line->quantity_before) }} → {{ $fmtUnits($line->quantity_after) }}
                                    @endif
                                </td>
                                <td class="px-4 py-2.5 text-xs text-gray-600">{{ $line->user_name ?? 'Automatic' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if($history->hasPages())
                <div class="border-t border-gray-100 px-6 py-3">
                    {{ $history->appends(request()->query())->fragment('on-order-history')->links() }}
                </div>
            @endif
        @endif

        <div class="border-t border-gray-100 bg-gray-50 px-6 py-3 text-[11px] leading-relaxed text-gray-500">
            <p><span class="font-semibold text-gray-700">Held by orders</span> is what all marketplace orders together have taken out of that warehouse's qty and not yet sold or given back. Only the lines in this list change it, so each line starts where the line before it (for the same warehouse) ended. It can be lower than "Aria on order" above, which also counts units an order wants but the shelf could not give (short stock).</p>
            <p>When a sale posts, the order lets its units go and the sale takes them from the warehouse in the same step. The sale itself is in the Transaction tab.</p>
            <p x-show="showQty" x-cloak data-testid="item-on-order-history-qty-note"><span class="font-semibold text-gray-700">Warehouse qty at that moment</span> is the qty of that warehouse just before and just after the line. Between two lines the qty also changes through purchases, returns, moves and sales to other customers, so a line does not start where the line before it ended. On a "Sale posted" line the qty goes up by the units the order lets go, and the sale takes them out again at once.</p>
        </div>
    </div>
</div>
