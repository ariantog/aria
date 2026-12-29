# Panduan Omnichannel → Tools (on order reconcile)

- **Unduh:** `GET /omnichannel/tools/panduan.pdf` (route `omnichannel.tools.panduan-pdf`)
- **Sumber Blade:** `resources/views/omnichannel/pdf/tools-panduan.blade.php`
- **UI:** tautan **Unduh panduan Tools (PDF)** di halaman Omnichannel → Tools.

Bahasa: Indonesia (ops). Izin: sama seperti halaman Tools (`Omnichannel::userCanTools`).

**Tanggal:** 2026-12-10  
**Halaman:** `Omnichannel → Tools` (`/omnichannel/tools`)  
**Audience:** Operator gudang (selisih + perbaiki); blok **Opsi lanjutan** hanya **superadmin**.

---

## 1. Untuk apa halaman ini?

Tools menampilkan **selisih on order** — bandingkan kolom gudang dengan total reservasi marketplace aktif, lalu **Perbaiki** per SKU atau beberapa baris sekaligus. Form backfill / APPLY / SYNC bulk ada di **Opsi lanjutan (maintainer)** untuk superadmin saja; selain itu pakai artisan di bawah.

Halaman ini **sama fungsinya** dengan perintah CLI:

```text
php artisan omnichannel:reconcile-on-order
```

…tetapi memanggil service langsung dari browser (tanpa shell).

### Yang **bisa** dilakukan Tools

| Aksi | Ringkasan |
|------|-----------|
| **Preview drift** | Lihat SKU/gudang yang `on_order` kolom ≠ Σ reservasi aktif (baca saja). |
| **Backfill reservasi** | Buat baris ledger hilang dari order marketplace **terbuka** (line sudah tersimpan di Aria). |
| **Apply reconcile** | Tulis `warehouse_item.on_order` menuju target dari ledger (dengan aturan force untuk penurunan). |

### Yang **tidak** dilakukan Tools (penting)

- **Tidak** mengubah stok fisik (`warehouse_item.quantity` / `items.qty`).
- **Tidak** membangun ulang on_order dari riwayat transaksi atau dari daftar order saja.
- **Tidak** menggantikan native post / transaksi SELL untuk mengurangi fisik.
- **Tidak** memperbaiki stok listing marketplace secara otomatis (listing pakai rumus sellable terpisah).

Jika ledger reservasi **kosong** untuk banyak order terbuka, **Apply reconcile tidak cukup** — jalankan **Backfill** dulu.

---

## 2. Siapa yang boleh akses?

- Permission: **`omnichannel-tools`**, atau user **superadmin** (id 1).
- Sidebar: **Omnichannel → Tools**.
- Jika halaman merah/403, minta admin menjalankan generator permission Omnichannel dan memberi role Anda `omnichannel-tools`.

### Prasyarat database

Halaman menampilkan peringatan kuning jika kolom `warehouse_item.on_order` atau tabel `marketplace_on_order_reservations` belum ada. Jalankan migrasi omnichannel yang relevan di production sebelum memakai Tools.

### Prasyarat backfill

Backfill membutuhkan **`MARKETPLACE_ON_ORDER_ENABLED=true`** (default di kode) dan tabel marketplace aktif. Jika backfill ditolak dengan pesan env, cek pengaturan sebelum eksekusi.

---

## 3. Konsep stok (supaya tidak salah bandingkan)

| Istilah | Di Aria | Setara kasar di Jubelio |
|--------|---------|-------------------------|
| Stok fisik | `warehouse_item.quantity` (per gudang); `items.qty` = jumlah fisik semua gudang fisik | **on_hand** |
| Terpesan marketplace | `warehouse_item.on_order` + baris `marketplace_on_order_reservations` | **on_order** |
| Sellable listing | **Tidak disimpan**; dihitung ≈ fisik − on_order − buffer (Omnichannel → Settings) | **available** (= on_hand − on_order) |

**Kesalahan umum:** membandingkan **`items.qty`** dengan **available** Jubelio. `items.qty` adalah **fisik**, bukan available. Untuk “berapa yang bisa dijual di marketplace”, lihat **on_order** dan hint sellable (panel Stock & post per order, atau listing push).

---

## 4. Bagian-bagian di layar

### 4.1 Diagnostik (kotak abu-abu)

Angka ringkas untuk scope **gudang fisik** (sama seperti daftar item):

- **Baris ledger** dan **Σ qty aktif** → ini **target reconcile**.
- **Σ `warehouse_item.on_order`** → nilai kolom hari ini.
- **Order channel terbuka** (eligible AWB, gudang terpetakan) vs **tanpa baris reservasi**.

Jika muncul peringatan amber: *ledger ≈ 0 tetapi banyak order terbuka tanpa reservasi* → langkah wajib: **Backfill** (lihat Kasus 2).

### 4.2 Preview drift

Filter opsional:

| Field | Arti |
|-------|------|
| `warehouse_id` | Batasi satu gudang Aria (ID addrbook tipe gudang). |
| `item_id` | Satu SKU saja. |
| `limit` | Maks baris drift (1–500). |

Tombol **Preview** hanya memuat ulang halaman dengan filter — **tidak menulis database**.

Tabel drift:

| Kolom | Arti |
|-------|------|
| **Current** | `on_order` di kolom warehouse_item sekarang. |
| **Target** | Σ reservasi aktif untuk (gudang, SKU). |
| **Δ** | Target − Current. |
| **Force?** | `ya` = penurunan on_order; butuh **Force** saat apply. |
| **Stale excl.** | Qty reservasi order yang **sudah posted** (diabaikan dari target). |
| **Cancel excl.** | Reservasi order dibatalkan (diabaikan). |

### 4.3 Backfill reservasi

- Default: **dry-run** (hanya laporan di banner hijau).
- **Eksekusi (tulis DB):** centang → ketik **`BACKFILL`** di konfirmasi.
- **Fetch order lines (API live):** hanya saat **eksekusi** — memanggil Shopee/TikTok untuk order yang line-nya belum tersimpan; jangan centang tanpa perlu (beban API).

Backfill menambah baris ledger + menaikkan on_order lewat **jalur yang sama dengan webhook** (idempoten).

### 4.4 Apply reconcile

- Tanpa centang **Eksekusi**: **Preview apply (dry-run)** — hitung saja.
- **Eksekusi tulis on_order:** centang → ketik **`APPLY`**.
- **Force (izinkan turun):** jika baris drift bertanda Force? → centang Force → ketik **`FORCE`** juga.

**Aturan aman:** tanpa Force, reconcile hanya **menaikkan** on_order ke target. Penurunan membutuhkan Force.

---

## 5. Alur kerja yang disarankan (checklist)

Gunakan urutan ini setiap kali curiga on_order tidak sehat:

1. **Preview** dengan `warehouse_id` gudang online yang bermasalah (opsional `limit` 100).
2. Baca **diagnostik** — apakah banyak *order tanpa reservasi*?
3. Jika ya → **Backfill dry-run** → jika masuk akal → **Backfill eksekusi** (`BACKFILL`).
4. **Preview drift** lagi.
5. Jika ada drift → **Preview apply** → jika Δ masuk akal → **Apply** (`APPLY`).
6. Jika banyak baris **Force?** → evaluasi (biasanya on_order terlalu tinggi) → **Apply + Force** (`APPLY` + `FORCE`).
7. Verifikasi di **Item → gudang** atau detail order (**Stock & post**): on_order dan Σ reservasi order konsisten.
8. Jika listing masih rendah, cek **sellable** (fisik − on_order − buffer), bukan hanya reconcile.

**Setelah native post sukses:** on_order untuk order itu seharusnya turun via release otomatis. Jika tidak, lihat Kasus B.

---

## 6. Studi kasus

### Kasus A — Listing Shopee/TikTok rendah, fisik masih banyak

**Gejala:** Di Seller Centre stok kecil; di Aria grid gudang **quantity** masih besar.

**Diagnosis:**

- Buka item di gudang terkait → kolom **Aria on_order** tinggi.
- Atau di detail order masih terbuka: panel **Stock & post** menunjukkan sellable ≈ fisik − on_order − buffer kecil.

**Penyebab umum:** Reservasi dari order **Siap proses** menahan sellable; bukan hilangnya stok fisik.

**Tindakan:**

1. Pastikan order memang masih harus dipesan (belum ship/post).
2. Jika order sudah **COMPLETED** dan ada transaksi native SELL → **bukan** normal; lihat Kasus B.
3. Jika banyak SKU: Tools dengan `warehouse_id` + reconcile (Kasus D/E).

**Jangan:** edit quantity fisik manual untuk “memperbaiki listing”.

---

### Kasus B — Order sudah posted (ada invoice SELL), on_order masih terbaca

**Gejala:** Transaksi SELL native sudah ada (`posted_transaction_id` terisi), tetapi `on_order` di gudang masih > 0 atau baris reservasi masih ada untuk `order_ref` itu.

**Diagnosis:**

- Di drift table, kolom **Stale excl.** > 0 untuk SKU tersebut.
- Audit opsional (CLI): `php artisan omnichannel:audit-on-order-vs-jubelio --recent-posts=500`.

**Penyebab umum:** Release ledger gagal / tertinggal di masa pilot, atau order diposting sebelum perbaikan release.

**Tindakan:**

1. Di detail order, panel **Stock & post** (jika ada tombol maintainer): **Hapus reservasi usang** untuk order itu, lalu **Reconcile SKU** untuk baris terdampak — atau gunakan Tools bulk (langkah 5–6 di atas) dengan `item_id` / `warehouse_id`.
2. **Apply reconcile + Force** jika kolom on_order masih di atas target setelah ledger bersih.

**Jangan:** post ulang SELL untuk invoice yang sama.

---

### Kasus C — Ledger kosong, banyak order terbuka (pilot on_order dulu off)

**Gejala:** Diagnostik Tools: *Σ reservasi aktif ≈ 0* tetapi *order terbuka tanpa baris reservasi* besar. `on_order` kolom bisa 0 atau acak.

**Penyebab:** Periode `MARKETPLACE_ON_ORDER_ENABLED=false` atau webhook tidak pernah membuat reservasi.

**Tindakan:**

1. **Backfill dry-run** (tanpa fetch API jika shadow/line sudah ada).
2. Jika `skipped_no_lines` tinggi → centang **Fetch order lines** hanya pada **eksekusi** `BACKFILL`.
3. Lalu **Apply reconcile** (biasanya naik tanpa Force).

**Catatan:** Backfill tidak mengubah stok fisik.

---

### Kasus D — Shopee pindah pickup gudang (WTC → CITOS dll.)

**Gejala:** Order pindah `aria_warehouse_id`; waswas on_order masih di gudang lama.

**Penyebab historis:** Sebelum perbaikan ingest, realign hanya saat native post.

**Perilaku sekarang (deploy terbaru):** Saat ingest mengubah gudang, Aria **memindahkan reservasi + delta on_order** ke gudang baru (bukan quantity fisik).

**Tindakan jika masih drift:**

1. Filter Tools `warehouse_id` **lama** dan **baru** — preview drift.
2. Apply reconcile (+ Force di gudang lama jika on_order tersisa).

Fisik tetap di gudang yang benar hanya lewat **move/transaksi**, bukan Tools.

---

### Kasus E — Apply reconcile “tidak mengubah apa-apa” padahal drift terlihat

**Gejala:** Tabel menunjukkan Δ negatif (on_order terlalu tinggi), Apply tanpa Force selesai tanpa perubahan.

**Penyebab:** Tanpa **Force**, sistem **sengaja tidak menurunkan** on_order.

**Tindakan:**

1. Pastikan target ledger sudah benar (tidak ada stale yang seharusnya dibersihkan dulu — Kasus B).
2. Centang **Force**, ketik **FORCE** + **APPLY**, eksekusi lagi untuk SKU/gudang terfilter.

---

### Kasus F — Hanya satu SKU bermasalah di satu gudang

**Gejala:** Satu SKU populer on_order salah; lainnya normal.

**Tindakan:**

1. `warehouse_id` + `item_id` di Preview.
2. Backfill jika diagnostik menunjukkan order terbuka SKU itu tanpa ledger.
3. Apply (+ Force jika perlu) dengan filter yang sama.

Ini lebih aman daripada reconcile global tanpa filter.

---

## 7. Hubungan dengan panel per order (Stock & post)

Pada **Current orders → detail order**, panel **Stock & post** membantu **satu order**:

- Menampilkan fisik, on_order, reservasi per line, hint sellable.
- Maintainer (setelah deploy terkait) dapat **Reconcile SKU**, **hapus reservasi usang**, atau buka **Tools** dengan `item_id`/`warehouse_id` terprefill.

**Panduan drawer order (PDF):** dari Omnichannel → Current orders — fokus native post; **Tools** untuk perbaikan **massal / lintas order**.

---

## 8. Perintah CLI setara (opsional)

| UI | CLI |
|----|-----|
| Preview / apply | `php artisan omnichannel:reconcile-on-order` (+ `--execute`, `--force`, `--warehouse-id=`, `--item-id=`) |
| Backfill | `php artisan omnichannel:reconcile-on-order --backfill-reservations` (+ `--execute`, `--fetch-order-lines`) |
| Audit baca saja | `php artisan omnichannel:audit-on-order-vs-jubelio` |

Pakai CLI jika tidak ada akses browser; logika sama dengan Tools.

---

## 9. Kesalahan yang harus dihindari

| Salah | Benar |
|-------|--------|
| Apply reconcile tanpa backfill saat ledger kosong | Backfill dulu |
| Force tanpa cek stale/posted | Bersihkan reservasi usang / pahami stale excl. |
| Edit `on_order` manual di DB | Tools / reconcile (ledger tetap sumber kebenaran) |
| Menganggap reconcile memperbaiki `items.qty` | Jalankan **Recalculate qty** item jika header qty ≠ Σ fisik |
| Fetch API massal tanpa perlu | Backfill dengan fetch hanya untuk order tanpa line tersimpan |

---

*Dokumen ini melengkapi `doc/omnichannel.md` (bagian Tools — on order reconcile). Perilaku mengikuti kode di branch production Anda; jika UI bahasa Inggris pada label teknis (`warehouse_id`, `APPLY`, `BACKFILL`), ketik persis seperti placeholder form.*