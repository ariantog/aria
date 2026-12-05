<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Panduan Ops — Panel Stock &amp; Post (Drawer Order)</title>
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
    <h1>Panduan Operasional — Panel Stock &amp; Post (Drawer Order Omnichannel)</h1>
    <p class="meta">Aria Omnichannel · Dicetak {{ $generatedAt }} ({{ config('app.timezone', 'Asia/Jakarta') }})</p>
    <p>Dokumen ini menjelaskan tombol dan kolom di bagian <strong>Stock &amp; post</strong> pada drawer detail order (<strong>Omnichannel → Current orders</strong>, klik baris order). Dipakai sebelum <strong>native post</strong> (transaksi SELL otomatis atau manual).</p>

    <h2>1. Lokasi &amp; izin</h2>
    <ul>
        <li><strong>Menu:</strong> Omnichannel → Current orders → klik order → panel drawer kanan.</li>
        <li><strong>Bagian:</strong> blok <strong>Stock &amp; post</strong> (di atas Native sell / invoice).</li>
        <li><strong>Izin umum:</strong> akses halaman order omnichannel (permission order inbox / maintainer sesuai role Anda).</li>
        <li><strong>Form Sesuaikan on_order:</strong> hanya role maintainer yang diizinkan (bukan semua operator).</li>
    </ul>

    <h2>2. Arti kolom tabel stok</h2>
    <table>
        <thead>
            <tr>
                <th>Kolom</th>
                <th>Arti</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><strong>Line MP</strong></td>
                <td>Identitas baris dari marketplace (contoh: pasangan item_id/model_id Shopee).</td>
            </tr>
            <tr>
                <td><strong>SKU Aria</strong></td>
                <td>SKU internal yang terhubung ke baris marketplace. Merah = error penautan atau stok.</td>
            </tr>
            <tr>
                <td><strong>Fisik</strong></td>
                <td>Stok fisik di gudang order (<span class="mono">warehouse_item.quantity</span>). <strong>Ini yang dipakai native post</strong>, bukan angka listing.</td>
            </tr>
            <tr>
                <td><strong>on_order</strong></td>
                <td>Qty yang sudah “dipesan” di warehouse_item (reservasi lintas marketplace setelah dibayar/dikirim, jika fitur aktif).</td>
            </tr>
            <tr>
                <td><strong>Reservasi order</strong></td>
                <td>Qty reservasi khusus untuk order ini (shadow/on_order order-level).</td>
            </tr>
            <tr>
                <td><strong>Sellable†</strong></td>
                <td>Perkiraan qty yang boleh ditampilkan di listing: fisik − on_order − buffer (lihat Settings).</td>
            </tr>
            <tr>
                <td><strong>Butuh</strong></td>
                <td>Qty yang order minta untuk baris ini.</td>
            </tr>
        </tbody>
    </table>
    <p class="box warn"><strong>Native post — cek stok fisik saja.</strong> Poster memanggil <span class="mono">OmnichannelShippedOrderPoster::validateWarehouseStock</span>: hanya <span class="mono">warehouse_item.quantity</span> di gudang order. <strong>Tidak</strong> memakai <span class="mono">on_order</span>, tidak memakai sellable listing, dan <strong>komitmen &quot;reserved elsewhere&quot; (on_order order lain) tidak mengurangi</strong> angka fisik yang dicek — keputusan produk; lihat juga <span class="mono">doc/omnichannel-native-sell-post.md</span>. Sellable tinggi + fisik 0 tetap diblokir.</p>

    <h2>3. Banner kuning « Native post diblokir »</h2>
    <p>Muncul jika sistem mendeteksi order <strong>seharusnya</strong> bisa dipost, tetapi poster menolak (stok, baris kosong, SKU, duplikat invoice, dll.). Teks setelah titik dua adalah alasan teknis.</p>
    <p>Di dalam banner bisa ada tombol perbaikan tingkat <strong>order</strong> (satu set untuk seluruh masalah). Contoh pesan dan maknanya:</p>
    <table>
        <thead>
            <tr>
                <th>Contoh pesan</th>
                <th>Arti singkat</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Baris item tidak ditemukan (shadow/reservasi)…</td>
                <td>Belum ada baris SKU/qty untuk order — perlu enrich shadow Shopee, webhook TikTok <span class="mono">item_list</span>, atau reservasi on_order.</td>
            </tr>
            <tr>
                <td>Stok tidak cukup: SKU (avail: 0, need: 1)</td>
                <td>Fisik di gudang kurang dari qty order untuk SKU tersebut.</td>
            </tr>
            <tr>
                <td>SKU belum terhubung Shopee / TikTok…</td>
                <td>Penautan marketplace belum lengkap di Item links.</td>
            </tr>
            <tr>
                <td>Transaction sudah ada</td>
                <td>Invoice SELL sudah ada di Aria — jangan post ulang, cek transaksi.</td>
            </tr>
        </tbody>
    </table>

    <h2>4. Tombol perbaikan (tingkat order — di banner)</h2>
    <p>Tombol yang muncul bergantung pada alasan blokir. Tidak semua order menampilkan semua tombol.</p>
    <table>
        <thead>
            <tr>
                <th>Tombol (label UI)</th>
                <th>Fungsi</th>
                <th>Kapan muncul</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><strong>Detail / refresh line</strong></td>
                <td>Membuka halaman order detail Shopee; gunakan Ambil data terbaru untuk memuat detail API agar baris post terisi.</td>
                <td>Blokir « baris tidak ditemukan », channel Shopee.</td>
            </tr>
            <tr>
                <td><strong>Prefetch baris post (CLI)</strong></td>
                <td>Menuju Settings omnichannel; petunjuk menjalankan <span class="mono">php artisan omnichannel:prefetch-post-sell-lines</span> di server (maintainer).</td>
                <td>Blokir « baris tidak ditemukan ».</td>
            </tr>
            <tr>
                <td><strong>Cek stok gudang</strong></td>
                <td>Halaman Cek stok Jubelio/Aria untuk SKU pertama yang bermasalah — lihat fisik per gudang.</td>
                <td>Blokir « stok tidak cukup » (tingkat order).</td>
            </tr>
            <tr>
                <td><strong>Buat transaksi stok (beli)</strong></td>
                <td>Form transaksi <strong>beli</strong> baru — tambah stok fisik lewat pembelian.</td>
                <td>Blokir stok tidak cukup.</td>
            </tr>
            <tr>
                <td><strong>Buat transaksi stok (pindah)</strong></td>
                <td>Form transaksi <strong>pindah</strong> antar gudang — pindahkan fisik ke gudang online.</td>
                <td>Blokir stok tidak cukup.</td>
            </tr>
            <tr>
                <td><strong>Hubungkan di Item links</strong></td>
                <td>Hub Item links dengan filter gudang/channel/SKU — tautkan ID marketplace ke SKU Aria.</td>
                <td>Blokir penautan SKU.</td>
            </tr>
            <tr>
                <td><strong>Buka transaksi / reconcile</strong></td>
                <td>Daftar transaksi SELL dengan invoice order — cek duplikat atau selisih.</td>
                <td>Invoice SELL sudah ada.</td>
            </tr>
            <tr>
                <td><strong>Antrean Jubelio</strong></td>
                <td>Daftar Jubelio dengan filter invoice — lacak jalur lama jika masih dipakai.</td>
                <td>Duplikat / antrean Jubelio.</td>
            </tr>
            <tr>
                <td><strong>Peta gudang / channel</strong></td>
                <td>Settings omnichannel — mapping gudang ↔ toko marketplace.</td>
                <td>Gudang/channel belum dipetakan.</td>
            </tr>
        </tbody>
    </table>

    <h2>5. Tombol per baris SKU (di tabel)</h2>
    <p>Untuk masalah <strong>stok</strong> atau <strong>penautan</strong> per SKU, tombol yang sama bisa muncul lagi di kolom SKU (lebih kecil). Fungsinya sama seperti di banner, tetapi sudah terkait baris tersebut (misalnya Cek stok untuk SKU yang fisiknya kurang).</p>
    <table>
        <thead>
            <tr>
                <th>Tombol</th>
                <th>Fungsi</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><strong>Hubungkan di Item links</strong></td>
                <td>Sama seperti di atas; filter mengarah ke SKU baris ini.</td>
            </tr>
            <tr>
                <td><strong>Edit SKU (Shopee ids)</strong> / <strong>Edit SKU (TikTok ids)</strong></td>
                <td>Buka halaman edit item untuk mengisi ID marketplace manual.</td>
            </tr>
            <tr>
                <td><strong>Cek stok gudang</strong></td>
                <td>Cek stok untuk item baris ini.</td>
            </tr>
            <tr>
                <td><strong>Buat transaksi stok (beli)</strong></td>
                <td>Shortcut beli stok (operator tetap pilih gudang/SKU di form).</td>
            </tr>
        </tbody>
    </table>
    <div class="box warn">
        <strong>Catatan:</strong> Jika banner kuning sudah menampilkan tombol stok, tombol di baris SKU adalah pintasan yang sama — pilih salah satu, tidak perlu klik keduanya.
    </div>

    <h2>6. Form « Sesuaikan on_order »</h2>
    <p>Muncul di bawah baris yang punya SKU terhubung, hanya untuk maintainer. Mengubah kolom <span class="mono">on_order</span> saja (bukan stok fisik).</p>
    <ul>
        <li><strong>Mode Target nilai:</strong> set on_order ke angka tetap.</li>
        <li><strong>Mode Delta (±):</strong> tambah/kurangi on_order.</li>
        <li><strong>Catatan:</strong> opsional untuk audit internal.</li>
        <li><strong>Sesuaikan on_order (tombol biru):</strong> kirim form setelah konfirmasi. Tidak mengganti kekurangan fisik — jika fisik &lt; butuh, native post tetap ditolak sampai stok fisik cukup (beli/pindah).</li>
    </ul>

    <h2>7. Tombol « Buat Transaksi Manual »</h2>
    <p>Di bagian bawah panel Stock &amp; post (garis pemisah).</p>
    <ul>
        <li><strong>Aktif (biru, bisa diklik):</strong> order memenuhi gate manual post <strong>dan</strong> diagnose internal « siap post ». Klik → konfirmasi → membuat transaksi SELL native untuk invoice order (sama seperti post manual di halaman penuh).</li>
        <li><strong>Nonaktif (abu, opacity):</strong> masih dalam window post manual tetapi ada blokir (stok, SKU, baris kosong, dll.). Arahkan kursor ke tombol untuk tooltip alasan; perbaiki dulu pakai tombol di atas, lalu <strong>tutup dan buka lagi drawer</strong> agar diagnose segar.</li>
        <li><strong>Tidak tampil:</strong> order di luar window shipped / channel tidak mendukung manual post.</li>
    </ul>

    <h2>8. Alur singkat operator</h2>
    <ol>
        <li>Buka drawer order → baca banner kuning jika ada.</li>
        <li>Pastikan tabel punya baris SKU dan <strong>Fisik ≥ Butuh</strong>.</li>
        <li>Jika SKU merah → Item links / Edit ids.</li>
        <li>Jika fisik kurang → Cek stok, lalu beli atau pindah stok.</li>
        <li>Setelah perbaikan → tutup drawer, buka lagi → jika <strong>Buat Transaksi Manual</strong> aktif, post; atau tunggu cron native post.</li>
    </ol>

    <h2>9. Unduh ulang panduan ini</h2>
    <p><strong>URL (login diperlukan):</strong> <span class="mono">/omnichannel/orders/panduan-stock-post.pdf</span></p>
    <p>Atau tautan <strong>Unduh panduan Stock &amp; post (PDF)</strong> di halaman Current orders.</p>
</body>
</html>