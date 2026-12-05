<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Panduan Cek — Omnichannel &amp; Cutover Fulfillment</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #111;
            line-height: 1.45;
            margin: 0;
            padding: 0;
        }
        h1 { font-size: 18px; margin: 0 0 6px; color: #1e3a8a; }
        h2 { font-size: 14px; margin: 16px 0 8px; padding-bottom: 3px; border-bottom: 1px solid #cbd5e1; color: #1e40af; }
        h3 { font-size: 12px; margin: 10px 0 6px; color: #334155; }
        p { margin: 0 0 8px; }
        ul, ol { margin: 0 0 10px 18px; padding: 0; }
        li { margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; margin: 8px 0 12px; font-size: 10px; }
        th, td { border: 1px solid #cbd5e1; padding: 5px 7px; text-align: left; vertical-align: top; }
        th { background: #f1f5f9; font-weight: bold; }
        .meta { font-size: 10px; color: #64748b; margin-bottom: 14px; }
        .box { background: #f8fafc; border: 1px solid #e2e8f0; padding: 8px 10px; margin: 8px 0; border-radius: 2px; }
        .warn { background: #fffbeb; border-color: #fde68a; }
        .ok { background: #f0fdf4; border-color: #bbf7d0; }
        code, .mono { font-family: DejaVu Sans Mono, monospace; font-size: 10px; }
        .check { list-style-type: square; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    <h1>Panduan Cek Operasional — Omnichannel (hingga cutover fulfillment)</h1>
    <p class="meta">Aria · Dicetak {{ $generatedAt }} ({{ config('app.timezone', 'Asia/Jakarta') }})</p>
    <p>Dokumen ini berisi <strong>daftar periksa</strong> untuk tim ops dan maintainer sebelum/sesudah mengaktifkan fulfillment native (posting SELL/RETURN dari marketplace tanpa mengandalkan cron Jubelio sell). Baca berurutan dari atas. Panduan teknis penautan SKU terpisah: unduh <em>Panduan item link</em> di halaman <strong>Omnichannel → Item links</strong>.</p>

    <div class="box warn">
        <strong>Prinsip penting (2026-11):</strong> Stok fisik di Aria hanya berubah lewat transaksi yang diposting. Native SELL mencocokkan baris order hanya lewat <strong>SKU yang sudah tertaut</strong> ke Shopee/TikTok (bukan tebak dari kode barcode saja). Satu baris tidak tertaut = seluruh order gagal diposting (fail-closed).
    </div>

    <h2>1. Ringkasan fitur yang perlu Anda kenal</h2>
    <table>
        <thead>
            <tr><th>Area</th><th>Menu / URL</th><th>Fungsi singkat</th></tr>
        </thead>
        <tbody>
            <tr>
                <td>Hub link SKU</td>
                <td class="mono">/omnichannel/item-links</td>
                <td>Daftar SKU belum tertaut, auto-link Shopee/TikTok, ekspor CSV</td>
            </tr>
            <tr>
                <td>Gagal auto-link</td>
                <td class="mono">/omnichannel/item-link-failures</td>
                <td>Antrean SKU macet auto-link; reset &amp; link manual</td>
            </tr>
            <tr>
                <td>Settings fulfillment</td>
                <td class="mono">/omnichannel/settings?tab=fulfillment</td>
                <td>Gate native SELL: <strong>Shipped (platform)</strong> (disarankan)</td>
            </tr>
            <tr>
                <td>Order omnichannel</td>
                <td class="mono">/omnichannel/orders</td>
                <td>Kartu Native SELL posted / eligible / errors</td>
            </tr>
            <tr>
                <td>Return marketplace</td>
                <td class="mono">/omnichannel/returns</td>
                <td>Verifikasi fisik barang return sebelum post RETURN</td>
            </tr>
            <tr>
                <td>Transaksi</td>
                <td>Halaman detail transaksi</td>
                <td>Push/retry stok listing per channel + pesan error push</td>
            </tr>
        </tbody>
    </table>

    <h2>2. Sebelum go-live — penautan SKU (wajib)</h2>
    <table>
        <thead>
            <tr><th>Channel</th><th>Kolom di item Aria</th><th>Harus terisi?</th></tr>
        </thead>
        <tbody>
            <tr>
                <td>Shopee</td>
                <td><span class="mono">shopee_item_id</span> + <span class="mono">shopee_model_id</span></td>
                <td>Ya, keduanya</td>
            </tr>
            <tr>
                <td>TikTok / Tokopedia</td>
                <td><span class="mono">tiktok_shop_product_id</span> + <span class="mono">tiktok_shop_sku_id</span></td>
                <td>Ya, keduanya</td>
            </tr>
        </tbody>
    </table>
    <h3>Checklist link SKU</h3>
    <ul class="check">
        <li>Pemetaan gudang ↔ toko sudah ada (Shopee Warehouse Map, TikTok Shop mapping).</li>
        <li>Buka <strong>Item links</strong>; untuk gudang utama, backlog “belum tertaut” menurun setelah auto-link batch.</li>
        <li>Halaman <strong>auto-link failures</strong> kosong atau hanya SKU yang memang perlu tangan.</li>
        <li>SKU fast-moving di marketplace sudah punya ID lengkap (uji 5–10 SKU sampel).</li>
        <li>Tim sudah membaca panduan PDF item link (tombol di halaman Item links).</li>
    </ul>

    <h2>3. Deploy &amp; migrasi (maintainer)</h2>
    <ul>
        <li>Jalankan migrasi yang belum ada di production <strong>satu per satu</strong> (<span class="mono">php artisan migrate --path=...</span>), terutama tabel push listing, TikTok auto-link, kolom error push.</li>
        <li>Generate permission modul TikTok Shop jika tab link baru belum muncul.</li>
        <li>Setelah deploy, smoke test: buka Item links, Settings fulfillment, satu order omnichannel.</li>
    </ul>

    <div class="page-break"></div>

    <h2>4. Push stok listing &amp; retry</h2>
    <ul class="check">
        <li>Gagal push tercatat di audit listing (dan tampil di UI transaksi bila ada).</li>
        <li>Di halaman transaksi: gunakan <strong>Retry</strong> per channel (Shopee terpisah dari TikTok/Tokopedia).</li>
        <li>Return Shopee: push listing manual di menu Returns bila dipakai (sync otomatis return default mati).</li>
    </ul>

    <h2>5. Native SELL — gate &quot;Shipped (platform)&quot;</h2>
    <div class="box ok">
        <strong>Disarankan:</strong> Omnichannel → Settings → tab Fulfillment → pilih <strong>Shipped (platform)</strong>. Deduct stok mengikuti status shipped marketplace, <em>bukan</em> saat AWB dicetak di Aria. Tab <strong>Ready to ship</strong> tetap alur operasional internal saja.
    </div>
    <h3>Status eligible (ringkas)</h3>
    <ul>
        <li><strong>Shopee:</strong> SHIPPED, TO_CONFIRM_RECEIVE, COMPLETED</li>
        <li><strong>TikTok / Tokopedia:</strong> in-transit (PARTIALLY_SHIPPING, IN_TRANSIT, DELIVERED) + COMPLETED</li>
    </ul>
    <h3>Env penting (maintainer)</h3>
    <table>
        <thead><tr><th>Variabel</th><th>Nilai awal rollout</th></tr></thead>
        <tbody>
            <tr><td class="mono">OMNICHANNEL_POST_SELLS</td><td>Default <code>true</code> di config; set <code>false</code> hanya untuk menonaktifkan posting live</td></tr>
            <tr><td class="mono">OMNICHANNEL_POST_SELL_DRY_RUN</td><td><code>true</code> saat uji (tidak buat transaksi)</td></tr>
            <tr><td class="mono">post_sell_gate (Settings UI)</td><td><code>shipped</code> (disarankan; default config)</td></tr>
        </tbody>
    </table>
    <h3>Checklist fulfillment native</h3>
    <ol class="check">
        <li>Aktifkan dry-run; jalankan <span class="mono">omnichannel:post-shipped-orders</span> (manual atau cron percobaan).</li>
        <li>Bandingkan log dengan output cron Jubelio sell (jangan keduanya mengandalkan tanpa koordinasi).</li>
        <li>Di dashboard order: perhatikan kartu <strong>Post errors</strong> — tidak boleh penuh error “SKU tidak tertaut” untuk channel aktif.</li>
        <li>Pastikan tidak double SELL: satu invoice <span class="mono">SP-…</span> / <span class="mono">TT-…</span> per penjualan.</li>
        <li>Setelah yakin: <span class="mono">OMNICHANNEL_POST_SELLS=true</span>, aktifkan tugas cron <strong>Omnichannel post shipped marketplace sells</strong> di Cron Manager.</li>
        <li><strong>Pause</strong> <span class="mono">jubelio:order-jubelio-to-aria</span> per channel yang sudah ditrust ke native (hindari double post).</li>
    </ol>

    <h2>6. Native RETURN + verifikasi fisik</h2>
    <ul class="check">
        <li>Return hanya diposting setelah staff menekan <strong>Verify</strong> di <span class="mono">/omnichannel/returns</span> (barang sudah diterima gudang).</li>
        <li>Baris return juga wajib match link ID marketplace (sama seperti SELL).</li>
        <li>Cron return (<span class="mono">omnichannel:post-shipped-orders --returns</span>) default <strong>nonaktif</strong>; aktifkan setelah SELL native stabil.</li>
        <li>Setelah post sukses, cek invoice return (mis. <span class="mono">RT-SP-…</span>) di daftar transaksi.</li>
    </ul>

    <h2>7. Urutan rollout disarankan</h2>
    <ol>
        <li>Deploy + migrasi + permission.</li>
        <li>Rapikan link SKU (hub, auto-link, failures).</li>
        <li>Dry-run native SELL dengan gate shipped + link lengkap.</li>
        <li>Aktifkan native SELL; pause Jubelio sell per channel.</li>
        <li>Uji RETURN dengan verify fisik; aktifkan cron return jika perlu.</li>
        <li><strong>Belum sekarang:</strong> turunkan listing channel lain saat <em>on order</em> (fitur lintas-channel setelah cutover stabil).</li>
    </ol>

    <h2>8. Risiko yang sering terjadi</h2>
    <table>
        <thead><tr><th>Risiko</th><th>Gejala</th><th>Tindakan</th></tr></thead>
        <tbody>
            <tr>
                <td>SKU tidak tertaut</td>
                <td>Post errors / order eligible tidak pernah posted</td>
                <td>Perbaiki di Item links / failures</td>
            </tr>
            <tr>
                <td>Double post Jubelio + native</td>
                <td>Duplikat invoice atau stok double keluar</td>
                <td>Pause cron Jubelio; cek transaksi duplikat</td>
            </tr>
            <tr>
                <td>on_order tidak release</td>
                <td>Stok terkunci terus</td>
                <td>Pastikan SELL native sukses; koreksi transaksi jika salah post</td>
            </tr>
            <tr>
                <td>Gate salah (AWB vs shipped)</td>
                <td>Deduct terlalu cepat/lambat vs marketplace</td>
                <td>Sesuaikan Settings fulfillment; ikuti disarankan shipped</td>
            </tr>
        </tbody>
    </table>

    <p class="meta" style="margin-top:14px;">Dokumen teknis maintainer (inggris): <span class="mono">doc/omnichannel-native-sell-post.md</span>, <span class="mono">doc/omnichannel.md</span>. Unduh ulang PDF ini dari <strong>Omnichannel → Settings → Fulfillment</strong> atau tombol di halaman Item links.</p>
</body>
</html>