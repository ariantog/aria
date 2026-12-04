@php
/** @var \App\Models\Jubelioorder $order */
/** @var array{visible: bool, blocks_native: bool, can_hand_off_native: bool, is_deferred: bool} $queueMaintainer */
@endphp
<section class="rounded-xl border border-amber-200 bg-amber-50/80 p-6 shadow-sm dark:border-amber-800 dark:bg-amber-950/30"
         data-testid="jubelio-queue-maintainer">
    <h2 class="mb-1 text-lg font-semibold text-amber-900 dark:text-amber-100">Maintainer — antrian native</h2>
    <p class="mb-4 text-xs text-amber-800/90 dark:text-amber-200/80">
        Permission <code class="rounded bg-white/60 px-1 dark:bg-black/30">omnichannel-tools</code>.
        Untuk invoice Shopee/TikTok yang diposting lewat native omnichannel, bukan Jubelio cron.
    </p>

    <dl class="mb-4 space-y-2 text-sm">
        <div class="flex justify-between gap-2">
            <dt class="text-amber-900/70 dark:text-amber-200/70">status</dt>
            <dd class="font-mono font-medium">{{ $order->status }}</dd>
        </div>
        <div class="flex justify-between gap-2">
            <dt class="text-amber-900/70 dark:text-amber-200/70">error_type</dt>
            <dd class="font-mono font-medium">{{ $order->error_type }}</dd>
        </div>
        <div class="flex justify-between gap-2">
            <dt class="text-amber-900/70 dark:text-amber-200/70">execute_by</dt>
            <dd class="font-mono font-medium">{{ $order->execute_by ?? '—' }}</dd>
        </div>
        <div class="flex justify-between gap-2">
            <dt class="text-amber-900/70 dark:text-amber-200/70">Memblokir native</dt>
            <dd class="font-medium">{{ ($queueMaintainer['blocks_native'] ?? false) ? 'Ya' : 'Tidak' }}</dd>
        </div>
        @if($order->error)
        <div>
            <dt class="mb-1 text-amber-900/70 dark:text-amber-200/70">error</dt>
            <dd class="rounded border border-amber-200 bg-white/70 p-2 font-mono text-xs text-gray-800 dark:border-amber-800 dark:bg-gray-900/50 dark:text-gray-200">{{ $order->error }}</dd>
        </div>
        @endif
    </dl>

    @if($queueMaintainer['can_hand_off_native'] ?? false)
    <form method="POST"
          action="{{ route('jubelio.hand-off-native', $order) }}"
          class="mb-4"
          onsubmit="return confirm('Serahkan baris antrian ini ke posting native omnichannel? Tidak ada transaksi Jubelio yang dibuat.')">
        @csrf
        <button type="submit"
                class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-blue-700 px-4 py-2 text-sm font-medium text-white hover:bg-blue-800"
                data-testid="jubelio-hand-off-native">
            Hand off ke native omnichannel
        </button>
    </form>
    @elseif($queueMaintainer['is_deferred'] ?? false)
    <p class="mb-4 text-xs text-amber-900 dark:text-amber-100">Baris sudah ditandai dilewati untuk native omnichannel.</p>
    @endif

    <details class="rounded-lg border border-amber-300/60 bg-white/50 dark:border-amber-700 dark:bg-gray-900/40">
        <summary class="cursor-pointer px-3 py-2 text-sm font-medium text-amber-900 dark:text-amber-100">Edit kolom sinkronisasi (lanjutan)</summary>
        <form method="POST"
              action="{{ route('jubelio.queue-maintainer', $order) }}"
              class="space-y-3 border-t border-amber-200 p-3 dark:border-amber-800"
              data-testid="jubelio-queue-maintainer-form"
              onsubmit="return confirm('Nilai salah dapat memblokir atau merusak posting. Lanjutkan?')">
            @csrf
            <p class="text-[10px] text-amber-900/80 dark:text-amber-200/70">
                Hanya untuk pemeliharaan: <strong>status</strong> 0=pending, 1=gagal, 2=selesai;
                <strong>error_type</strong> mengikuti <code>JubelioOrderSyncStatus</code> (mis. 4=skipped, 10=success).
            </p>
            <div>
                <label for="queue-maintainer-status" class="text-xs font-medium uppercase text-gray-600">status</label>
                <select id="queue-maintainer-status"
                        name="status"
                        class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800"
                        data-testid="jubelio-queue-maintainer-status">
                    <option value="0" @selected((int) $order->status === 0)>0 — Pending</option>
                    <option value="1" @selected((int) $order->status === 1)>1 — Failed</option>
                    <option value="2" @selected((int) $order->status === 2)>2 — Processed</option>
                </select>
            </div>
            <div>
                <label for="queue-maintainer-error-type" class="text-xs font-medium uppercase text-gray-600">error_type</label>
                <input type="number"
                       id="queue-maintainer-error-type"
                       name="error_type"
                       min="0"
                       max="99"
                       value="{{ (int) $order->error_type }}"
                       class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800"
                       data-testid="jubelio-queue-maintainer-error-type" />
            </div>
            <div>
                <label for="queue-maintainer-error" class="text-xs font-medium uppercase text-gray-600">error (teks)</label>
                <textarea id="queue-maintainer-error"
                          name="error"
                          rows="3"
                          class="mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800"
                          data-testid="jubelio-queue-maintainer-error">{{ $order->error }}</textarea>
            </div>
            <button type="submit"
                    class="inline-flex w-full items-center justify-center rounded-lg border border-amber-400 bg-amber-100 px-4 py-2 text-sm font-medium text-amber-900 hover:bg-amber-200 dark:border-amber-600 dark:bg-amber-900/50 dark:text-amber-100"
                    data-testid="jubelio-queue-maintainer-submit">
                Simpan kolom antrian
            </button>
        </form>
    </details>
</section>