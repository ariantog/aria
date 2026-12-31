<section id="omnichannel-settings-on-order-moves-qty" class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800/50"
         data-testid="omnichannel-settings-on-order-moves-qty">
    <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Order masuk mengurangi qty gudang</h2>
    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
        Saat aktif, order marketplace baru langsung memindahkan stok dari <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">qty</code>
        ke <code class="rounded bg-gray-100 px-1 text-xs dark:bg-gray-800">on_order</code>:
        qty 10, order 2 pcs → qty 8, on_order 2. Stok di rak = qty + on_order sampai paket diserahkan ke kurir.
    </p>
    <ul class="mt-2 list-inside list-disc text-xs text-gray-500 dark:text-gray-400">
        <li>Batal <strong>sebelum</strong> keluar gudang → unit kembali ke qty (bisa sebagian, mis. 1 dari 2).</li>
        <li>Posting SELL memakai unit on_order milik order itu dulu; qty tidak dipotong dua kali.</li>
        <li>Batal <strong>setelah</strong> keluar gudang → SELL harus diposting dulu, stok kembali hanya lewat Returns → Verify.</li>
        <li>Stok kurang saat order masuk → yang ada saja yang dipindahkan; qty tidak pernah minus.</li>
        <li>Mematikan switch hanya menghentikan pemindahan baru. Unit yang sudah dipindahkan tetap dikembalikan dengan benar.</li>
    </ul>
    <p class="mt-2 text-xs text-gray-500">
        Order yang sudah ada sebelum switch aktif tetap memakai aturan lama sampai dikonversi. Default off.
    </p>

    @if(! ($settingsTableExists ?? false))
    <p class="mt-4 text-sm text-amber-800">
        Table <code>omnichannel_settings</code> missing — run the omnichannel settings install migration before saving.
    </p>
    @elseif(! ($onOrderMovesQtyColumnReady ?? false))
    <p class="mt-4 text-sm text-amber-800">
        Kolom <code>marketplace_on_order_reservations.qty_moved</code> belum ada — jalankan <code>php artisan migrate</code> dulu.
    </p>
    @else
    <form method="post" action="{{ route('omnichannel.settings.on-order-moves-qty.update') }}" class="mt-4 flex flex-wrap items-end gap-3">
        @csrf
        <label class="flex w-full cursor-pointer items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
            <input type="hidden" name="on_order_moves_qty" value="0">
            <input type="checkbox" name="on_order_moves_qty" value="1"
                   class="h-4 w-4 rounded border-gray-300 text-blue-700 focus:ring-blue-600"
                   @checked($onOrderMovesQty ?? false)
                   @disabled(! ($canEditLowStock ?? false))
                   data-testid="omnichannel-settings-on-order-moves-qty-toggle">
            <span>Order masuk mengurangi qty gudang (reserve moves quantity)</span>
        </label>
        <p class="w-full text-[10px] text-gray-400 dark:text-gray-500">
            Setting key: <code class="text-[10px]">on_order_moves_qty</code>
        </p>
        @if($canEditLowStock ?? false)
        <button type="submit"
                class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                data-testid="omnichannel-settings-on-order-moves-qty-save">
            Save
        </button>
        @else
        <p class="text-xs text-gray-500">Requires <code>omnichannel-settings-edit</code> or superadmin.</p>
        @endif
    </form>
    @endif
</section>
