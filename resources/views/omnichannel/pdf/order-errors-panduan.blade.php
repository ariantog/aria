<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Panduan Ops — Error Native Post (SKU &amp; Stok)</title>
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
        h2 { font-size: 14px; margin: 18px 0 8px; padding-bottom: 3px; border-bottom: 1px solid #cbd5e1; color: #1e40af; }
        h3 { font-size: 12px; margin: 12px 0 6px; color: #334155; }
        p { margin: 0 0 8px; }
        ul, ol { margin: 0 0 10px 18px; padding: 0; }
        li { margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; margin: 8px 0 12px; font-size: 10px; }
        th, td { border: 1px solid #cbd5e1; padding: 5px 7px; text-align: left; vertical-align: top; }
        th { background: #f1f5f9; font-weight: bold; }
        .meta { font-size: 10px; color: #64748b; margin-bottom: 14px; }
        .box { background: #f8fafc; border: 1px solid #e2e8f0; padding: 8px 10px; margin: 8px 0; border-radius: 2px; }
        .warn { background: #fffbeb; border-color: #fde68a; }
        code, .mono { font-family: DejaVu Sans Mono, monospace; font-size: 10px; }
        .page-break { page-break-before: always; }
    </style>
</head>
<body>
    <h1>Panduan Operasional — Mengatasi Error Native Post Omnichannel</h1>
    <p class="meta">Aria Omnichannel · Dicetak {{ $generatedAt }} ({{ config('app.timezone', 'Asia/Jakarta') }})</p>
    <p>Dokumen ini fokus pada dua kasus paling sering memblokir <strong>native post</strong> (transaksi SELL otomatis atau <strong>Buat Transaksi Manual</strong>) dari drawer order: <strong>SKU belum tertaut</strong> dan <strong>stok fisik tidak cukup</strong>. Untuk arti kolom panel Stock &amp; post dan daftar lengkap tombol, lihat panduan terpisah <em>Stock &amp; post (PDF)</em>.</p>

    <h2>1. Lokasi &amp; izin</h2>
    <ul>
        <li><strong>Menu:</strong> Omnichannel → <strong>Current orders</strong> → klik baris order → drawer kanan.</li>
        <li><strong>Panel:</strong> blok <strong>Stock &amp; post</strong> (muncul untuk order shipped + gudang terpetakan + native post relevan).</li>
        <li><strong>Izin:</strong> <span class="mono">omnichannel-orders</span> atau <span class="mono">omnichannel-view</span> (sama seperti unduhan panduan PDF lain di halaman Orders).</li>
        <li><strong>Penautan SKU:</strong> tambahan <span class="mono">shopee-stock-sync</span> / <span class="mono">tiktok-shop-item-link</span> untuk mengedit hub dan tab item (lihat panduan Item links).</li>
    </ul>

    <h2>2. Cara membaca error di drawer</h2>
  <p>Evaluator native post (<span class="mono">OmnichannelPostSellBlockEvaluator</span>) dan matcher SKU menulis alasan human-readable di:</p>
    <ul>
        <li><strong>Banner kuning « Native post diblokir »</strong> — alasan tingkat order (seluruh invoice).</li>
        <li><strong>Teks merah di kolom SKU Aria</strong> — <span class="mono">match_error</span> per baris (penautan atau detail baris).</li>
        <li><strong>Teks amber « Fisik &lt; qty order »</strong> — kolom <strong>Fisik</strong> &lt; <strong>Butuh</strong>; native post memakai <span class="mono">warehouse_item.quantity</span> saja, bukan sellable listing atau on_order.</li>
    </ul>
    <div class="box warn">
        <strong>Penting:</strong> Menyesuaikan <strong>on_order</strong> di panel tidak menambah stok fisik. Jika banner « Stok tidak cukup » atau baris « Fisik &lt; qty order », perbaiki fisik (beli, pindah) atau batalkan order di marketplace — bukan hanya on_order.
    </div>

    <h2>3. Kasus 1 — Item / SKU belum tertaut</h2>

    <h3>3.1 Gejala &amp; pesan sistem</h3>
    <table>
        <thead>
            <tr><th>Contoh pesan (ID / EN campuran di UI)</th><th>Arti</th></tr>
        </thead>
        <tbody>
            <tr>
                <td><span class="mono">SKU belum terhubung Shopee: model_id … (item_id …).</span></td>
                <td>Tidak ada SKU Aria dengan pasangan <span class="mono">shopee_item_id</span> + <span class="mono">shopee_model_id</span> yang cocok dengan baris order.</td>
            </tr>
            <tr>
                <td><span class="mono">Item tidak ditemukan untuk tiktok_shop_sku_id … (belum terhubung).</span></td>
                <td>Kolom <span class="mono">tiktok_shop_sku_id</span> pada item kosong atau tidak cocok.</td>
            </tr>
            <tr>
                <td><span class="mono">Baris item tidak ditemukan (shadow/reservasi)…</span></td>
                <td>Belum ada baris qty/SKU untuk di-match — bukan murni link, tetapi sering tampil bersamaan; perkaya line dulu.</td>
            </tr>
        </tbody>
    </table>

    <h3>3.2 Alur perbaikan (step-by-step)</h3>
    <ol>
        <li><strong>Buka drawer</strong> order bermasalah → panel Stock &amp; post.</li>
        <li>Catat <strong>Line MP</strong> (item_id/model_id Shopee atau seller SKU TikTok) dan teks <strong>match_error</strong>.</li>
        <li>Klik tombol biru <strong>Hubungkan di Item links</strong> (order-level atau per baris). URL membawa filter <span class="mono">warehouse_id</span>, <span class="mono">channel</span>, dan carian SKU (<span class="mono">q</span>) — sama seperti <span class="mono">OmnichannelOrderPostFixActions</span>.</li>
        <li>Di <strong>Omnichannel → Item links</strong>:
            <ul>
                <li>Filter gudang sesuai gudang order (kolom Platform WH / Aria gudang di list orders).</li>
                <li>Cari SKU yang benar atau baris « unlinked ».</li>
                <li>Tautkan ID marketplace ke SKU Aria (manual atau auto-link batch — lihat panduan Item links PDF).</li>
            </ul>
        </li>
        <li>Alternatif shortcut: <strong>Edit SKU (Shopee ids)</strong> / <strong>Edit SKU (TikTok ids)</strong> di baris tabel → tab <strong>Shopee</strong> atau <strong>TikTok Shop</strong> pada form edit item → isi ID dan simpan.</li>
        <li>Shopee khusus — jika baris kosong: tombol <strong>Detail / refresh line</strong> → halaman order detail → <strong>Ambil data terbaru</strong> agar baris post terisi.</li>
        <li><strong>Tutup drawer</strong> lalu buka lagi order untuk refresh diagnose; pastikan banner kuning hilang dan <strong>Buat Transaksi Manual</strong> aktif (jika ops mempost manual).</li>
    </ol>

    <h3>3.3 Tombol perbaikan (referensi label UI)</h3>
    <table>
        <thead>
            <tr><th>Tombol</th><th>Fungsi</th></tr>
        </thead>
        <tbody>
            <tr><td><strong>Hubungkan di Item links</strong></td><td>Menuju hub penautan dengan filter order.</td></tr>
            <tr><td><strong>Edit SKU (Shopee ids)</strong></td><td>Edit item — tab Shopee, isi item_id + model_id.</td></tr>
            <tr><td><strong>Edit SKU (TikTok ids)</strong></td><td>Edit item — tab TikTok Shop, isi product/sku id.</td></tr>
            <tr><td><strong>Detail / refresh line</strong></td><td>Shopee: buka order detail, Ambil data terbaru, muat line dari API untuk posting.</td></tr>
            <tr><td><strong>Prefetch baris post (CLI)</strong></td><td>Maintainer: batch enrich; halaman Settings + <span class="mono">omnichannel:prefetch-post-sell-lines</span>.</td></tr>
        </tbody>
    </table>

    <h2>4. Kasus 2 — Stok fisik tidak cukup</h2>

    <h3>4.1 Gejala &amp; pesan sistem</h3>
    <table>
        <thead>
            <tr><th>Contoh pesan</th><th>Arti</th></tr>
        </thead>
        <tbody>
            <tr>
                <td><span class="mono">Stok tidak cukup: KODE-SKU (avail: 0, need: 1)</span></td>
                <td>Di gudang order, <span class="mono">warehouse_item.quantity</span> untuk SKU tersebut kurang dari qty order.</td>
            </tr>
            <tr>
                <td><span class="mono">Fisik &lt; qty order — native post akan ditolak.</span></td>
                <td>Peringatan per baris di tabel drawer; kolom <strong>Fisik</strong> vs <strong>Butuh</strong>.</td>
            </tr>
        </tbody>
    </table>
    <p>Native post <strong>tidak</strong> memakai sellable listing (†) atau mengurangkan on_order saat gate — hanya fisik.</p>

    <h3>4.2 Membaca tabel Stock &amp; post</h3>
    <ul>
        <li><strong>Fisik</strong> = stok di gudang order (bukan total semua gudang).</li>
        <li><strong>Butuh</strong> = qty yang harus terpenuhi untuk baris ini.</li>
        <li>Jika <strong>Fisik ≥ Butuh</strong> untuk semua baris terhubung, gate stok terpenuhi (blokir lain mungkin masih ada).</li>
    </ul>

    <h3>4.3 Alur perbaikan (step-by-step)</h3>
    <ol>
        <li>Klik <strong>Cek stok gudang</strong> (banner atau per baris) → halaman Cek stok Jubelio/Aria untuk SKU bermasalah — konfirmasi fisik per gudang.</li>
        <li><strong>Tambah stok fisik</strong> (pilih yang sesuai operasi):
            <ul>
                <li><strong>Buat transaksi stok (beli)</strong> — pembelian masuk ke gudang order.</li>
                <li><strong>Buat transaksi stok (pindah)</strong> — MOVE dari gudang lain ke gudang online order (lihat §5 untuk alur FLEXI staging).</li>
            </ul>
        </li>
        <li>Jika stok di gudang lain dimaksudkan untuk order tetapi belum dipindahkan — jangan post dulu; selesaikan MOVE lalu refresh drawer.</li>
        <li><strong>Reconcile / duplikat:</strong> jika pesan « Transaction sudah ada » — gunakan <strong>Buka transaksi / reconcile</strong> (filter invoice SELL), jangan post ulang.</li>
        <li>Jika barang benar-benar tidak ada: batalkan atau ubah order di <strong>Shopee Seller Centre / TikTok Seller Center</strong> (Aria tidak menyediakan tombol batalkan order di drawer). Setelah status cancel, order keluar dari bucket post.</li>
        <li>Refresh drawer → cron native post atau <strong>Buat Transaksi Manual</strong> setelah gate lolos.</li>
    </ol>

    <h3>4.4 Tombol perbaikan stok (referensi label UI)</h3>
    <table>
        <thead>
            <tr><th>Tombol</th><th>Fungsi</th></tr>
        </thead>
        <tbody>
            <tr><td><strong>Cek stok gudang</strong></td><td>Inspeksi fisik SKU di gudang (route Cek stok).</td></tr>
            <tr><td><strong>Buat transaksi stok (beli)</strong></td><td>Form transaksi buy baru.</td></tr>
            <tr><td><strong>Buat transaksi stok (pindah)</strong></td><td>Form transaksi move antar gudang.</td></tr>
            <tr><td><strong>Buka transaksi / reconcile</strong></td><td>Jika SELL sudah ada untuk invoice yang sama.</td></tr>
        </tbody>
    </table>
    <p>Di bawah baris dengan kekurangan fisik, teks panel juga menaut <strong>Cek stok</strong> dan <strong>transaksi sell</strong> untuk konteks — sell <strong>tidak</strong> menambah fisik; gunakan beli/pindah untuk shortage.</p>

    <h2>5. Lampiran — Shopee FLEXI (Malaysia / export)</h2>
    <p>Toko FLEXI mengikuti alur omnichannel Shopee umumnya <strong>kecuali</strong>: tidak ada antrean Jubelio untuk posting, gudang staging khusus, dan nominal order bisa <strong>MYR</strong> (bukan IDR). UI utama maintainer: <span class="mono">/shopee-flexi/orders</span> (menu FLEXI).</p>

    <h3>5.1 Peta gudang &amp; staging</h3>
    <ul>
        <li><strong>Gudang pickup / online Indonesia:</strong> dipetakan lewat <strong>marketplace_warehouse_syncs</strong> (fallback <span class="mono">shopee_syncs</span>) — <span class="mono">ShopeeSyncWarehouseResolver</span> memilih gudang Aria dari <span class="mono">product_location_id</span> / pickup atau satu-shop fallback.</li>
        <li><strong>Gudang staging FLEXI:</strong> ID gudang fisik tujuan MOVE — disimpan di <strong>Omnichannel → Settings → Warehouse</strong> (<span class="mono">flexi_staging_warehouse_id</span> di <span class="mono">omnichannel_settings</span>). Validasi: <span class="mono">ShopeeFlexiStagingWarehouse</span>.</li>
        <li><strong>Mapping shop FLEXI:</strong> prefix invoice + flags di <span class="mono">/shopee-flexi</span> (<span class="mono">shopee_flexi_shops</span>).</li>
    </ul>

    <h3>5.2 Memindahkan stok ke gudang FLEXI (MOVE)</h3>
    <ol>
        <li>Di halaman <strong>FLEXI Export Orders</strong>, cari order (ordersn / invoice prefix) dan <strong>Muat detail dari Shopee API</strong>.</li>
        <li>Setelah baris item dan gudang pickup terbaca, klik <strong>Pindah ke gudang FLEXI</strong> — membuat draft transaksi <strong>MOVE</strong> dari gudang pickup ke gudang staging FLEXI (<span class="mono">POST …/move-to-staging</span> → <span class="mono">PrepareMoveTransactionDraft</span>).</li>
        <li>Lengkapi dan posting transaksi MOVE di Aria (sama seperti move biasa). Stok fisik berpindah ke gudang staging; ini <strong>bukan</strong> native post omnichannel drawer.</li>
        <li>Untuk shortage di gudang Indonesia sebelum export: operator bisa pakai tombol <strong>Buat transaksi stok (pindah)</strong> di drawer Indonesia, atau alur FLEXI di atas bila order sudah masuk alur export.</li>
    </ol>

    <h3>5.3 Mata uang MYR &amp; nominal transaksi SELL</h3>
    <ul>
        <li>Detail order menampilkan <strong>Mata uang Shopee</strong> (mis. MYR) dan total asli marketplace.</li>
        <li><strong>Buat Transaksi Manual</strong> di halaman FLEXI hanya aktif setelah detail dimuat dan gate internal terpenuhi (termasuk status <span class="mono">COMPLETED</span> + data escrow jika dipersyaratkan — lihat pesan blokir <span class="mono">manual_sell_block</span> di UI).</li>
        <li>Prefill harga SELL memakai <span class="mono">ShopeeFlexiOrderAmountResolver</span>:
            <ul>
                <li><strong>escrow_fx</strong> — penghasilan dikonversi ke IDR dari escrow Shopee (setelah pembayaran diterima di escrow API).</li>
                <li><strong>escrow_idr</strong> — nominal IDR langsung dari escrow.</li>
                <li><strong>catalog_fallback</strong> — harga katalog Aria jika escrow/kurs tidak tersedia (banner peringatan di UI).</li>
            </ul>
        </li>
        <li>Poll opsional <span class="mono">shopee:poll-orders</span> untuk shop dengan <span class="mono">direct_order_ingest</span> mengisi shadow/omnichannel events; <strong>posting SELL FLEXI tidak otomatis</strong> dari cron native post Indonesia — maintainer mempost dari halaman FLEXI setelah MOVE staging.</li>
        <li>Jubelio <strong>tidak</strong> mengirim payload order export — jangan menunggu antrean Jubelio untuk shop FLEXI.</li>
    </ul>

    <h2>6. Panduan terkait &amp; unduh ulang</h2>
    <table>
        <thead>
            <tr><th>Dokumen</th><th>URL (login)</th></tr>
        </thead>
        <tbody>
            <tr><td>Error native post (dokumen ini)</td><td class="mono">/omnichannel/orders/panduan-errors.pdf</td></tr>
            <tr><td>Panel Stock &amp; post (tombol lengkap)</td><td class="mono">/omnichannel/orders/panduan-stock-post.pdf</td></tr>
            <tr><td>Item links</td><td class="mono">/omnichannel/item-links/panduan.pdf</td></tr>
            <tr><td>FLEXI orders (web)</td><td class="mono">/shopee-flexi/orders</td></tr>
        </tbody>
    </table>
    <p>Tautan unduh juga ada di halaman <strong>Current orders</strong> dan di header panel <strong>Stock &amp; post</strong> pada drawer order.</p>
</body>
</html>