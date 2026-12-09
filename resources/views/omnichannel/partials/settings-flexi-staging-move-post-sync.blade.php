<section id="omnichannel-settings-flexi-staging-move-post-sync" class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
         data-testid="omnichannel-settings-flexi-staging-move-post-sync">
    <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">After FLEXI staging MOVE</h2>
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
        Optional follow-up after auto <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">MOVE</code> pickup → FLEXI staging gudang
        (<code class="text-[11px]">FLEXI-STG-*</code>). Defaults are <strong>off</strong>; failures do not roll back the Aria move.
    </p>
    <ul class="mt-2 list-inside list-disc text-xs text-gray-500 dark:text-gray-400">
        <li><strong>Jubelio</strong> — pushes both mapped warehouse sides (deduct pickup, add staging). Requires <code class="text-[11px]">JUBELIO_ACTIVE</code> and <code class="text-[11px]">jubeliosyncs</code> per gudang; unlinked SKUs are skipped like manual sync.</li>
        <li><strong>TikTok listings</strong> — listing API only (not Shopee domestic). Updates sellable qty at <strong>pickup</strong> and <strong>staging</strong> gudang after the move. When enabled, FLEXI on_order listing sync skips TikTok to avoid double-push.</li>
    </ul>
    <p class="mt-2 text-xs text-gray-500">
        Env fallback when unset in DB:
        <code class="text-[11px]">SHOPEE_FLEXI_STAGING_MOVE_SYNC_JUBELIO</code>,
        <code class="text-[11px]">SHOPEE_FLEXI_STAGING_MOVE_SYNC_TIKTOK</code> (both default off).
    </p>

    @if(! ($settingsTableExists ?? false))
    <p class="mt-4 text-sm text-amber-800">
        Table <code>omnichannel_settings</code> missing — run the omnichannel settings install migration before saving.
    </p>
    @else
    <form method="post" action="{{ route('omnichannel.settings.flexi-staging-move-post-sync.update') }}" class="mt-4 space-y-3">
        @csrf
        <label class="flex cursor-pointer items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
            <input type="hidden" name="flexi_staging_move_sync_jubelio" value="0">
            <input type="checkbox" name="flexi_staging_move_sync_jubelio" value="1"
                   class="h-4 w-4 rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                   @checked($flexiStagingMoveSyncJubelio ?? false)
                   @disabled(! ($canEditLowStock ?? false))
                   data-testid="omnichannel-settings-flexi-staging-move-sync-jubelio">
            <span>Sync Jubelio after FLEXI staging move</span>
        </label>
        <label class="flex cursor-pointer items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
            <input type="hidden" name="flexi_staging_move_sync_tiktok" value="0">
            <input type="checkbox" name="flexi_staging_move_sync_tiktok" value="1"
                   class="h-4 w-4 rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                   @checked($flexiStagingMoveSyncTiktok ?? false)
                   @disabled(! ($canEditLowStock ?? false))
                   data-testid="omnichannel-settings-flexi-staging-move-sync-tiktok">
            <span>Sync TikTok listings after FLEXI staging move</span>
        </label>
        @if($canEditLowStock ?? false)
        <button type="submit"
                class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                data-testid="omnichannel-settings-flexi-staging-move-post-sync-save">
            Save
        </button>
        @else
        <p class="text-xs text-gray-500">Requires <code>omnichannel-settings-edit</code> or superadmin.</p>
        @endif
    </form>
    @endif
</section>