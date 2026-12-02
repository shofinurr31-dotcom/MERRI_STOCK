<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_role('owner');

$backupDir = __DIR__ . '/backups';
$transactionTables = [
    'delivery_notes',
    'finishing_reports',
    'finishing_requests',
    'production_reports',
    'production_requests',
    'ocr_results',
    'client_note_items',
    'goods_requests',
    'client_notes',
    'stock_inspections',
    'failed_stock_movements',
    'stock_movements'
];

function create_database_backup(PDO $pdo, string $directory): string {
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Folder backup tidak dapat dibuat.');
    }

    $filename = 'backup_pavingblock_' . date('Ymd_His') . '.sql';
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM);

    $dump = "-- Backup database Merriena Jaya\n";
    $dump .= "-- Dibuat: " . date('Y-m-d H:i:s') . "\n";
    $dump .= "-- Simpan file ini di tempat aman.\n\nSET FOREIGN_KEY_CHECKS=0;\n\n";

    foreach ($tables as $tableRow) {
        $table = $tableRow[0];
        if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            continue;
        }

        $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
        $dump .= "DROP TABLE IF EXISTS `$table`;\n" . $create[1] . ";\n\n";

        $rows = $pdo->query("SELECT * FROM `$table`");
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $columns = array_map(static fn($column) => '`' . str_replace('`', '``', $column) . '`', array_keys($row));
            $values = [];
            foreach ($row as $value) {
                if ($value === null) {
                    $values[] = 'NULL';
                } elseif (is_resource($value)) {
                    $values[] = "0x" . bin2hex(stream_get_contents($value));
                } else {
                    $values[] = $pdo->quote((string)$value);
                }
            }
            $dump .= "INSERT INTO `$table` (" . implode(',', $columns) . ") VALUES (" . implode(',', $values) . ");\n";
        }
        $dump .= "\n";
    }

    $dump .= "SET FOREIGN_KEY_CHECKS=1;\n";
    if (file_put_contents($path, $dump, LOCK_EX) === false) {
        throw new RuntimeException('Backup database gagal disimpan. Reset dibatalkan.');
    }
    return $filename;
}

function remove_uploaded_files(string $directory): void {
    if (!is_dir($directory)) {
        return;
    }
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        if (is_file($file) && basename($file) !== '.htaccess' && basename($file) !== 'index.php') {
            @unlink($file);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $mode = $_POST['reset_mode'] ?? '';
    $confirmation = trim($_POST['confirmation'] ?? '');

    try {
        if (!in_array($mode, ['transactions', 'factory'], true)) {
            throw new RuntimeException('Jenis reset tidak valid.');
        }
        if ($confirmation !== 'RESET') {
            throw new RuntimeException('Ketik RESET dengan huruf kapital untuk mengonfirmasi.');
        }

        // Tabel transaksi dapat berbeda antarversi migrasi. Hanya tabel yang benar-benar
        // tersedia yang dibersihkan; tabel inti products dan stocks wajib ada.
        $existingTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $existingTableLookup = array_fill_keys($existingTables, true);
        if (!isset($existingTableLookup['stocks']) || !isset($existingTableLookup['products'])) {
            throw new RuntimeException('Tabel stok atau produk tidak ditemukan. Reset dibatalkan.');
        }
        $tablesToReset = array_values(array_filter(
            $transactionTables,
            static fn($table) => isset($existingTableLookup[$table])
        ));

        // Backup wajib berhasil sebelum ada data yang disentuh.
        $backupName = create_database_backup($pdo, $backupDir);

        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->beginTransaction();
        try {
            foreach ($tablesToReset as $table) {
                $pdo->exec("DELETE FROM `$table`");
            }

            // Saldo barang gagal merupakan tabel saldo tersendiri, bukan sekadar riwayat.
            if (isset($existingTableLookup['failed_stocks'])) {
                if ($mode === 'factory') {
                    $pdo->exec('DELETE FROM failed_stocks');
                } else {
                    $pdo->exec('UPDATE failed_stocks SET quantity = 0');
                }
            }

            if ($mode === 'factory') {
                // Factory reset menghapus master produk dan saldo stok, tetapi akun pengguna tetap.
                $pdo->exec('DELETE FROM stocks');
                $pdo->exec('DELETE FROM products');
            } else {
                // Reset transaksi mempertahankan master produk serta baris stok per produk.
                $pdo->exec('UPDATE stocks SET quantity=0');
            }
            $pdo->commit();
        } catch (Throwable $resetError) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $resetError;
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        }

        // Scan nota adalah lampiran transaksi, sehingga ikut dibersihkan pada kedua mode.
        remove_uploaded_files(__DIR__ . '/uploads/client_notes');

        if ($mode === 'factory') {
            remove_uploaded_files(__DIR__ . '/uploads/products');
            $message = 'Reset Total berhasil. Transaksi, riwayat stok, stok, master produk, dan foto unggahan telah dikosongkan. Akun pengguna tetap tersimpan.';
        } else {
            $message = 'Reset Transaksi berhasil. Seluruh riwayat transaksi termasuk riwayat stok barang gagal telah dikosongkan dan semua saldo stok kembali menjadi 0 PCS. Master produk dan akun tetap tersimpan.';
        }

        flash($message, 'success');
    } catch (Throwable $e) {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable $ignored) {}
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (Throwable $ignored) {}
        error_log('[Merriena Jaya Reset][' . ($mode ?: 'unknown') . '] ' . $e->getMessage());
        flash('Data belum berhasil direset. ' . friendly_error_message($e), 'error');
    }
    redirect('reset.php');
}

$page_title = 'Reset Sistem';
require 'includes/header.php';
?>
<div class="page-title">
    <div>
        <h1>Reset Sistem</h1>
        <p>Persiapkan sistem untuk simulasi mitra dari awal. Fitur ini hanya tersedia untuk Owner.</p>
    </div>
</div>

<section class="panel">
    <h2>1. Reset Transaksi</h2>
    <p>Menghapus nota, permintaan barang, laporan produksi, laporan finishing, verifikasi, surat jalan, riwayat stok Gudang, riwayat barang gagal, dan saldo barang gagal. Saldo seluruh produk dikembalikan menjadi 0 PCS.</p>
    <p><strong>Tetap disimpan:</strong> akun pengguna, master produk, foto produk, ukuran, mutu beton, dan nilai konversi PCS ke m² atau m¹.</p>
    <form method="post" class="reset-form" onsubmit="return confirm('YAKIN ingin mereset seluruh transaksi? Semua nota, laporan, verifikasi, surat jalan, riwayat stok termasuk barang gagal, dan lampiran nota akan dihapus. Saldo stok menjadi 0 PCS. Akun dan master produk tetap disimpan. Sistem membuat backup otomatis sebelum melanjutkan.');">
        <?php csrf_field(); ?>
        <input type="hidden" name="reset_mode" value="transactions">
        <input type="hidden" name="confirmation" value="RESET">
        <button class="btn primary" type="submit">Reset Transaksi</button>
    </form>
</section>

<section class="panel">
    <h2>2. Reset Total Sistem (Factory Reset)</h2>
    <p>Menghapus seluruh transaksi, mengosongkan stok, serta menghapus master produk dan foto produk. Setelah proses ini, Owner dapat membuat master produk kembali dari awal.</p>
    <p><strong>Tetap disimpan:</strong> akun Owner, Gudang, dan Produksi, struktur database, konfigurasi, serta kode program.</p>
    <div class="alert error">Perhatian: produk yang dihapus tidak dapat dipulihkan dari aplikasi. Pemulihan hanya dapat dilakukan menggunakan file backup SQL.</div>
    <form method="post" class="reset-form" onsubmit="return confirm('PERINGATAN TERAKHIR! Reset Total akan menghapus SEMUA transaksi, riwayat, stok, master produk, foto produk, dan lampiran nota. Akun pengguna tetap disimpan. Backup SQL dibuat otomatis. Apakah kamu benar-benar yakin ingin melanjutkan?');">
        <?php csrf_field(); ?>
        <input type="hidden" name="reset_mode" value="factory">
        <input type="hidden" name="confirmation" value="RESET">
        <button class="btn primary" type="submit">Factory Reset Sistem</button>
    </form>
</section>

<section class="panel">
    <h2>Catatan Keamanan</h2>
    <ul>
        <li>Sistem membuat backup database SQL otomatis sebelum reset dijalankan.</li>
        <li>Jika backup gagal dibuat, proses reset dibatalkan.</li>
        <li>Gunakan Reset Transaksi untuk simulasi berulang jika master produk ingin tetap tersedia.</li>
        <li>Unduh atau salin folder <code>backups</code> ke lokasi aman secara berkala. Jangan mengandalkan backup di komputer yang sama saja.</li>
        <li>Reset tidak menghapus akun, sehingga username dan password tetap dapat digunakan untuk login.</li>
        <li>Reset Transaksi juga menghapus riwayat barang gagal dan lampiran scan nota; master produk beserta foto produknya tetap dipertahankan.</li>
    </ul>
</section>
<?php require 'includes/footer.php'; ?>
