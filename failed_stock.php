<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/failed_stock_helpers.php';

require_role('owner');
ensure_failed_stock_schema($pdo);
ensure_stock_inspection_schema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = (string)($_POST['action'] ?? '');

    // Koreksi penerimaan barang gagal dari laporan produksi.
    // Jejak transaksi tetap disimpan dan ditandai batal, bukan dihapus.
    if ($action === 'void_production_receipt') {
        $movementId = (int)($_POST['movement_id'] ?? 0);
        $reason = trim((string)($_POST['void_reason'] ?? ''));

        try {
            if ($movementId < 1 || $reason === '') {
                throw new RuntimeException('Pilih transaksi dan tulis alasan koreksi.');
            }

            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "SELECT * FROM failed_stock_movements WHERE id = ? FOR UPDATE"
            );
            $stmt->execute([$movementId]);
            $movement = $stmt->fetch(PDO::FETCH_ASSOC);

            if (
                !$movement ||
                $movement['movement_type'] !== 'IN' ||
                strpos((string)$movement['reference'], 'FAILED-PROD-') !== 0 ||
                !empty($movement['voided_at'])
            ) {
                throw new RuntimeException('Transaksi penerimaan tidak ditemukan atau sudah pernah dikoreksi.');
            }

            $productId = (int)$movement['product_id'];
            $currentBalance = ensure_failed_stock_row($pdo, $productId);

            $ledgerStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(
                    CASE
                        WHEN movement_type IN ('IN','ADJUST_IN') THEN quantity
                        WHEN movement_type IN ('SALE','DISPOSE','ADJUST_OUT') THEN -quantity
                        ELSE 0
                    END
                ), 0)
                FROM failed_stock_movements
                WHERE product_id = ? AND voided_at IS NULL"
            );
            $ledgerStmt->execute([$productId]);
            $ledgerBalance = (int)$ledgerStmt->fetchColumn();
            $newLedgerBalance = $ledgerBalance - (int)$movement['quantity'];
            if ($newLedgerBalance < 0) {
                throw new RuntimeException('Penerimaan ini sudah terpakai pada transaksi lain sehingga tidak dapat dibatalkan tanpa pemeriksaan ulang.');
            }

            // Jika saldo sudah mencerminkan koreksi, jangan kurangi dua kali.
            // Jika saldo masih sama dengan ledger lama, sesuaikan saldo.
            if ($currentBalance === $ledgerBalance) {
                $pdo->prepare(
                    "UPDATE failed_stocks SET quantity = ? WHERE product_id = ?"
                )->execute([$newLedgerBalance, $productId]);
            } elseif ($currentBalance !== $newLedgerBalance) {
                throw new RuntimeException(
                    'Saldo fisik dan riwayat transaksi masih berbeda. Koreksi dihentikan agar stok tidak salah hitung.'
                );
            }

            $pdo->prepare(
                "UPDATE failed_stock_movements
                 SET voided_at = NOW(), voided_by = ?, void_reason = ?
                 WHERE id = ? AND voided_at IS NULL"
            )->execute([(int)$_SESSION['user_id'], $reason, $movementId]);

            if (preg_match('/^FAILED-PROD-(\d+)$/', (string)$movement['reference'], $matches)) {
                $reportId = (int)$matches[1];
                $pdo->prepare(
                    "UPDATE production_reports
                     SET accepted_failed_quantity = 0,
                         verification_note = CONCAT(
                            COALESCE(verification_note, ''),
                            CASE WHEN COALESCE(verification_note, '') = '' THEN '' ELSE ' | ' END,
                            'Koreksi barang gagal oleh Owner: ',
                            ?
                         )
                     WHERE id = ?"
                )->execute([$reason, $reportId]);
            }

            $pdo->commit();
            flash(
                'Penerimaan barang gagal sebanyak ' . number_format((int)$movement['quantity']) .
                ' PCS berhasil dibatalkan melalui koreksi. Jejak transaksi tetap tersimpan.',
                'success'
            );
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash(friendly_error_message($e), 'error');
        }

        redirect('failed_stock.php');
    }

    $productId = (int)($_POST['product_id'] ?? 0);
    $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
    $operation = strtoupper(trim((string)($_POST['operation'] ?? '')));
    $note = trim((string)($_POST['note'] ?? ''));

    try {
        if ($productId < 1 || $quantity === false || $quantity < 1) {
            throw new RuntimeException('Pilih jenis paving dan isi jumlah PCS dengan benar.');
        }
        if (!in_array($operation, ['SALE', 'DISPOSE', 'ADJUST_IN', 'ADJUST_OUT'], true)) {
            throw new RuntimeException('Pilih jenis transaksi barang gagal.');
        }
        if ($note === '') {
            throw new RuntimeException('Keterangan wajib diisi agar riwayat barang gagal jelas.');
        }

        $pdo->beginTransaction();

        $productStmt = $pdo->prepare("SELECT id FROM products WHERE id = ? FOR UPDATE");
        $productStmt->execute([$productId]);
        if (!$productStmt->fetchColumn()) {
            throw new RuntimeException('Jenis paving tidak ditemukan.');
        }

        $current = ensure_failed_stock_row($pdo, $productId);
        $isIncrease = $operation === 'ADJUST_IN';
        if (!$isIncrease && $quantity > $current) {
            throw new RuntimeException(
                'Jumlah yang akan dikeluarkan melebihi stok barang gagal. Stok tersedia saat ini ' .
                number_format($current) . ' PCS.'
            );
        }

        $newBalance = $isIncrease ? $current + $quantity : $current - $quantity;
        $reference = 'FAILED-' . $operation . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));

        $pdo->prepare("UPDATE failed_stocks SET quantity = ? WHERE product_id = ?")
            ->execute([$newBalance, $productId]);

        $pdo->prepare(
            "INSERT INTO failed_stock_movements
                (product_id, movement_type, quantity, balance_after, reference, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $productId,
            $operation,
            $quantity,
            $newBalance,
            $reference,
            $note,
            (int)$_SESSION['user_id']
        ]);

        $pdo->commit();

        flash(
            ([
                'SALE' => 'Penjualan barang kualitas rendah',
                'DISPOSE' => 'Pengeluaran barang gagal untuk dimusnahkan',
                'ADJUST_IN' => 'Penambahan saldo barang gagal',
                'ADJUST_OUT' => 'Pengurangan saldo barang gagal'
            ][$operation]) .
            ' berhasil dicatat sebanyak ' . number_format($quantity) .
            ' PCS. Sisa barang gagal ' . number_format($newBalance) . ' PCS.',
            'success'
        );
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash(friendly_error_message($e), 'error');
    }

    redirect('failed_stock.php');
}

$products = $pdo->query(
    "SELECT p.id, p.code, p.name, p.unit, COALESCE(fs.quantity, 0) AS quantity
     FROM products p
     INNER JOIN failed_stocks fs ON fs.product_id = p.id
     WHERE fs.quantity > 0 OR EXISTS (SELECT 1 FROM failed_stock_movements fm WHERE fm.product_id=p.id AND fm.voided_at IS NULL)
     ORDER BY p.name"
)->fetchAll(PDO::FETCH_ASSOC);

$summary = $pdo->query(
    "SELECT
        COALESCE(SUM(CASE
            WHEN movement_type = 'IN' AND reference LIKE 'FAILED-PROD-%'
            THEN quantity ELSE 0 END), 0) AS received_production,
        COALESCE(SUM(CASE
            WHEN movement_type = 'IN' AND reference LIKE 'INSPECTION-%'
            THEN quantity ELSE 0 END), 0) AS received_inspection,
        COALESCE(SUM(CASE
            WHEN movement_type = 'IN'
             AND reference NOT LIKE 'FAILED-PROD-%'
             AND reference NOT LIKE 'INSPECTION-%'
            THEN quantity ELSE 0 END), 0) AS received_other,
        COALESCE(SUM(CASE WHEN movement_type = 'SALE' THEN quantity ELSE 0 END), 0) AS sold,
        COALESCE(SUM(CASE WHEN movement_type = 'DISPOSE' THEN quantity ELSE 0 END), 0) AS disposed,
        COALESCE(SUM(CASE WHEN movement_type = 'ADJUST_IN' THEN quantity ELSE 0 END), 0) AS adjustment_in,
        COALESCE(SUM(CASE WHEN movement_type = 'ADJUST_OUT' THEN quantity ELSE 0 END), 0) AS adjustment_out
     FROM failed_stock_movements
     WHERE voided_at IS NULL"
)->fetch(PDO::FETCH_ASSOC);

$totalAvailable = array_sum(array_map(static fn($row) => (int)$row['quantity'], $products));
$totalProductsWithFailed = count(array_filter($products, static fn($row) => (int)$row['quantity'] > 0));

// Rekonsiliasi saldo: semua sumber masuk dikurangi semua pengeluaran.
$calculatedBalance = (int)$summary['received_production']
    + (int)$summary['received_inspection']
    + (int)$summary['received_other']
    + (int)$summary['adjustment_in']
    - (int)$summary['sold']
    - (int)$summary['disposed']
    - (int)$summary['adjustment_out'];
$balanceDifference = $totalAvailable - $calculatedBalance;
$totalReceived = (int)$summary['received_production']
    + (int)$summary['received_inspection']
    + (int)$summary['received_other']
    + (int)$summary['adjustment_in'];
$totalIssued = (int)$summary['sold']
    + (int)$summary['disposed']
    + (int)$summary['adjustment_out'];


$history = $pdo->query(
    "SELECT fm.*, p.code, p.name, u.username
     FROM failed_stock_movements fm
     JOIN products p ON p.id = fm.product_id
     JOIN users u ON u.id = fm.created_by
     ORDER BY fm.created_at DESC, fm.id DESC
     LIMIT 300"
)->fetchAll(PDO::FETCH_ASSOC);

// Pengajuan pemeriksaan fisik Gudang ditampilkan kepada Owner di halaman ini.
// Status pending belum menambah saldo barang gagal sampai disetujui Owner.
$pendingInspections = $pdo->query(
    "SELECT si.id, si.inspection_date, si.damaged_quantity, si.notes, si.created_at,
            p.code, p.name, u.username AS creator_name
     FROM stock_inspections si
     JOIN products p ON p.id = si.product_id
     JOIN users u ON u.id = si.created_by
     WHERE si.status = 'pending'
     ORDER BY si.created_at DESC, si.id DESC"
)->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Kelola Stok Paving Gagal';
require 'includes/header.php';
?>
<div class="page-title">
    <div>
        <h1>Kelola Stok Paving Gagal</h1>
        <p>Kelola barang gagal dari laporan Produksi maupun hasil pemeriksaan fisik Gudang. Barang gagal selalu dipisahkan dari stok siap jual.</p>
    </div>
</div>

<section class="panel" id="laporan-pemeriksaan-fisik">
    <div style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;">
        <div>
            <h2 style="margin-bottom:4px;">Laporan Pemeriksaan Fisik dari Gudang</h2>
            <p class="hint" style="margin:0;">Laporan yang sudah dikirim Gudang dan menunggu keputusan Owner. Laporan ini belum dihitung sebagai saldo barang gagal sampai disetujui.</p>
        </div>
        <span class="badge <?= count($pendingInspections) > 0 ? 'warning' : 'success' ?>">
            <?= number_format(count($pendingInspections)) ?> menunggu persetujuan
        </span>
    </div>
    <div class="table-wrap" style="margin-top:14px;">
        <table>
            <thead>
                <tr><th>Tanggal</th><th>Kode Produk</th><th>Nama Produk</th><th>Jumlah Rusak</th><th>Keterangan Gudang</th><th>Dikirim oleh</th><th>Aksi</th></tr>
            </thead>
            <tbody>
            <?php if (!$pendingInspections): ?>
                <tr><td colspan="7">Belum ada laporan pemeriksaan fisik yang menunggu persetujuan.</td></tr>
            <?php else: foreach ($pendingInspections as $inspection): ?>
                <tr>
                    <td><?= e(date('d/m/Y', strtotime($inspection['inspection_date']))) ?></td>
                    <td><?= e($inspection['code']) ?></td>
                    <td><?= e($inspection['name']) ?></td>
                    <td><strong><?= number_format((int)$inspection['damaged_quantity']) ?> PCS</strong></td>
                    <td><?= e($inspection['notes'] ?: '-') ?></td>
                    <td><?= e($inspection['creator_name']) ?></td>
                    <td><a class="btn primary" href="stock_inspections.php#pending-inspections">Tinjau &amp; Proses</a></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="stats failed-stock-summary">
    <article class="stat">
        <small>Stok barang gagal tersisa</small>
        <strong><?= number_format($totalAvailable) ?> PCS</strong>
        <span>Jumlah yang masih tersedia saat ini</span>
    </article>
    <article class="stat">
        <small>Total barang masuk</small>
        <strong><?= number_format($totalReceived) ?> PCS</strong>
        <span>Produksi, pemeriksaan fisik, dan penyesuaian masuk</span>
    </article>
    <article class="stat">
        <small>Total barang keluar</small>
        <strong><?= number_format($totalIssued) ?> PCS</strong>
        <span><?= number_format((int)$summary['sold']) ?> terjual · <?= number_format((int)$summary['disposed']) ?> dimusnahkan · <?= number_format((int)$summary['adjustment_out']) ?> koreksi keluar</span>
    </article>
    <article class="stat">
        <small>Rincian saldo</small>
        <strong><?= number_format($totalReceived) ?> − <?= number_format($totalIssued) ?></strong>
        <span><?= number_format($totalAvailable) ?> PCS masih tersedia</span>
    </article>
</section>
<div class="alert info failed-stock-equation">
    <strong>Perhitungan stok:</strong>
    <?= number_format($totalReceived) ?> PCS masuk −
    <?= number_format((int)$summary['sold']) ?> PCS terjual −
    <?= number_format((int)$summary['disposed']) ?> PCS dimusnahkan −
    <?= number_format((int)$summary['adjustment_out']) ?> PCS koreksi keluar =
    <strong><?= number_format($totalAvailable) ?> PCS tersisa.</strong>
    <br><small>Jumlah tersisa adalah saldo akhir, bukan total barang yang pernah masuk.</small>
</div>

<section class="panel">
    <h2>Rekonsiliasi Saldo Barang Gagal</h2>
    <p class="hint">Saldo dihitung dari penerimaan Produksi, temuan pemeriksaan fisik, penyesuaian, penjualan, dan pemusnahan. Angka penerimaan Produksi tidak mencakup temuan pemeriksaan fisik.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Uraian</th><th>Jumlah</th></tr></thead>
            <tbody>
                <tr><td>Diterima dari Produksi</td><td><?= number_format((int)$summary['received_production']) ?> PCS</td></tr>
                <tr><td>Ditemukan saat pemeriksaan fisik</td><td><?= number_format((int)$summary['received_inspection']) ?> PCS</td></tr>
                <tr><td>Penerimaan lain / riwayat lama</td><td><?= number_format((int)$summary['received_other']) ?> PCS</td></tr>
                <tr><td>Penyesuaian masuk</td><td><?= number_format((int)$summary['adjustment_in']) ?> PCS</td></tr>
                <tr><td>Dikurangi penjualan</td><td><?= number_format((int)$summary['sold']) ?> PCS</td></tr>
                <tr><td>Dikurangi pemusnahan</td><td><?= number_format((int)$summary['disposed']) ?> PCS</td></tr>
                <tr><td>Dikurangi penyesuaian keluar</td><td><?= number_format((int)$summary['adjustment_out']) ?> PCS</td></tr>
                <tr><th>Saldo berdasarkan riwayat</th><th><?= number_format($calculatedBalance) ?> PCS</th></tr>
                <tr><th>Saldo saat ini</th><th><?= number_format($totalAvailable) ?> PCS</th></tr>
            </tbody>
        </table>
    </div>
    <?php if ($balanceDifference !== 0): ?>
        <div class="alert warning" style="margin-top:12px;">
            Ada selisih <?= number_format(abs($balanceDifference)) ?> PCS antara saldo saat ini dan hasil penjumlahan riwayat transaksi.
            Selisih positif dapat berasal dari saldo awal sebelum pencatatan digital; selisih negatif perlu ditelusuri dari riwayat transaksi.
            Sistem tidak mengubah saldo otomatis.
        </div>
    <?php else: ?>
        <div class="alert success" style="margin-top:12px;">Saldo barang gagal sudah sesuai dengan seluruh riwayat transaksi.</div>
    <?php endif; ?>
</section>

<section class="panel">
    <h2>Rekap Keseluruhan Barang Gagal</h2>
    <p class="hint">Rekap menggabungkan seluruh jenis paving, bukan hanya transaksi satu jenis. Stok tersedia adalah jumlah yang masih ada secara fisik menurut catatan sistem.</p>
    <div class="table-wrap failed-stock-recap-wrap">
        <table class="failed-stock-recap-table no-card-layout">
            <colgroup>
                <col style="width:24%">
                <col style="width:22%">
                <col style="width:22%">
                <col style="width:12%">
                <col style="width:20%">
            </colgroup>
            <thead><tr><th>Kode</th><th>Jenis Paving</th><th>Barang Gagal Tersedia</th><th>Satuan</th><th>Kondisi</th></tr></thead>
            <tbody>
            <?php if (!$products): ?>
                <tr><td colspan="5">Belum ada data produk.</td></tr>
            <?php else: foreach ($products as $p): ?>
                <tr>
                    <td><strong><?= e($p['code']) ?></strong></td>
                    <td><?= e($p['name']) ?></td>
                    <td><strong><?= number_format((int)$p['quantity']) ?></strong></td>
                    <td><?= e(strtoupper($p['unit'])) ?></td>
                    <td><?= (int)$p['quantity'] > 0 ? 'Tersedia' : 'Kosong' ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
            <tfoot><tr><th colspan="2">TOTAL SEMUA JENIS</th><th><?= number_format($totalAvailable) ?></th><th>PCS</th><th><?= number_format($totalProductsWithFailed) ?> jenis memiliki stok</th></tr></tfoot>
        </table>
    </div>
</section>

<section class="panel">
    <h2>Catat Pengelolaan Barang Gagal</h2>
    <p>Gunakan formulir ini setelah barang gagal sudah diperiksa dan disetujui Gudang. Harga jual tidak perlu dimasukkan; sistem hanya mencatat jumlah PCS. Pilihan koreksi saldo hanya digunakan Owner setelah menghitung fisik, misalnya untuk mencatat stok gagal lama sebelum fitur ini diterapkan.</p>
    <form method="post">
        <?php csrf_field(); ?>
        <div class="formgrid">
            <label>Jenis paving
                <select name="product_id" required>
                    <option value="">-- Pilih jenis paving --</option>
                    <?php foreach ($products as $p): ?>
                        <option value="<?= (int)$p['id'] ?>">
                            <?= e($p['code'] . ' - ' . $p['name'] . ' (tersedia ' . number_format((int)$p['quantity']) . ' PCS)') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Jenis pengelolaan
                <select name="operation" required>
                    <option value="SALE">Dijual sebagai barang kualitas rendah</option>
                    <option value="DISPOSE">Dibuang / dimusnahkan</option>
                    <option value="ADJUST_IN">Tambah saldo barang gagal (stok lama / koreksi hasil hitung fisik)</option>
                    <option value="ADJUST_OUT">Kurangi saldo barang gagal (koreksi hasil hitung fisik)</option>
                </select>
            </label>
            <label>Jumlah yang dikeluarkan (PCS)
                <input type="number" name="quantity" min="1" step="1" required placeholder="Contoh: 25">
            </label>
        </div>
        <label>Keterangan
            <textarea name="note" required placeholder="Contoh: Dijual dengan harga khusus kepada pembeli lokal / rusak berat dan dimusnahkan."></textarea>
        </label>
        <button type="submit" class="btn primary">Simpan Pengelolaan Barang Gagal</button>
    </form>
</section>

<section class="panel">
    <h2>Riwayat Barang Gagal</h2>
    <p class="hint">Seluruh barang gagal yang diterima, dijual, atau dimusnahkan tercatat di sini. Jika penerimaan dari laporan Produksi ternyata salah input atau duplikat, Owner dapat membatalkannya dengan alasan yang jelas. Riwayat tidak dihapus.</p>
    <div class="table-wrap failed-history-wrap">
        <table class="workflow-card-table failed-history-table">
            <thead><tr><th>Waktu</th><th>Kode</th><th>Jenis Paving</th><th>Aktivitas</th><th>Jumlah</th><th>Sisa Barang Gagal</th><th>Keterangan</th><th>Petugas</th><th>Aksi</th></tr></thead>
            <tbody>
            <?php if (!$history): ?>
                <tr><td colspan="9">Belum ada riwayat barang gagal.</td></tr>
            <?php else: foreach ($history as $h): ?>
                <tr>
                    <td><?= e(date('d/m/Y H:i', strtotime($h['created_at']))) ?></td>
                    <td><?= e($h['code']) ?></td>
                    <td><?= e($h['name']) ?></td>
                    <td>
                        <?php if (!empty($h['voided_at'])): ?>
                            <strong style="color:#b91c1c;">Penerimaan Produksi dibatalkan</strong>
                        <?php else: ?>
                            <?= e(strpos((string)$h['reference'], 'INSPECTION-') === 0 ? 'Barang rusak dari pemeriksaan fisik Gudang' : failed_movement_label($h['movement_type'])) ?>
                        <?php endif; ?>
                    </td>
                    <td><?= number_format((int)$h['quantity']) ?> PCS</td>
                    <td><?= number_format((int)$h['balance_after']) ?> PCS</td>
                    <td>
                        <?= e($h['void_reason'] ?: ($h['note'] ?: '-')) ?>
                        <?php if (!empty($h['voided_at'])): ?>
                            <small style="display:block;color:#b91c1c;">Dibatalkan <?= e(date('d/m/Y H:i', strtotime($h['voided_at']))) ?></small>
                        <?php endif; ?>
                    </td>
                    <td><?= e($h['username']) ?></td>
                    <td>
                        <?php if (
                            empty($h['voided_at']) &&
                            $h['movement_type'] === 'IN' &&
                            strpos((string)$h['reference'], 'FAILED-PROD-') === 0
                        ): ?>
                            <form method="post" onsubmit="return confirm('Batalkan penerimaan barang gagal ini? Tindakan akan dicatat dalam riwayat.');" style="min-width:190px;">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="action" value="void_production_receipt">
                                <input type="hidden" name="movement_id" value="<?= (int)$h['id'] ?>">
                                <input type="text" name="void_reason" placeholder="Alasan koreksi" required style="margin-bottom:6px;">
                                <button type="submit" class="btn small danger">Koreksi penerimaan</button>
                            </form>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php require 'includes/footer.php'; ?>
