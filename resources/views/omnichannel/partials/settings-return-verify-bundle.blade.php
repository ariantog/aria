<section id="omnichannel-settings-return-verify-bundle" class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
         data-testid="omnichannel-settings-return-verify-bundle">
    <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Return verify bundle (pilot)</h2>
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
        Saat diaktifkan, tombol <strong>Verify</strong> pada antrian Returns juga mem-posting <strong>RETURN</strong> (butuh <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">OMNICHANNEL_POST_RETURNS=true</code>) lalu push listing sellable ke <strong>semua channel terpetakan</strong> untuk baris SKU — tanpa allowlist pilot.
    </p>
    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
        Default off. Listing otomatis webhook (<code class="text-[11px]">OMNICHANNEL_RETURN_LISTING_SYNC</code>) tidak diperlukan untuk bundle ini.
        Break-glass: aksi manual <strong>Push semua channel listing</strong> dan <strong>Post</strong> tetap tersedia terpisah.
    </p>

    @if(! ($settingsTableExists ?? false))
    <p class="mt-4 text-sm text-amber-800">
        Table <code>omnichannel_settings</code> missing — run the omnichannel settings install migration before saving.
    </p>
    @else
    <form method="post" action="{{ route('omnichannel.settings.return-verify-bundle.update') }}" class="mt-4 flex flex-wrap items-end gap-3">
        @csrf
        <label class="flex cursor-pointer items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
            <input type="hidden" name="return_verify_bundle_post_and_listing" value="0">
            <input type="checkbox" name="return_verify_bundle_post_and_listing" value="1"
                   class="h-4 w-4 rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                   @checked($returnVerifyBundlePostAndListing ?? false)
                   @disabled(! ($canEditLowStock ?? false))
                   data-testid="omnichannel-settings-return-verify-bundle-toggle">
            <span>Setelah Verify: post RETURN lalu push listing semua channel</span>
        </label>
        @if($canEditLowStock ?? false)
        <button type="submit"
                class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                data-testid="omnichannel-settings-return-verify-bundle-save">
            Save
        </button>
        @else
        <p class="text-xs text-gray-500">Requires <code>omnichannel-settings-edit</code> or superadmin.</p>
        @endif
    </form>
    @endif
</section>