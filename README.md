# MERRI STOCK — CV. Merriena Jaya
Sistem manajemen produksi dan stok paving block (PHP native, MySQL/MariaDB).

## Instalasi XAMPP (database baru)
1. Ekstrak isi paket ke `C:\xampp\htdocs\pavingblock_php`.
2. Jalankan Apache dan MySQL. Buka http://localhost/phpmyadmin dan import `database.sql` hanya ke database baru/kosong. Skema 17 tabel diambil dari backup 30 November 2026, tanpa data bisnis atau akun lama.
3. Sesuaikan `config/config.php` jika konfigurasi lokal berbeda. Jangan commit password hosting.
4. Pada Command Prompt Windows, jalankan:
   ```bat
   cd /d C:\xampp\htdocs\pavingblock_php
   set "OWNER_INITIAL_PASSWORD=GANTI_DENGAN_PASSWORD_KUAT_ANDA"
   C:\xampp\php\php.exe create_admin.php
   set "OWNER_INITIAL_PASSWORD="
   ```
   Ganti nilai contoh dengan password unik minimal 12 karakter. Username awal: `owner`. Script hanya berjalan melalui CLI. Buat akun Gudang dan Produksi lewat menu Kelola Akun Pengguna.
5. Buka http://localhost/pavingblock_php/.

## Modul dan keamanan
Seluruh halaman PHP asli, termasuk reset, dipertahankan. Login menggunakan password_verify; akun baru dibuat dengan password hash. Folder backup dilindungi oleh .htaccess pada Apache; verifikasi perlindungan sebelum deployment. Jangan jalankan reset pada data penting tanpa backup teruji. OCR memerlukan konfigurasi layanan eksternal. Migrasi SQL dan dokumentasi lama disertakan sebagai referensi, bukan langkah wajib pada instalasi baru.

Paket ini tidak berisi backup data asli, dokumen pelanggan, atau konfigurasi hosting. Foto produk dan nota lama tidak disertakan. Sintaks PHP diperiksa, tetapi integrasi database dan semua fungsi belum diuji secara end-to-end.
