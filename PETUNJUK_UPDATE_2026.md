# Revisi Sistem Merriena Jaya — November 2026

## Instalasi
1. Cadangkan database MySQL terlebih dahulu.
2. Gunakan source PHP pada folder ini untuk menggantikan source lama.
3. Jalankan `migration_master_product_form.sql` bila belum pernah dijalankan.
4. Jalankan `migration_client_note_orders.sql` bila belum pernah dijalankan (untuk kolom harga dasar).
5. Jalankan **sekali** `migration_grassblock_nego.sql` pada database aktif.
6. Uji pembuatan dan perubahan nota, pencetakan nota, pembuatan Grassblock, serta laporan keseluruhan.

## Perubahan
- Barang gagal: tabel stok tidak lagi memunculkan baris kosong dari semua master produk. Riwayat asli tidak dihapus; data lama yang benar-benar tercatat tetap ada.
- Master produk: Grassblock, awalan kode GB, mutu 150/200/K250/K300, konversi PCS per m².
- Nota: harga asli dan harga kesepakatan (opsional) per PCS; total dihitung dari harga kesepakatan bila ada, ditambah biaya warna. Harga asli tidak ditimpa.
- Rekap: riwayat lintas proses, urut tanggal, dan ekspor CSV.

**Penting:** paket ini tidak menghapus transaksi riil atau data historis. Jika data contoh sudah tersimpan pada database server, periksa dan hapus hanya setelah dipastikan bukan transaksi sebenarnya, dengan backup dan prosedur audit.

## Revisi tampilan dan input Rupiah (17 November 2026)
- Form pembuatan nota (`notes.php`) dan koreksi nota (`note_detail.php`) sekarang memiliki input mata uang otomatis. Ketik `18000` → muncul `Rp18.000`.
- Format hanya untuk tampilan; saat form dikirim, harga dikirim sebagai angka (`18000`) dan tetap dihitung berdasarkan harga kesepakatan bila tersedia.
- Kolom harga dirapikan di `assets/style.css`; format ditangani oleh `assets/note-money.js`.
- Tidak ada migrasi SQL baru khusus revisi format Rupiah ini.
- Jika memperbarui pemasangan lama, salin file `notes.php`, `note_detail.php`, `includes/header.php`, `assets/style.css`, dan `assets/note-money.js` dari paket ini.

## Pembaruan input warna pada nota
- Pilihan warna kepalaan dan full body bersifat opsional; jika keduanya dikosongkan, tidak ada tambahan harga.
- Hitam, Merah, dan Kuning tidak menambah harga.
- Hijau menambah 30% dan Biru menambah 60% dari harga yang berlaku per PCS (harga nego jika diisi, jika tidak memakai harga dasar).
- Jika dua warna dipilih sekaligus, sistem memakai persentase tertinggi, bukan menjumlahkan persentasenya.
- Tambahan warna dihitung otomatis di server dan pratinjau nota; pengguna tidak perlu mengisi nominal tambahan warna secara manual.


## Revisi tambahan 17 November 2026
- Jalankan `migration_harga_acuan_warna.sql` satu kali melalui phpMyAdmin sebelum memakai form nota yang diperbarui.
- Form nota kini memiliki `Harga Acuan Warna per PCS`. Kosongkan harga ini dan biarkan warna `Tanpa warna` jika produk tidak memakai warna. Untuk warna Hijau, tambahan 30% dihitung dari harga acuan warna; Biru 60%; Hitam, Merah, dan Kuning tanpa tambahan.
- Mutu Grassblock kini hanya 200, K250, dan K300.


## Perbaikan struktur database dari dump lama

Pada dump database yang disertakan, beberapa kolom yang dibutuhkan source code terbaru belum ada (jenis produk/rasio konversi, harga detail nota, dan project_name). Sebelum memakai source code ini, backup database lalu jalankan `repair_database_schema.sql` pada database `pavingblock_db` melalui phpMyAdmin. Script ini idempotent: kolom yang sudah ada akan dilewati dan data lama tidak dihapus.

Jika masih gagal menyimpan, periksa `xampp/apache/logs/error.log`. Source code mencatat detail error database di log server agar penyebab sebenarnya dapat diidentifikasi tanpa menampilkan detail teknis ke pengguna.
