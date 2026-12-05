# Pisang Ijo Makassar: Sistem Informasi Manajemen Operasional, Stok, dan Transaksi

Proyek PAW Kelompok 8 (Telkom University Kampus Jakarta). Laravel 13, Tailwind CSS 4, MySQL/SQLite.

## Menjalankan

File `.env` sudah terisi untuk MySQL (`pisang_ijo_makassar`, user `root`). Buat dulu databasenya bila belum ada:

```bash
mysql -u root -p -e "CREATE DATABASE IF NOT EXISTS pisang_ijo_makassar CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

composer install
php artisan migrate:fresh --seed
php artisan storage:link                # agar foto produk yang diunggah tampil
npm install
npm run build                           # atau `npm run dev` saat mengembangkan
php artisan serve
```

Buka http://localhost:8000. Untuk SQLite, ubah `DB_CONNECTION=sqlite` di `.env` dan buat `database/database.sqlite`.

## Tema visual

Burgundy (`wine-*`), champagne gold (`gold-*`), ruby (`ruby-*`, bahaya/stok habis), jade (`jade-*`, hanya status sukses), latar ivory. Judul memakai Cormorant Garamond, teks memakai Poppins. Seluruh token ada di `resources/css/app.css` (blok `@theme`); ganti di sana untuk mengubah palet. Tidak ada emoji: placeholder produk memakai monogram (`Product::monogram()`), ikon panel memakai heroicons outline (`partials/panel-icon`).

## Akun demo

| Role    | Email                  | Password       |
|---------|------------------------|----------------|
| Owner   | owner@pisangijo.test   | Owner1234      |
| Staf    | staf@pisangijo.test    | Staf1234       |
| Pembeli | pembeli@pisangijo.test | Pembeli1234    |

## Pemetaan 10 fitur wajib

| # | Fitur | Role | Lokasi |
|---|-------|------|--------|
| 1 | Login & autentikasi (session, Bcrypt) | Semua | `/login`, `AuthController` |
| 2 | Registrasi (email unik, format password, nomor telepon) | Publik | `/daftar` |
| 3 | Manajemen produk CRUD + foto, harga, stok, kategori | Admin | `/admin/products` |
| 4 | Keranjang & checkout (total otomatis, stok dikunci saat transaksi) | Pembeli | `/keranjang`, `/checkout` |
| 5 | Pengelolaan transaksi (Pending, Diproses, Selesai, Dibatalkan) + status bayar | Admin, Kasir | `/staff/pesanan` |
| 6 | Manajemen pengguna & role | Admin | `/admin/users`, profil di `/profil` |
| 7 | Riwayat pesanan + detail + status pembayaran | Pembeli | `/pesanan` |
| 8 | Laporan penjualan harian/bulanan, produk terlaris, grafik, CSV | Admin | `/admin/laporan` |
| 9 | Pencarian & filter (kata kunci, kategori, rentang harga) | Publik | `/menu` |
| 10 | UI responsif (mobile, tablet, desktop) | Semua | Seluruh halaman |

Tambahan yang menjawab masalah di laporan: stok berkurang otomatis dan kembali saat pesanan dibatalkan, peringatan stok menipis di dashboard, tanggal ambil untuk pre-order, dan data pelanggan terstruktur.

## Aturan bisnis

- Pendapatan di laporan dihitung dari pesanan berstatus **Selesai**.
- Alur status: Pending, lalu Diproses atau Dibatalkan; Diproses, lalu Selesai atau Dibatalkan. Selesai dan Dibatalkan bersifat final.
- Batas stok menipis: 10 (`Product::LOW_STOCK`).
- Pembeli hanya bisa membatalkan pesanan berstatus Pending.

## Menjalankan tes

```bash
php artisan test
```
