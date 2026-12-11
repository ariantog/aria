<section id="omnichannel-settings-on-order-listing-sync" class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
         data-testid="omnichannel-settings-on-order-listing-sync">
    <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">On-order cross-channel listing sync</h2>
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
        After <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">on_order</code> reserve on a mapped gudang, push updated <strong>sellable listing qty</strong> to other marketplace shops — never the shop that originated the sale.
    </p>
  <ul class="mt-2 list-inside list-disc text-xs text-gray-500 dark:text-gray-400">
        <li><strong>Domestic Shopee Indonesia</strong> — does not push to other domestic Shopee shops (shared physical pool); still pushes to TikTok / Tokopedia ingress and Shopee FLEXI export shops when mapped.</li>
        <li><strong>TikTok Shop</strong> (incl. Tokopedia rows on TikTok ingress) — pushes to Shopee and other TikTok shops as mapped.</li>
        <li><strong>Shopee FLEXI export</strong> — same master switch; FLEXI follow-up keeps excluding domestic Indonesia Shopee targets.</li>
    </ul>
    <p class="mt-2 text-xs text-gray-500">
        Semua SKU terhubung pada gudang yang sama ikut disinkronkan ke toko marketplace lain yang ter-mapping.
        Env fallback when unset here: <code class="text-[11px]">MARKETPLACE_ON_ORDER_CROSS_CHANNEL_LISTING_SYNC</code> (default off).
    </p>

    @if(! ($settingsTableExists ?? false))
    <p class="mt-4 text-sm text-amber-800">
        Table <code>omnichannel_settings</code> missing — run the omnichannel settings install migration before saving.
    </p>
    @else
    <form method="post" action="{{ route('omnichannel.settings.on-order-listing-sync.update') }}" class="mt-4 flex flex-wrap items-end gap-3">
        @csrf
        <div class="flex w-full flex-col gap-3">
            <label class="flex cursor-pointer items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
                <input type="hidden" name="on_order_cross_channel_listing_sync" value="0">
                <input type="checkbox" name="on_order_cross_channel_listing_sync" value="1"
                       class="h-4 w-4 rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                       @checked($onOrderCrossChannelListingSync ?? false)
                       @disabled(! ($canEditLowStock ?? false))
                       data-testid="omnichannel-settings-on-order-listing-sync-toggle">
                <span>Enable on-order cross-channel listing sync</span>
            </label>
            <label class="flex cursor-pointer items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
                <input type="hidden" name="on_order_cross_channel_listing_sync_shopee_pickup_realign" value="0">
                <input type="checkbox" name="on_order_cross_channel_listing_sync_shopee_pickup_realign" value="1"
                       class="h-4 w-4 rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                       @checked($onOrderPickupRealignCrossChannelListingSync ?? false)
                       @disabled(! ($canEditLowStock ?? false))
                       data-testid="omnichannel-settings-on-order-listing-sync-pickup-realign-toggle">
                <span>Sync listings after Shopee warehouse change (realign)</span>
            </label>
            <p class="text-[11px] text-gray-500 dark:text-gray-400">
                When Shopee moves pickup gudang and reservations realign, push sellable to TikTok/Tokopedia on <strong>both</strong> the old and new gudang. Requires the master toggle above.
            </p>
        </div>
        @if($canEditLowStock ?? false)
        <button type="submit"
                class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                data-testid="omnichannel-settings-on-order-listing-sync-save">
            Save
        </button>
        @else
        <p class="text-xs text-gray-500">Requires <code>omnichannel-settings-edit</code> or superadmin.</p>
        @endif
    </form>
    @endif
</section>