<div class="flex flex-col gap-4">
    @include('omnichannel.partials.settings-listing-qty-test')

<div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-listing-sync-audit">
    <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
        <h2 class="text-sm font-medium text-gray-700 dark:text-gray-200">Return listing — read-back audit</h2>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
            Auto return listing (ops): <a href="{{ route('omnichannel.settings.index', ['tab' => 'fulfillment']) }}#omnichannel-settings-return-verify-bundle" class="text-blue-700 hover:underline">Settings → Fulfillment</a>
            toggle <strong>{{ ($returnAutoListingOpsEnabled ?? false) ? 'on' : 'off' }}</strong>
            — post-verify push untuk semua SKU terhubung (bukan webhook return). Legacy env <code class="text-[10px]">OMNICHANNEL_RETURN_LISTING_SYNC</code>
            <strong>{{ ($returnListingSyncEnvFallback ?? false) ? 'on' : 'off' }}</strong> hanya fallback maintainer.
        </p>
    </div>
    <div class="p-3">
        @if(! ($listingPushTableExists ?? false))
            <p class="text-sm text-amber-800">
                Tabel <code>marketplace_listing_stock_pushes</code> belum ada — jalankan migrasi listing push.
            </p>
        @elseif(($listingSyncPushes ?? collect())->isEmpty())
            <p class="text-sm text-gray-600">Belum ada baris audit listing push (maks. 50 terakhir).</p>
        @else
        <div class="overflow-x-auto">
                <table class="w-full min-w-[720px] text-left text-xs text-gray-700 dark:text-gray-200">
                    <thead class="border-b border-gray-200 text-[10px] font-medium uppercase text-gray-500 dark:border-gray-600">
                        <tr>
                            <th class="px-2 py-2">Waktu</th>
                            <th class="px-2 py-2">SKU</th>
                            <th class="px-2 py-2">Order</th>
                            <th class="px-2 py-2">Push</th>
                            <th class="px-2 py-2 text-right">Shopee before</th>
                            <th class="px-2 py-2 text-right">Aria req</th>
                            <th class="px-2 py-2 text-right">Shopee after</th>
                            <th class="px-2 py-2">Trigger / outcome</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach($listingSyncPushes as $row)
                        <tr data-testid="listing-push-row-{{ $row->id }}">
                            <td class="whitespace-nowrap px-2 py-2 text-gray-600">
                                {{ $row->pushed_at?->format('Y-m-d H:i') ?? $row->created_at?->format('Y-m-d H:i') }}
                            </td>
                            <td class="px-2 py-2 font-mono">
                                {{ $row->item?->code ?? 'item '.$row->item_id }}
                            </td>
                            <td class="px-2 py-2 font-mono">{{ $row->order_ref ?? '—' }}</td>
                            <td class="px-2 py-2">
                                @if($row->shopee_push_code)
                                    <span class="rounded bg-gray-100 px-1 py-0.5 font-mono dark:bg-gray-700">code {{ $row->shopee_push_code }}</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-2 py-2 text-right font-mono">{{ $row->marketplace_qty_before ?? '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono font-medium">{{ $row->requested_qty }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $row->marketplace_qty_after ?? '—' }}</td>
                            <td class="px-2 py-2">
                                <span class="block text-[10px] text-gray-500">{{ $row->trigger }} · {{ $row->channel }}</span>
                                <span class="font-medium {{ $row->outcome === 'success' ? 'text-green-700' : ($row->outcome === 'failed' ? 'text-red-700' : 'text-gray-700') }}">{{ $row->outcome }}</span>
                                @if($row->outcome === 'failed' && filled($row->error_message ?? null))
                                <span class="mt-0.5 block text-[10px] text-red-600">{{ \Illuminate\Support\Str::limit($row->error_message, 120) }}</span>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <p class="mt-3 text-[10px] text-gray-500">
            Shopee stock read via Open API <code>get_model_list</code> (Stock Checker OAuth). Lihat
            <code class="text-[10px]">doc/omnichannel-return-listing-readback.md</code> untuk push Console yang disarankan.
        </p>

        @if(($shopeePushInboxForOrders ?? collect())->isNotEmpty())
        <details class="mt-4 rounded-lg border border-gray-200 p-2 dark:border-gray-700">
            <summary class="cursor-pointer text-xs font-medium text-gray-700 dark:text-gray-200">Shopee push inbox (order pada audit di atas)</summary>
            <ul class="mt-2 space-y-1 text-[10px] text-gray-600 dark:text-gray-400">
                @foreach($shopeePushInboxForOrders as $ordersn => $inboxRows)
                    @foreach($inboxRows as $inbox)
                    <li>
                        <span class="font-mono">{{ $ordersn }}</span>
                        · code <strong>{{ $inbox->push_code }}</strong>
                        · {{ $inbox->order_status ?? '—' }}
                        · {{ $inbox->created_at?->format('Y-m-d H:i:s') }}
                    </li>
                    @endforeach
                @endforeach
            </ul>
        </details>
        @endif
    </div>
</div>
</div>