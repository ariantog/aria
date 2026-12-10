<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Panduan Ops — Omnichannel Tools (On order reconcile)</title>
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
    <h1>Panduan Operasional — Omnichannel → Tools (On order reconcile)</h1>
    <p class="meta">Aria Omnichannel · Dicetak {{ $generatedAt }} ({{ config('app.timezone', 'Asia/Jakarta') }}) · Audience: maintainer / lead gudang omnichannel</p>
    <p>Halaman <strong>Tools</strong> (<span class="mono">/omnichannel/tools</span>) adalah UI pemeliharaan sementara untuk menyelaraskan <span class="mono">warehouse_item.on_order</span> dengan buku reservasi <span class="mono">marketplace_on_order_reservations</span>. Setara CLI: <span class="mono">php artisan omnichannel:reconcile-on-order</span>.</p>

    <h2>1. Untuk apa halaman ini?</h2>
    <table>
        <thead><tr><th>Aksi</th><th>Ringkasan</th></tr></thead>
        <tbody>
            <tr><td><strong>Preview drift</strong></td><td>SKU/gudang yang kolom on_order ≠ Σ reservasi aktif (baca saja).</td></tr>
            <tr><td><strong>Backfill reservasi</strong></td><td>Buat baris ledger hilang dari order marketplace terbuka (line sudah tersimpan).</td></tr>
            <tr><td><strong>Apply reconcile</strong></td><td>Tulis on_order menuju target ledger (Force untuk penurunan).</td></tr>
        </tbody>
    </table>
    <div class="box warn">
        <strong>Tidak dilakukan Tools:</strong> tidak mengubah stok fisik (<span class="mono">quantity</span> / <span class="mono">items.qty</span>); tidak rebuild on_order dari riwayat transaksi; tidak menggantikan native post SELL; tidak otomatis memperbaiki listing marketplace. Jika ledger kosong untuk banyak order terbuka → <strong>Backfill dulu</strong>, baru Apply.
    </div>

    <h2>2. Siapa yang boleh akses?</h2>
    <ul>
        <li>Permission <span class="mono">omnichannel-tools</span> atau superadmin (user id 1).</li>
        <li>Menu: Omnichannel → Tools.</li>
        <li>Prasyarat DB: kolom <span class="mono">warehouse_item.on_order</span> dan tabel <span class="mono">marketplace_on_order_reservations</span> harus ada (migrasi omnichannel).</li>
        <li>Backfill: <span class="mono">MARKETPLACE_ON_ORDER_ENABLED=true</span> dan tabel marketplace aktif.</li>
    </ul>

    <h2>3. Konsep stok</h2>
    <table>
        <thead><tr><th>Istilah</th><th>Di Aria</th><th>Setara kasar Jubelio</th></tr></thead>
        <tbody>
            <tr><td>Stok fisik</td><td><span class="mono">warehouse_item.quantity</span>; <span class="mono">items.qty</span> = Σ gudang fisik</td><td>on_hand</td></tr>
            <tr><td>Terpesan marketplace</td><td><span class="mono">on_order</span> + baris reservasi</td><td>on_order</td></tr>
            <tr><td>Sellable listing</td><td>Tidak disimpan; ≈ fisik − on_order − buffer</td><td>available</td></tr>
        </tbody>
    </table>
    <p><strong>Jangan</strong> bandingkan <span class="mono">items.qty</span> dengan available Jubelio — qty header adalah fisik, bukan sellable.</p>

    <h2>4. Bagian-bagian di layar</h2>
    <h3>4.1 Diagnostik</h3>
    <ul>
        <li>Baris ledger &amp; Σ qty aktif = <strong>target reconcile</strong>.</li>
        <li>Σ <span class="mono">warehouse_item.on_order</span> = nilai kolom hari ini.</li>
        <li>Order channel terbuka vs tanpa baris reservasi — jika ledger ≈ 0 tetapi banyak order tanpa reservasi → wajib <strong>Backfill</strong>.</li>
    </ul>
    <h3>4.2 Preview drift</h3>
    <p>Filter: <span class="mono">warehouse_id</span>, <span class="mono">item_id</span>, <span class="mono">limit</span> (1–500). Preview tidak menulis DB.</p>
    <table>
        <thead><tr><th>Kolom</th><th>Arti</th></tr></thead>
        <tbody>
            <tr><td>Current</td><td>on_order kolom sekarang</td></tr>
            <tr><td>Target</td><td>Σ reservasi aktif (gudang, SKU)</td></tr>
            <tr><td>Δ</td><td>Target − Current</td></tr>
            <tr><td>Force?</td><td>ya = penurunan; butuh Force saat apply</td></tr>
            <tr><td>Stale excl.</td><td>Reservasi order sudah posted (diabaikan dari target)</td></tr>
            <tr><td>Cancel excl.</td><td>Reservasi order dibatalkan</td></tr>
        </tbody>
    </table>
    <h3>4.3 Backfill reservasi</h3>
    <ul>
        <li>Default dry-run; eksekusi: centang + ketik <strong>BACKFILL</strong>.</li>
        <li><strong>Fetch order lines (API live):</strong> hanya saat eksekusi — untuk order tanpa line tersimpan.</li>
        <li>Idempoten; jalur sama dengan webhook.</li>
    </ul>
    <h3>4.4 Apply reconcile</h3>
    <ul>
        <li>Dry-run tanpa centang Eksekusi.</li>
        <li>Eksekusi: centang + <strong>APPLY</strong>.</li>
        <li>Penurunan: centang Force + ketik <strong>FORCE</strong>.</li>
        <li>Tanpa Force, reconcile hanya <strong>menaikkan</strong> on_order.</li>
    </ul>

    <div class="page-break"></div>

    <h2>5. Alur kerja yang disarankan</h2>
    <ol>
        <li>Preview dengan <span class="mono">warehouse_id</span> gudang bermasalah.</li>
        <li>Baca diagnostik — banyak order tanpa reservasi?</li>
        <li>Jika ya: Backfill dry-run → eksekusi BACKFILL.</li>
        <li>Preview drift lagi.</li>
        <li>Preview apply → eksekusi APPLY jika Δ masuk akal.</li>
        <li>Jika banyak Force?: evaluasi → APPLY + FORCE.</li>
        <li>Verifikasi di Item → gudang atau Stock &amp; post per order.</li>
        <li>Listing masih rendah? Cek sellable (fisik − on_order − buffer).</li>
    </ol>

    <h2>6. Studi kasus (ringkas)</h2>
    <h3>A — Listing rendah, fisik banyak</h3>
    <p>on_order tinggi menahan sellable. Pastikan order memang belum ship/post; jangan edit quantity fisik.</p>
    <h3>B — Sudah posted SELL, on_order masih ada</h3>
    <p>Lihat Stale excl.; hapus reservasi usang di panel order atau Tools bulk; Apply + Force jika perlu. Jangan post SELL ulang.</p>
    <h3>C — Ledger kosong, banyak order terbuka</h3>
    <p>Backfill dulu (fetch API hanya jika line hilang), lalu Apply reconcile.</p>
    <h3>D — Gudang pickup pindah</h3>
    <p>Ingest memindahkan reservasi ke gudang baru; jika drift: reconcile gudang lama (+ Force) dan baru.</p>
    <h3>E — Apply tanpa perubahan, Δ negatif</h3>
    <p>Butuh Force untuk penurunan on_order.</p>
    <h3>F — Satu SKU saja</h3>
    <p>Filter <span class="mono">warehouse_id</span> + <span class="mono">item_id</span>; lebih aman daripada reconcile global.</p>

    <h2>7. Hubungan dengan Stock &amp; post (per order)</h2>
    <p>Panel drawer order untuk satu order: fisik, on_order, reservasi line, sellable; maintainer bisa Reconcile SKU / hapus reservasi usang / buka Tools terprefill. Panduan panel terpisah: <span class="mono">/omnichannel/orders/panduan-stock-post.pdf</span>. Tools untuk perbaikan massal lintas order.</p>

    <h2>8. Perintah CLI setara</h2>
    <table>
        <thead><tr><th>UI</th><th>CLI</th></tr></thead>
        <tbody>
            <tr><td>Preview / apply</td><td class="mono">omnichannel:reconcile-on-order</td></tr>
            <tr><td>Backfill</td><td class="mono">omnichannel:reconcile-on-order --backfill-reservations</td></tr>
            <tr><td>Audit</td><td class="mono">omnichannel:audit-on-order-vs-jubelio</td></tr>
        </tbody>
    </table>

    <h2>9. Kesalahan yang harus dihindari</h2>
    <table>
        <thead><tr><th>Salah</th><th>Benar</th></tr></thead>
        <tbody>
            <tr><td>Apply tanpa backfill saat ledger kosong</td><td>Backfill dulu</td></tr>
            <tr><td>Force tanpa cek stale/posted</td><td>Bersihkan reservasi usang</td></tr>
            <tr><td>Edit on_order manual di DB</td><td>Gunakan Tools / reconcile</td></tr>
            <tr><td>Expect reconcile memperbaiki items.qty</td><td>Recalculate qty item jika perlu</td></tr>
            <tr><td>Fetch API massal tanpa perlu</td><td>Fetch hanya order tanpa line tersimpan</td></tr>
        </tbody>
    </table>

    <p class="meta" style="margin-top: 16px;"><strong>Unduh ulang:</strong> <span class="mono">/omnichannel/tools/panduan.pdf</span> (login + permission omnichannel-tools). Sumber Markdown: <span class="mono">doc/panduan-omnichannel-tools-id.md</span></p>
</body>
</html>