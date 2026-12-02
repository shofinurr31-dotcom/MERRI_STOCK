# Sistem Manajemen Produksi & Stok Paving Block — PHP Native + MySQL

Versi ini merupakan revisi dari project yang dikirim. Aplikasi berjalan dengan XAMPP dan tidak memerlukan Django, Composer, atau framework tambahan.

## Instalasi pada folder XAMPP
1. Ekstrak folder `pavingblock_php` ke dalam `C:\xampp\htdocs\`.
2. Pastikan file `index.php` berada langsung di `C:\xampp\htdocs\pavingblock_php\index.php`.
3. Jalankan Apache dan MySQL melalui XAMPP.
4. Buka `http://localhost/phpmyadmin`, lalu import `database.sql`.
5. Periksa `config/config.php`. Konfigurasi bawaan memakai MySQL user `root` dan password kosong.
6. Jalankan `http://localhost/pavingblock_php/create_admin.php` satu kali.
7. Setelah akun Owner berhasil dibuat, hapus `create_admin.php`.
8. Login melalui `http://localhost/pavingblock_php/`.

Jika project diletakkan di dalam folder tambahan, URL harus mengikuti nama folder tersebut. Contoh: `http://localhost/sistem_pavingblock_php/pavingblock_php/`.

## Akun awal
- Username: `owner`
- Password: `Owner12345!`
- Segera ganti password awal setelah login.
- Akun Admin Produksi dan Admin Gudang dibuat melalui Manajemen User.

## Hak akses
- **Master Admin/Owner:** mengelola Data Produk dan Manajemen User; dapat membuka seluruh modul untuk memantau data produksi, verifikasi gudang, stok, permintaan barang, permintaan produksi, Surat Jalan, dan laporan. Pada modul operasional, akses Owner bersifat monitoring/read-only.
- **Admin Produksi:** mencatat hasil produksi dan melihat permintaan produksi yang perlu ditindaklanjuti.
- **Admin Gudang:** memverifikasi hasil produksi, mengonfirmasi penerimaan stok, mengelola permintaan barang, memantau stok, dan memproses Surat Jalan/barang keluar.

Pembatasan ini mengikuti UAT: Owner memantau keseluruhan proses, sedangkan pencatatan produksi dan transaksi/verifikasi fisik tetap dilakukan oleh petugas sesuai tanggung jawabnya.

## Modul yang tersedia pada versi ini
- Dashboard dan ringkasan aktivitas.
- Data Produk.
- Manajemen User.
- Laporan Produksi.
- Verifikasi Gudang dan konfirmasi penerimaan stok.
- Stok dan riwayat pergerakan.
- Permintaan Barang.
- Permintaan Produksi.
- Surat Jalan dan barang keluar.
- Reporting.

## Catatan kesesuaian UAT — pekerjaan yang masih perlu diselesaikan
Versi ini **belum dapat dinyatakan memenuhi seluruh 26 skenario UAT**. Hasil pemeriksaan source code menemukan beberapa gap:
1. OCR invoice/nota belum diintegrasikan. Saat ini data dokumen dimasukkan dan diverifikasi manual.
2. Data Produk belum mendukung unggah dan validasi gambar JPG/JPEG/PNG maksimal 2 MB sesuai UAT-1.1 dan UAT-1.2.
3. Manajemen User masih perlu dilengkapi fitur ubah peran/password, nonaktifkan/hapus akun, dan pengujian login akun yang dihapus/nonaktif sesuai UAT-2.5.
4. Laporan produksi yang dikembalikan belum memiliki alur edit dan kirim ulang yang lengkap sesuai UAT-3.4.
5. Status permintaan produksi dan penyelesaian kekurangan stok perlu dihubungkan lebih lengkap dengan proses produksi dan penerimaan stok.
6. Reporting masih perlu penyempurnaan filter periode dan penelusuran detail agar semua skenario UAT dapat diuji.

Jalankan seluruh skenario UAT satu per satu sebelum sistem dinyatakan diterima. Jangan gunakan data produksi nyata sebelum backup dan pengujian transaksi dilakukan.

## Keamanan
- Hapus `create_admin.php` setelah membuat akun Owner.
- Gunakan password yang kuat dan ubah password awal.
- Untuk deployment publik, gunakan HTTPS, batasi akses database, validasi upload berdasarkan MIME type, dan siapkan backup berkala.


## Revisi alur nota, produksi, dan pengiriman (2026)

### Instalasi / pembaruan aman
1. Backup database `pavingblock_db` melalui phpMyAdmin sebelum perubahan.
2. Jangan impor ulang `database.sql` ke database yang sudah berisi data.
3. Buka phpMyAdmin, pilih `pavingblock_db`, lalu jalankan `migration_2026_workflow.sql` satu kali.
4. Salin folder hasil revisi ke `C:\xampp\htdocs\pavingblock_php`.
5. Pastikan Apache dan MySQL aktif, lalu buka `http://localhost/pavingblock_php/`.
6. Jika `migration_2026_workflow.sql` pernah dijalankan, jangan jalankan ulang karena perintah ALTER menambahkan kolom.

### Alur bisnis revisi
- Owner membuat nota klien pada `notes.php`, memeriksa/mengoreksi hasil OCR, memverifikasi, lalu mengirim.
- Admin Gudang menerima nota pada `note_receipts.php`. Setiap detail produk nota otomatis dibuat menjadi satu baris `goods_requests` sebagai Surat Permintaan Barang internal dalam transaksi yang sama. Penerimaan nota tidak akan membuat duplikasi untuk item yang sudah tertaut.
- Admin Gudang memeriksa stok pada `requests.php`. Jika stok kurang, sistem membuat `production_requests`.
- Admin Produksi memulai permintaan pada `production_requests.php`, lalu mencatat hasil pada `production.php`.
- Laporan returned dapat diedit dan dikirim ulang oleh pembuat laporan.
- Gudang memverifikasi dan mengonfirmasi stok masuk pada `verify_production.php` / `receive_stock.php`.
- Pengiriman dapat bertahap. Stok berkurang hanya ketika draft Surat Jalan diterbitkan melalui POST; status permintaan menjadi `partial` sampai seluruh jumlah terkirim.

### Integrasi OCR Pina
Sistem tidak menjalankan OCR. Endpoint penerima hasil OCR adalah `ocr_callback.php`.
Set environment variable `PINA_OCR_WEBHOOK_TOKEN` pada environment PHP/server. Pina mengirim HTTP POST dengan header `Authorization: Bearer <token>` dan JSON:
```json
{
  "note_id": 123,
  "extracted": {
    "note_number": "INV-001",
    "client_name": "Nama Klien",
    "note_date": "2026-11-07",
    "items": []
  }
}
```
Payload mentah dan hasil ekstraksi disimpan untuk ditinjau Owner. Penyesuaian mapping final perlu mengikuti kontrak payload yang disepakati dengan Pina. Jangan membuka endpoint tanpa token rahasia.

### Catatan validasi
- Upload gambar produk: JPG/PNG, maksimal 2 MB.
- Lampiran nota: JPG/PNG/PDF, maksimal 5 MB.
- Login memeriksa `is_active`.
- Reporting hanya untuk Owner.
- `create_admin.php` hanya dapat dijalankan melalui CLI dan memerlukan environment variable `OWNER_INITIAL_PASSWORD` minimal 12 karakter.
- Session PHP standar tetap berbagi cookie antar-tab dalam satu profil browser. Untuk menguji beberapa akun bersamaan, gunakan profil browser berbeda.

### Batasan pengujian
Paket ini telah diperiksa dengan `php -l` untuk seluruh file PHP. Pengujian integrasi terhadap MySQL aktual, data existing, dan kontrak payload Pina tetap harus dilakukan pada salinan database hasil backup sebelum dipakai operasional.


## Perbaikan paket hasil audit source code
- Menu Owner dilengkapi tautan monitoring untuk permintaan barang, permintaan produksi, laporan produksi, verifikasi produksi, stok, dan Surat Jalan. Modul operasional tersebut tetap read-only bagi Owner.
- Penerimaan nota oleh Gudang kini otomatis membuat baris Surat Permintaan Barang (`goods_requests`) per detail nota. Sebelumnya versi source code hanya mengubah status nota menjadi `received`, sehingga halaman Surat Permintaan Barang tidak pernah memperoleh data baru dari alur nota.
- `requests.php` dapat dibuka Owner untuk monitoring, tetapi aksi pemeriksaan stok tetap khusus Admin Gudang.
- Seluruh file PHP pada paket hasil audit telah lolos pemeriksaan sintaks `php -l`. Ini bukan pengganti pengujian integrasi pada database XAMPP.


## Modul Finishing Terpisah
1. Backup database `pavingblock_db`.
2. Jalankan `finishing_workflow.sql` melalui phpMyAdmin pada database `pavingblock_db`. Jika tabel sudah dibuat, perintah `CREATE TABLE IF NOT EXISTS` tidak menghapus data.
3. Owner memasukkan warna kepalaan dan/atau full body pada setiap detail nota. Pilihan warna yang tersedia: Hitam, Merah, Hijau, Biru, Kuning, atau Tanpa warna. Daftar warna mengikuti PDF daftar produk/harga yang disertakan.
4. Gudang menerima nota dan memeriksa stok. Jika stok produk polos cukup dan ada warna, sistem membuat pekerjaan finishing untuk Produksi. Jika tanpa warna, permintaan langsung dapat diproses untuk Surat Jalan.
5. Tim Produksi mengirim laporan finishing. Gudang memverifikasi; penerimaan mengurangi stok produk polos dan mengubah permintaan menjadi siap Surat Jalan.
6. Owner hanya memantau. Menu Produksi dan Verifikasi Finishing tersedia sesuai hak akses.


## Prasyarat sebelum UAT ulang
1. Backup database terlebih dahulu.
2. Pilih database `pavingblock_db` di phpMyAdmin, buka tab SQL, lalu jalankan `pre_uat_fixes.sql`. Skrip ini aman dijalankan ulang dan menambahkan kolom master produk yang belum tersedia (`size`, `concrete_grade`, `image_path`).
3. Pastikan tabel `finishing_requests` dan `finishing_reports` sudah tersedia. Jika belum, jalankan `finishing_workflow.sql`.
4. Lakukan UAT pada salinan database, bukan data operasional.

## Perubahan form master produk

- Ukuran produk sekarang diinput melalui tiga angka terpisah: panjang × lebar × tebal (cm).
- Jalankan `migration_product_dimensions.sql` satu kali setelah `pre_uat_fixes.sql` agar kolom `length_cm`, `width_cm`, dan `thickness_cm` tersedia. Skrip aman dijalankan ulang.
- Owner dapat menekan tombol **Hapus** untuk menonaktifkan produk. Ini adalah soft-delete: data transaksi dan stok historis tidak dihapus. Produk nonaktif dapat diaktifkan kembali dari daftar.


## Revisi Master Produk (13 November 2026)

Untuk database yang sudah berjalan, jalankan `migration_master_product_form.sql` melalui phpMyAdmin pada database `pavingblock_db` sebelum membuka menu Master Data Produk. Jangan mengimpor ulang `database.sql` ke database yang sudah berisi transaksi.

Form Master Data Produk saat ini mendukung jenis produk, kode unik, tiga dimensi utama dan dimensi keempat opsional, mutu ISO/150/200/K250/K300, serta konversi berdasarkan pilihan M1 atau M2. Contoh: M2, Isi Satuan 1, Isi PCS 43 akan menyimpan standar 43 PCS/m².

Stok utama tetap PCS. Penambahan master produk tidak membuat saldo stok; saldo dicatat melalui proses Gudang.


## Revisi Nota Pesanan Klien

Sebelum memakai fitur harga dan proyek pada Nota Pesanan Klien, backup database lalu jalankan `migration_client_note_orders.sql` satu kali di phpMyAdmin. Rincian alur dan rumus ada di `PETUNJUK_REVISI_NOTA_PESANAN.txt`.
