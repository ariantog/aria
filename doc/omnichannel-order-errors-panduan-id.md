# Panduan error native post (Bahasa Indonesia, PDF)

- **Unduh:** `GET /omnichannel/orders/panduan-errors.pdf` (route `omnichannel.orders.errors-panduan-pdf`)
- **Sumber Blade:** `resources/views/omnichannel/pdf/order-errors-panduan.blade.php`
- **Akses:** `Omnichannel::userCanOrders` (sama seperti `panduan-stock-post.pdf`)
- **UI:** tautan di Current orders dan di header panel Stock &amp; post pada drawer order

Konten: Kasus SKU belum tertaut (Item links, edit tab Shopee/TikTok, shadow) dan stok fisik tidak cukup; lampiran Shopee FLEXI (MOVE staging, MYR/escrow).

Panduan panel tombol (terpisah): `doc/omnichannel-stock-post-panel-panduan-id.md`.