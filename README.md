# BAM Store

BAM Store is a modern e-commerce platform designed for managing merchandise sales (Ready Stock & Pre-Order) for the BAM Festival. It features a split-deployment architecture with a React frontend and a Laravel backend.

## 🚀 Tech Stack

*   **Frontend:** React 19, Chakra UI v3, Vite, TypeScript.
*   **Backend:** Laravel 12 (PHP 8.2+), MySQL/SQLite.
*   **Architecture:** REST API (Sanctum Auth).

## ✨ Key Features

### Storefront (Member/Guest)
*   **Product Catalog:** Browse products with clear [READY STOCK] or [PRE-ORDER] status.
*   **Variable Products:** Support for products with multiple variants (Size, Color, etc.) and dynamic pricing.
*   **Multi-Recipient Cart:** Add items for yourself or different recipients in a single cart.
*   **Minimalist Checkout:** Simple checkout process requiring only Name, Phone Number, and Qobilah.
*   **Order Confirmation:** Visual summary dialog before placing orders and downloadable order details.
*   **Order History:** Track orders via phone number.

### Admin Panel
*   **Dashboard:** Overview of orders and sales.
*   **Product Management:** CRUD for Simple and Variable products.
    *   **Hybrid Validation:** Frontend file checks (Size/Type) + Backend logic.
    *   **Inventory:** Manage stock for Ready items and quota for Pre-Orders.
*   **Order Management:** Filter by Status/Qobilah, verify payments (Cash/Transfer).
*   **Master Data:** Manage Categories, Vendors, and Member Data.

## 🛠️ Installation & Setup

### Prerequisites
*   Node.js (v18+) & npm
*   PHP (v8.2+) & Composer
*   Database (MySQL or SQLite)

### 1. Backend Setup (Laravel)

```bash
cd backend

# Install PHP dependencies
composer install

# Setup Environment
cp .env.example .env
# (Configure your database settings in .env)

# Generate App Key
php artisan key:generate

# Run Migrations & Seeders (Creates Admin, Categories, Products)
php artisan migrate --seed

# Start API Server
php artisan serve
```
*The backend will run at `http://localhost:8000`*

### 2. Frontend Setup (React)

```bash
cd frontend

# Install Node dependencies
npm install

# Start Development Server
npm run dev
```
*The frontend will run at `http://localhost:5173`*

### 3. Deploy ke Shared Hosting (cPanel, tanpa SSH)

Setiap selesai update kode (git pull di cPanel Git Version Control atau upload manual), **bersihkan cache bootstrap backend**. File cache yang basi bisa membuat service provider package (mis. Spatie Permission) tidak ter-boot walaupun kode `vendor/` sudah benar.

Via **File Manager**, buka `backend/bootstrap/cache/` lalu hapus semua file `.php` (`config.php`, `routes-*.php`, `packages.php`, `services.php`) — biarkan `.gitignore`. Laravel akan membuat ulang otomatis.

Atau via **Cron Job sekali jalan** (pakai path PHP yang sama dengan cron scheduler):

```bash
/usr/local/bin/php /home/USERNAME/public_html/backend/artisan optimize:clear
/usr/local/bin/php /home/USERNAME/public_html/backend/artisan package:discover --ansi
```

Jalankan sekali, lalu hapus cron tersebut. Jika `composer.lock` berubah, jalankan juga `composer install` (atau unggah ulang folder `vendor/`) sebelum membersihkan cache.

## 🧪 Testing

*   **Admin Login:** (Check `DatabaseSeeder.php` for default credentials, usually `admin@example.com` / `password`)
*   **Guest Checkout:** Visit the storefront, add items to cart, and proceed to checkout.

## 💬 Integrasi Wablas & AI (Pesanan dari Chat)

Fitur ini menerima pesan grup WhatsApp lewat webhook Wablas, merangkumnya harian dengan Gemini, lalu admin mereview hasilnya sebelum diimport menjadi pesanan.

### Konfigurasi

1. Jalankan migrasi baru. Untuk shared hosting tanpa SSH (cPanel), import file SQL berikut lewat **phpMyAdmin → Import**:
   - `backend/database/manual/2026_12_14_wablas_ai_integration.sql` (tabel integrasi & Wablas)
   - `backend/database/manual/2026_12_15_add_summary_fields_to_wa_summary_runs.sql` (kolom ringkasan percakapan)
   (atau `php artisan migrate --force` bila tersedia CLI).
2. Buka **Admin → Pengaturan → Integrasi Wablas & AI**.
3. Isi **Token** dan **Secret Key** perangkat Wablas (menu Device → Settings di dashboard Wablas).
4. Klik **Test Koneksi Wablas**, lalu **Daftarkan Webhook** (atau salin Webhook URL ke menu Device → Setting → Webhook URL for Inbound Message) dan pastikan opsi **Get Incoming Message** aktif.
5. Buat API key gratis di [Google AI Studio](https://aistudio.google.com), tempel di field **API Key Gemini**, lalu klik **Test Koneksi Gemini**.
6. Pilih **produk yang dipantau**, isi alias bila perlu, aktifkan integrasi, lalu simpan.
7. Saat pesan grup pertama masuk, grup akan muncul di daftar **Grup WhatsApp Terdeteksi**; aktifkan grup yang ingin dipantau.

### Cron di shared hosting (cPanel, tanpa SSH)

Tambahkan **Cron Job** di cPanel yang memanggil scheduler Laravel setiap menit. Gunakan path absolut PHP sesuai versi di cPanel (mis. `/usr/local/bin/php`, `/opt/cpanel/ea-php82/root/usr/bin/php`, atau cek di **MultiPHP Manager**):

```bash
/usr/local/bin/php /home/USERNAME/public_html/backend/artisan schedule:run >> /dev/null 2>&1
```

Catatan: cron job tetap bisa menjalankan `artisan` meski tanpa akses SSH/terminal. Untuk migrasi, gunakan file SQL manual di atas via phpMyAdmin.

Scheduler akan menjalankan `wablas:summarize` pada jam yang diatur di menu Pengaturan (default 23:55, timezone Asia/Jakarta). Ringkasan juga bisa dipicu manual lewat tombol **Ringkas Sekarang** di halaman **Admin → Chat & AI** tab **Ringkasan Harian**.

Perintah manual (hanya jika CLI tersedia):

```bash
php artisan wablas:summarize --date=2026-12-14 --group=GROUP_ID --force
```

### Alur & Keamanan

- Webhook publik: `POST /api/webhooks/wablas/{secret}` (secret otomatis dibuat dan diverifikasi server).
- Semua alur ada di satu menu **Admin → Chat & AI** dengan tiga tab: **Ringkasan Harian** (trigger manual + lihat ringkasan + klik kandidat untuk review), **Review Pesanan** (semua kandidat), dan **Pengaturan** (koneksi, grup, produk, AI).
- Setiap ringkasan harian merangkum **seluruh percakapan grup** (tanpa prefilter keyword) dan memisahkan **Percakapan Umum** vs **Pesanan**.
- Pesan yang tidak mengikuti template tidak dipaksa menjadi data terstruktur; kandidat pesanan hanya dibuat bila ada niat/format pemesanan yang jelas.
- Nomor HP (dan opsional nama/qobilah) disamarkan menjadi token sebelum dikirim ke Gemini, lalu dikembalikan di server saat hasil disimpan.
- Hasil AI masuk sebagai **kandidat pesanan** berstatus `needs_review`; admin dapat mengedit, menyetujui, menolak, menandai duplikat, mengimport, atau membatalkan import (stok dikembalikan).
- Import pesanan menghitung ulang harga dari katalog server, memvalidasi/mengurangi stok SKU, memperbarui member data pool, dan seluruh proses berjalan dalam transaksi database.

## 📂 Project Structure

```
bamstore/
├── backend/       # Laravel API
│   ├── app/
│   ├── database/
│   └── routes/api.php
├── frontend/      # React App
│   ├── src/
│   │   ├── components/
│   │   ├── pages/
│   │   └── context/
│   └── package.json
└── spec_en.md     # Functional Specifications
```
