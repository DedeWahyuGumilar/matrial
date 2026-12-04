# Panduan Menjalankan Lokal & Deployment cPanel — TB Sumber Jaya

## 1. Menjalankan Secara Lokal (Windows / Laragon)

1. Pastikan layanan **MySQL 8.0+ / MariaDB 10.4+** berjalan dan database `toko_matrial` sudah dimigrasi:
   ```powershell
   cd C:\project\toko_matrial\toko_core
   C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe artisan migrate --seed
   ```
2. Jalankan server aplikasi Laravel (otomatis mengarah ke `../public_html`):
   ```powershell
   cd C:\project\toko_matrial\toko_core
   C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe artisan serve --port=8000
   ```
3. Buka `http://127.0.0.1:8000` di browser:
   - **Owner (Semua Cabang + Laporan HPP & Laba):** `owner` / `password` *(PIN Owner: `123456`)*
   - **Kasir Cabang Pusat (Thermal 80mm):** `kasir1` / `password`
   - **Kasir Cabang Cibitung (Thermal 58mm):** `kasir2` / `password`
   - **Admin Gudang Pusat:** `gudang1` / `password`
   - **Supir Armada Pusat:** `supir1` / `password`

---

## 2. Deployment pada Shared / Cloud Hosting cPanel

Struktur proyek sudah dirancang terpisah antara **Core** dan **`public_html`**:

```text
/home/username/
├── toko_core/       <-- Seluruh kode inti Laravel, vendor/, .env, storage/
└── public_html/     <-- Hanya index.php, .htaccess, build/, dan symlink storage
```

### Langkah-Langkah:
1. Kompilasi aset produksi terlebih dahulu sebelum unggah:
   ```bash
   cd toko_core
   npm run build
   ```
2. Unggah folder `toko_core/` ke `/home/username/toko_core/` (di luar `public_html`).
3. Unggah isi folder `public_html/` (`index.php`, `.htaccess`, dan `build/`) ke `/home/username/public_html/`.
4. Sesuaikan kredensial database MySQL cPanel pada `/home/username/toko_core/.env` (`APP_ENV=production`, `APP_DEBUG=false`, `QUEUE_CONNECTION=database`, `SESSION_DRIVER=database`).
5. Jalankan migrasi & pembuatan symlink storage melalui Terminal cPanel / SSH:
   ```bash
   cd ~/toko_core
   php artisan migrate --force
   php artisan storage:link
   php artisan config:cache
   php artisan route:cache
   ```
6. Tambahkan **Cron Job** di menu **cPanel → Cron Jobs** (setiap menit) untuk memproses antrean database (`queue:work --stop-when-empty` yang sudah terjadwal di `routes/console.php`):
   ```cron
   * * * * * /usr/local/bin/php /home/username/toko_core/artisan schedule:run >> /dev/null 2>&1
   ```
