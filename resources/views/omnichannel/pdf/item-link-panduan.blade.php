<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Panduan Ops — Penautan Item Shopee &amp; TikTok</title>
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
    <h1>Panduan Operasional — Penautan Item Marketplace (Shopee &amp; TikTok)</h1>
    <p class="meta">Aria Omnichannel · Dicetak {{ $generatedAt }} ({{ config('app.timezone', 'Asia/Jakarta') }})</p>
    <p>Dokumen ini menjelaskan alur kerja penautan SKU Aria ke listing Shopee dan TikTok Shop melalui halaman <strong>Omnichannel → Item links</strong>, auto-link, bulk-link, serta penanganan kegagalan.</p>

    <h2>1. Izin akses (permissions)</h2>
    <table>
        <thead>
            <tr>
                <th>Permission</th>
                <th>Digunakan untuk</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="mono">omnichannel-view</td>
                <td>Membuka hub <strong>Item links</strong>, filter daftar unlinked, unduh CSV, unduh panduan PDF ini.</td>
            </tr>
            <tr>
                <td class="mono">shopee-stock-sync</td>
                <td>Panel Shopee auto-link di hub, jeda/lanjut cron, <strong>Run batch</strong>, bulk-link Shopee, reset percobaan Shopee, tautan manual dari item (tab Shopee).</td>
            </tr>
            <tr>
                <td class="mono">tiktok-shop-item-link</td>
                <td>Panel TikTok auto-link, bulk-link TikTok, reset percobaan TikTok, tautan manual (tab TikTok Shop). Alternatif: <span class="mono">tiktok-shop-view</span> untuk beberapa panel baca saja.</td>
            </tr>
        </tbody>
    </table>
    <p>Superadmin (user id 1) melewati semua pembatasan permission.</p>

    <h2>2. Prasyarat — pemetaan gudang (warehouse mapping)</h2>
    <p>Daftar unlinked hanya bermakna jika gudang Aria sudah dipetakan ke toko marketplace. Tanpa mapping, filter gudang kosong dan auto-link tidak tahu toko mana yang dipakai.</p>
    <ul>
        <li><strong>Shopee:</strong> atur di menu <strong>Shopee → Warehouse Map</strong> (<span class="mono">/shopee-sync</span>). Setiap baris memetakan <span class="mono">shop_id</span> Shopee ke satu <strong>gudang</strong> Aria. OAuth / token harus aktif agar panel auto-link menampilkan status siap (STOCK CHECKER).</li>
        <li><strong>TikTok Shop:</strong> atur di <strong>TikTok Shop → Shop mapping</strong> (<span class="mono">/tiktok-shop/sync</span>). Setiap toko memetakan <span class="mono">shop_ref</span> / cipher ke gudang. Partner API harus siap agar pencarian produk auto-link berjalan.</li>
        <li><strong>Ringkasan lintas channel:</strong> opsional di <strong>Marketplace warehouse matrix</strong> untuk melihat mapping sekaligus.</li>
    </ul>
    <div class="box warn">
        <strong>Periksa dulu:</strong> jika halaman Item links menampilkan “belum ada gudang dengan mapping Shopee / TikTok”, selesaikan pemetaan gudang sebelum menautkan SKU.
    </div>

    <h2>3. Hub Omnichannel → Item links</h2>
    <p><strong>Menu:</strong> Omnichannel → Item links (<span class="mono">/omnichannel/item-links</span>)</p>
    <p>Halaman ini adalah pusat operasi untuk SKU yang <em>belum</em> punya ID marketplace lengkap di gudang terpilih:</p>
    <ul>
        <li><strong>shopee_item_id</strong> / <strong>shopee_model_id</strong> (Shopee)</li>
        <li><strong>tiktok_shop_product_id</strong> / <strong>tiktok_shop_sku_id</strong> (TikTok)</li>
    </ul>

    <h3>3.1 Filter daftar unlinked</h3>
    <table>
        <thead>
            <tr><th>Filter</th><th>Fungsi</th></tr>
        </thead>
        <tbody>
            <tr><td><strong>Gudang</strong></td><td>Hanya SKU dengan stok di gudang yang dipilih (qty dari <span class="mono">warehouse_item</span>).</td></tr>
            <tr><td><strong>Channel</strong></td><td>Shopee + TikTok, Shopee saja, atau TikTok saja.</td></tr>
            <tr><td><strong>Cari SKU</strong></td><td>Kode atau nama item.</td></tr>
            <tr><td><strong>Stok &gt; 0 saja</strong></td><td>Default aktif — fokus pada SKU yang benar-benar ada di gudang. Nonaktifkan untuk audit katalog penuh.</td></tr>
        </tbody>
    </table>
    <p>Kolom <strong>Belum terisi</strong> menandai field marketplace yang masih kosong. Kolom aksi: buka detail item, <strong>Shopee link</strong>, atau <strong>TikTok link</strong> (sesuai permission dan channel).</p>
    <p>Tombol <strong>CSV</strong> mengekspor baris sesuai filter (kode, qty, field yang hilang, flag unlinked per channel).</p>

    <h2>4. Shopee auto-link (panel di hub)</h2>
    <p>Terlihat jika user punya <span class="mono">shopee-stock-sync</span>. Cron berjalan per jam, maksimal <strong>50 SKU per tick</strong> (sama dengan halaman penuh <span class="mono">/shopee/auto-link</span>).</p>
    <ol>
        <li>Pastikan status <strong>Running</strong> (bukan Paused). Jeda dengan <strong>Pause cron</strong> jika perlu hentikan sementara.</li>
        <li>Perhatikan <strong>API budget left</strong> — batas panggilan API per jam; batch manual juga memakai kuota ini.</li>
        <li>Untuk eksekusi langsung: isi batch (1–50) lalu klik <strong>Run batch</strong>.</li>
        <li>Pintasan: <strong>Unlinked Shopee rows</strong> menerapkan filter channel Shopee; <strong>View failures</strong> membuka halaman kegagalan.</li>
    </ol>
    <p>Auto-link mencocokkan SKU Aria ke varian Shopee berdasarkan aturan internal (kode/nama); hasil sukses mengisi <span class="mono">shopee_item_id</span> dan <span class="mono">shopee_model_id</span>.</p>

    <h2>5. TikTok auto-link (panel di hub)</h2>
    <p>Terlihat dengan <span class="mono">tiktok-shop-item-link</span> atau <span class="mono">tiktok-shop-view</span>. Mekanisme sama: cron hourly, 50 SKU/tick, panel di <span class="mono">/tiktok-shop/auto-link</span>.</p>
    <ol>
        <li>Pastikan <strong>Partner API</strong> siap (authorize di shop mapping jika ada peringatan).</li>
        <li><strong>Pause</strong> / <strong>Resume cron</strong> sesuai kebutuhan operasional.</li>
        <li><strong>Run batch</strong> untuk memproses antrean manual (1–50).</li>
        <li>Gunakan pintasan unlinked / failures untuk filter TikTok.</li>
    </ol>

    <div class="page-break"></div>

    <h2>6. Bulk-link (tautan massal)</h2>
    <p>Untuk menautkan banyak SKU sekaligus dari file atau pratinjau batch:</p>
    <ul>
        <li><strong>Shopee bulk-link</strong> — dari tombol di hub atau <span class="mono">/shopee/bulk-link</span> (<span class="mono">shopee-stock-sync</span>).</li>
        <li><strong>TikTok bulk-link</strong> — <span class="mono">/tiktok-shop/bulk-link</span> (<span class="mono">tiktok-shop-item-link</span>).</li>
    </ul>
    <p>Alur umum: unggah atau tempel data → <strong>Preview</strong> → konfirmasi <strong>Apply</strong>. Simpan file error CSV jika ada baris gagal.</p>

    <h2>7. Halaman kegagalan auto-link</h2>
    <p><strong>Menu:</strong> tombol <strong>View auto-link failures</strong> atau langsung <span class="mono">/omnichannel/item-link-failures</span></p>
    <p>Menampilkan SKU yang sudah mencapai <strong>{{ $maxAttempts }}+ percobaan</strong> auto-link gagal (Shopee atau TikTok, sesuai filter channel). Filter gudang, channel, pencarian, dan opsi stok mengikuti pola hub.</p>
    <h3>7.1 Reset attempts</h3>
    <p>Tombol <strong>Reset attempts</strong> mengosongkan hitungan gagal agar SKU masuk antrean auto-link lagi. Gunakan setelah Anda memperbaiki penyebab (misalnya SKU marketplace salah, nama beda, atau listing belum ada).</p>
    <h3>7.2 Manual link</h3>
    <p>Tombol <strong>Manual link</strong> membuka halaman item di tab marketplace yang sesuai untuk memilih varian secara manual.</p>

    <h2>8. Penautan manual dari halaman item</h2>
    <p>Dari baris tabel Item links, klik <strong>Item</strong> atau tautan channel:</p>
    <ul>
        <li><strong>Tab Shopee</strong> pada item (<span class="mono">/items/{id}/shopee</span>) — cari listing, pilih model/varian, simpan link. Butuh <span class="mono">shopee-stock-sync</span> dan izin edit item bila disyaratkan.</li>
        <li><strong>Tab TikTok Shop</strong> (<span class="mono">/items/{id}/tiktok-shop</span>) — cari produk via API, pilih SKU, simpan. Butuh <span class="mono">tiktok-shop-item-link</span>.</li>
    </ul>
    <p>Manual link adalah jalan utama untuk SKU ambigu (lebih dari satu kandidat di marketplace) atau setelah reset attempts.</p>

    <h2>9. Alur kerja disarankan (checklist harian)</h2>
    <ol>
        <li>Verifikasi mapping gudang Shopee/TikTok untuk gudang yang diproses hari ini.</li>
        <li>Buka <strong>Item links</strong>, pilih gudang, pastikan filter <strong>Stok &gt; 0</strong> sesuai kebutuhan.</li>
        <li>Periksa panel auto-link: status Running, API budget cukup.</li>
        <li>Jalankan <strong>Run batch</strong> jika antrean eligible tinggi dan kuota API tersedia.</li>
        <li>Tinjau <strong>View auto-link failures</strong>; reset atau manual link untuk SKU bermasalah.</li>
        <li>Gunakan <strong>bulk-link</strong> untuk impor batch besar (misalnya katalog baru).</li>
        <li>Ekspor CSV untuk arsip atau koordinasi dengan tim katalog.</li>
    </ol>

    <h2>10. Ringkasan rute penting</h2>
    <table>
        <thead>
            <tr><th>Halaman</th><th>Path</th></tr>
        </thead>
        <tbody>
            <tr><td>Item links hub</td><td class="mono">/omnichannel/item-links</td></tr>
            <tr><td>Auto-link failures</td><td class="mono">/omnichannel/item-link-failures</td></tr>
            <tr><td>Panduan PDF (ini)</td><td class="mono">/omnichannel/item-links/panduan.pdf</td></tr>
            <tr><td>Shopee auto-link penuh</td><td class="mono">/shopee/auto-link</td></tr>
            <tr><td>Shopee bulk-link</td><td class="mono">/shopee/bulk-link</td></tr>
            <tr><td>Shopee warehouse map</td><td class="mono">/shopee-sync</td></tr>
            <tr><td>TikTok auto-link penuh</td><td class="mono">/tiktok-shop/auto-link</td></tr>
            <tr><td>TikTok bulk-link</td><td class="mono">/tiktok-shop/bulk-link</td></tr>
            <tr><td>TikTok shop mapping</td><td class="mono">/tiktok-shop/sync</td></tr>
        </tbody>
    </table>

    <p class="meta" style="margin-top: 20px;">© Panduan internal Aria — penautan item marketplace. Revisi mengikuti rilis Omnichannel item links (#1209, #1213, #1214).</p>
</body>
</html>