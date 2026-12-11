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
    <form method="post" action="{{ route('omnichannel.settings.on-order-listing-sync.update') }}" class="mt-4 flex flex-wrap items-end gap-3"
          x-data="{
              masterEnabled: @js((bool) ($onOrderCrossChannelListingSync ?? false)),
              canEdit: @js((bool) ($canEditLowStock ?? false)),
              pickupInputDisabled() { return !this.canEdit || !this.masterEnabled; },
          }">
        @csrf
        <div class="flex w-full flex-col gap-3">
            <label class="flex cursor-pointer items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
                <input type="hidden" name="on_order_cross_channel_listing_sync" value="0">
                <input type="checkbox" name="on_order_cross_channel_listing_sync" value="1"
                       class="h-4 w-4 rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                       @checked($onOrderCrossChannelListingSync ?? false)
                       @disabled(! ($canEditLowStock ?? false))
                       @change="masterEnabled = $event.target.checked"
                       data-testid="omnichannel-settings-on-order-listing-sync-toggle">
                <span>Enable on-order cross-channel listing sync</span>
            </label>
            <div class="border-t border-gray-100 pt-3 dark:border-gray-700"
                 data-testid="omnichannel-settings-on-order-listing-sync-pickup-realign-block">
                <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    Shopee pickup realign listing sync
                </h3>
                <label class="mt-2 flex cursor-pointer items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
                    <input type="hidden" name="on_order_cross_channel_listing_sync_shopee_pickup_realign" value="0">
                    <input type="checkbox" name="on_order_cross_channel_listing_sync_shopee_pickup_realign" value="1"
                           class="h-4 w-4 rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                           @checked($onOrderPickupRealignCrossChannelListingSync ?? false)
                           :disabled="pickupInputDisabled()"
                           data-testid="omnichannel-settings-on-order-listing-sync-pickup-realign-toggle">
                    <span>Sync TikTok/Tokopedia after Shopee warehouse change (realign)</span>
                </label>
                <p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">
                    When Shopee moves pickup gudang and reservations realign, push sellable to TikTok/Tokopedia on <strong>both</strong> the old and new gudang. Requires the master toggle above (greyed out when master is off).
                </p>
                <p class="mt-1 text-[10px] text-gray-400 dark:text-gray-500">
                    Setting key: <code class="text-[10px]">on_order_cross_channel_listing_sync_shopee_pickup_realign</code>
                </p>
            </div>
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