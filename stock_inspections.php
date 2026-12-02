<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/stock_helpers.php';
require_once 'includes/failed_stock_helpers.php';

require_role('warehouse', 'owner');
ensure_failed_stock_schema($pdo);
ensure_stock_inspection_schema($pdo);

$isOwner = in_array(role(), ['owner', 'superadmin'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    try {
        if ($isOwner && in_array($action, ['submit'], true)) {
            throw new RuntimeException('Owner mengelola persetujuan pemeriksaan. Pengajuan pemeriksaan dilakukan oleh Gudang.');
        }
        if (!$isOwner && !in_array($action, ['submit', 'resubmit'], true)) {
            throw new RuntimeException('Gudang hanya dapat mengirim hasil pemeriksaan untuk ditinjau Owner.');
        }

        if ($action === 'resubmit' && !$isOwner) {
            $id = (int)($_POST['id'] ?? 0);
            $productId = (int)($_POST['product_id'] ?? 0);
            $quantity = filter_var($_POST['damaged_quantity'] ?? null, FILTER_VALIDATE_INT);
            $date = trim((string)($_POST['inspection_date'] ?? ''));
            $note = trim((string)($_POST['notes'] ?? ''));

            if ($id < 1 || $productId < 1 || $quantity === false || $quantity < 1) {
                throw new RuntimeException('Periksa kembali produk dan jumlah barang rusak. Jumlah minimal 1 PCS.');
            }
            $dateObj = DateTime::createFromFormat('Y-m-d', $date);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
                throw new RuntimeException('Tanggal pemeriksaan tidak valid.');
            }
            if ($note === '') {
                throw new RuntimeException('Keterangan kondisi barang wajib diisi.');
            }

            $productCheck = $pdo->prepare("SELECT id FROM products WHERE id = ? AND is_active = 1");
            $productCheck->execute([$productId]);
            if (!$productCheck->fetchColumn()) {
                throw new RuntimeException('Jenis paving tidak ditemukan atau sedang nonaktif.');
            }

            $pdo->beginTransaction();
            $lock = $pdo->prepare("SELECT id FROM stock_inspections WHERE id = ? AND status = 'returned' FOR UPDATE");
            $lock->execute([$id]);
            if (!$lock->fetchColumn()) {
                throw new RuntimeException('Laporan tidak ditemukan atau sudah dikirim ulang sebelumnya.');
            }

            $update = $pdo->prepare(
                "UPDATE stock_inspections
                 SET product_id = ?, inspection_date = ?, damaged_quantity = ?, notes = ?,
                     status = 'pending', actual_damaged_quantity = NULL,
                     verified_by = NULL, verified_at = NULL, verification_note = NULL
                 WHERE id = ? AND status = 'returned'"
            );
            $update->execute([$productId, $date, $quantity, $note, $id]);
            $pdo->commit();
            flash('Laporan berhasil diperbaiki dan dikirim ulang kepada Owner untuk diperiksa.', 'success');
        } elseif ($action === 'submit') {
            $productId = (int)($_POST['product_id'] ?? 0);
            $quantity = filter_var($_POST['damaged_quantity'] ?? null, FILTER_VALIDATE_INT);
            $date = trim((string)($_POST['inspection_date'] ?? date('Y-m-d')));
            $note = trim((string)($_POST['notes'] ?? ''));

            if ($productId < 1 || $quantity === false || $quantity < 1) {
                throw new RuntimeException('Pilih jenis paving dan isi jumlah barang rusak minimal 1 PCS.');
            }
            $dateObj = DateTime::createFromFormat('Y-m-d', $date);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $date) {
                throw new RuntimeException('Tanggal pemeriksaan tidak valid.');
            }
            if ($note === '') {
                throw new RuntimeException('Tuliskan keterangan kondisi barang yang ditemukan.');
            }

            $check = $pdo->prepare("SELECT id FROM products WHERE id = ? AND is_active = 1");
            $check->execute([$productId]);
            if (!$check->fetchColumn()) {
                throw new RuntimeException('Jenis paving tidak ditemukan atau sedang nonaktif.');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO stock_inspections
                    (product_id, inspection_date, damaged_quantity, notes, status, created_by)
                 VALUES (?, ?, ?, ?, 'pending', ?)"
            );
            $stmt->execute([$productId, $date, $quantity, $note, (int)$_SESSION['user_id']]);
            flash('Hasil pemeriksaan fisik berhasil dikirim kepada Owner untuk diperiksa dan disetujui.', 'success');
        } elseif ($isOwner && in_array($action, ['approve', 'return'], true)) {
            $id = (int)($_POST['id'] ?? 0);
            $verificationNote = trim((string)($_POST['verification_note'] ?? ''));
            if ($id < 1) {
                throw new RuntimeException('Data pemeriksaan tidak ditemukan.');
            }
            if ($action === 'return' && $verificationNote === '') {
                throw new RuntimeException('Tuliskan alasan pengembalian agar Gudang dapat memperbaiki laporan.');
            }

            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT * FROM stock_inspections WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $inspection = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$inspection || $inspection['status'] !== 'pending') {
                throw new RuntimeException('Pemeriksaan ini sudah diproses atau tidak ditemukan.');
            }

            if ($action === 'return') {
                $pdo->prepare(
                    "UPDATE stock_inspections
                     SET status = 'returned', verified_by = ?, verified_at = NOW(), verification_note = ?
                     WHERE id = ? AND status = 'pending'"
                )->execute([(int)$_SESSION['user_id'], $verificationNote, $id]);
                $pdo->commit();
                flash('Laporan pemeriksaan dikembalikan kepada Gudang untuk diperbaiki.', 'warning');
            } else {
                $actual = filter_var($_POST['actual_damaged_quantity'] ?? $inspection['damaged_quantity'], FILTER_VALIDATE_INT);
                if ($actual === false || $actual < 1) {
                    throw new RuntimeException('Jumlah barang rusak yang disetujui harus minimal 1 PCS.');
                }

                // Kunci saldo barang baik. Jumlah yang dipindahkan tidak boleh melebihi stok tersedia.
                $normalBalance = ensure_stock_row($pdo, (int)$inspection['product_id']);
                if ($actual > $normalBalance) {
                    throw new RuntimeException(
                        'Jumlah barang rusak yang disetujui melebihi stok baik tersedia (' .
                        number_format($normalBalance) . ' PCS). Periksa kembali hasil hitung fisik.'
                    );
                }

                $failedBalance = ensure_failed_stock_row($pdo, (int)$inspection['product_id']);
                $newNormal = $normalBalance - $actual;
                $newFailed = $failedBalance + $actual;
                $ref = 'INSPECTION-' . $id;

                $dupe = $pdo->prepare(
                    "SELECT id FROM stock_movements WHERE reference = ? AND movement_type = 'OUT' LIMIT 1 FOR UPDATE"
                );
                $dupe->execute([$ref]);
                if ($dupe->fetchColumn()) {
                    throw new RuntimeException('Pemeriksaan ini sudah pernah memindahkan stok. Tidak ada perubahan stok kedua.');
                }

                $pdo->prepare("UPDATE stocks SET quantity = ? WHERE product_id = ?")
                    ->execute([$newNormal, (int)$inspection['product_id']]);
                $pdo->prepare(
                    "INSERT INTO stock_movements
                        (product_id, movement_type, quantity, balance_after, reference, note, created_by)
                     VALUES (?, 'OUT', ?, ?, ?, ?, ?)"
                )->execute([
                    (int)$inspection['product_id'], $actual, $newNormal, $ref,
                    'Perpindahan stok baik menjadi stok gagal berdasarkan pemeriksaan fisik Gudang.',
                    (int)$_SESSION['user_id']
                ]);

                $pdo->prepare("UPDATE failed_stocks SET quantity = ? WHERE product_id = ?")
                    ->execute([$newFailed, (int)$inspection['product_id']]);
                $pdo->prepare(
                    "INSERT INTO failed_stock_movements
                        (product_id, movement_type, quantity, balance_after, reference, note, created_by)
                     VALUES (?, 'IN', ?, ?, ?, ?, ?)"
                )->execute([
                    (int)$inspection['product_id'], $actual, $newFailed, $ref,
                    'Barang dipindahkan dari stok baik setelah pemeriksaan fisik Gudang disetujui Owner.',
                    (int)$_SESSION['user_id']
                ]);

                $pdo->prepare(
                    "UPDATE stock_inspections
                     SET status = 'approved', actual_damaged_quantity = ?, verified_by = ?,
                         verified_at = NOW(), verification_note = ?
                     WHERE id = ? AND status = 'pending'"
                )->execute([$actual, (int)$_SESSION['user_id'], $verificationNote, $id]);

                $pdo->commit();
                flash(
                    'Pemeriksaan disetujui. ' . number_format($actual) .
                    ' PCS dipindahkan dari stok baik ke stok gagal. Stok baik tersisa ' .
                    number_format($newNormal) . ' PCS.',
                    'success'
                );
            }
        } else {
            throw new RuntimeException('Pilihan tindakan tidak dikenali.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash(friendly_error_message($e), 'error');
    }

    redirect('stock_inspections.php');
}

$products = $pdo->query(
    "SELECT p.id, p.code, p.name, p.unit, COALESCE(s.quantity, 0) AS good_quantity,
            COALESCE(fs.quantity, 0) AS failed_quantity
     FROM products p
     LEFT JOIN stocks s ON s.product_id = p.id
     LEFT JOIN failed_stocks fs ON fs.product_id = p.id
     WHERE p.is_active = 1
     ORDER BY p.name"
)->fetchAll(PDO::FETCH_ASSOC);

$pendingCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_inspections WHERE status = 'pending'")->fetchColumn();
$approvedCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_inspections WHERE status = 'approved'")->fetchColumn();

$history = $pdo->query(
    "SELECT si.*, p.code, p.name, uc.username AS creator_name, uv.username AS verifier_name
     FROM stock_inspections si
     JOIN products p ON p.id = si.product_id
     JOIN users uc ON uc.id = si.created_by
     LEFT JOIN users uv ON uv.id = si.verified_by
     ORDER BY si.created_at DESC, si.id DESC
     LIMIT 300"
)->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Pemeriksaan Fisik Stok';
require 'includes/header.php';
?>
<div class="page-title">
    <div>
        <h1>Pemeriksaan Fisik &amp; Pemeliharaan Stok</h1>
        <p>Catat paving yang ditemukan rusak saat pemeriksaan gudang. Stok baru dipindahkan setelah Owner menyetujui laporan.</p>
    </div>
</div>

<section class="stats">
    <article class="stat"><small>Menunggu persetujuan Owner</small><strong><?= number_format($pendingCount) ?></strong><span>Laporan pemeriksaan</span></article>
    <article class="stat"><small>Pemeriksaan disetujui</small><strong><?= number_format($approvedCount) ?></strong><span>Riwayat perpindahan stok</span></article>
    <article class="stat"><small>Total stok baik semua produk</small><strong><?= number_format(array_sum(array_map(static fn($p) => (int)$p['good_quantity'], $products))) ?></strong><span>PCS saat ini</span></article>
    <article class="stat"><small>Total stok gagal semua produk</small><strong><?= number_format(array_sum(array_map(static fn($p) => (int)$p['failed_quantity'], $products))) ?></strong><span>PCS saat ini</span></article>
</section>

<?php if (!$isOwner): ?>
<section class="panel">
    <h2>Kirim Hasil Pemeriksaan Fisik</h2>
    <p class="hint">Gunakan saat pemeriksaan rutin bulanan atau ketika Gudang menemukan paving yang sebelumnya baik tetapi kemudian rusak. Isi hanya jumlah yang ditemukan rusak. Pengiriman laporan belum mengurangi stok; perubahan dilakukan setelah Owner menyetujui.</p>
    <form method="post">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" value="submit">
        <div class="formgrid">
            <label>Tanggal pemeriksaan
                <input type="date" name="inspection_date" value="<?= e(date('Y-m-d')) ?>" required>
            </label>
            <label>Jenis paving
                <select name="product_id" required>
                    <option value="">-- Pilih jenis paving --</option>
                    <?php foreach ($products as $p): ?>
                    <option value="<?= (int)$p['id'] ?>">
                        <?= e($p['code'] . ' - ' . $p['name'] . ' (stok baik ' . number_format((int)$p['good_quantity']) . ' PCS)') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Jumlah ditemukan rusak (PCS)
                <input type="number" name="damaged_quantity" min="1" step="1" required placeholder="Contoh: 15">
            </label>
        </div>
        <label>Keterangan kondisi barang
            <textarea name="notes" required placeholder="Contoh: Pemeriksaan rutin bulanan. Ditemukan retak saat penataan ulang di area penyimpanan."></textarea>
        </label>
        <button class="btn primary" type="submit">Kirim Pemeriksaan ke Owner</button>
    </form>
</section>
<?php endif; ?>

<?php if (!$isOwner): ?>
<?php $returnedInspections = array_values(array_filter($history, static fn($h) => $h['status'] === 'returned')); ?>
<?php if ($returnedInspections): ?>
<section class="panel inspection-return-panel" id="returned-inspections">
    <div class="inspection-section-heading">
        <div>
            <h2>Laporan Perlu Diperbaiki</h2>
            <p class="hint">Owner mengembalikan laporan berikut. Baca alasannya, perbaiki data, lalu kirim ulang untuk pemeriksaan.</p>
        </div>
        <span class="inspection-count"><?= count($returnedInspections) ?> laporan</span>
    </div>
    <div class="inspection-return-list">
        <?php foreach ($returnedInspections as $returned): ?>
        <article class="inspection-return-card">
            <div class="inspection-return-card-head">
                <div>
                    <strong><?= e($returned['code'] . ' - ' . $returned['name']) ?></strong>
                    <span>Pengajuan <?= e(date('d/m/Y', strtotime($returned['inspection_date']))) ?></span>
                </div>
                <span class="inspection-status-returned">Perlu diperbaiki</span>
            </div>
            <div class="inspection-return-reason">
                <strong>Alasan pengembalian dari Owner</strong>
                <p><?= e($returned['verification_note'] ?: 'Owner belum memberikan alasan pengembalian.') ?></p>
            </div>
            <form method="post" class="inspection-resubmit-form">
                <?php csrf_field(); ?>
                <input type="hidden" name="action" value="resubmit">
                <input type="hidden" name="id" value="<?= (int)$returned['id'] ?>">
                <div class="inspection-edit-grid">
                    <label>Tanggal pemeriksaan
                        <input type="date" name="inspection_date" value="<?= e($returned['inspection_date']) ?>" required>
                    </label>
                    <label>Jenis paving
                        <select name="product_id" required>
                            <?php foreach ($products as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === (int)$returned['product_id'] ? 'selected' : '' ?>>
                                <?= e($p['code'] . ' - ' . $p['name']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Jumlah ditemukan rusak (PCS)
                        <input type="number" name="damaged_quantity" min="1" step="1" value="<?= (int)$returned['damaged_quantity'] ?>" required>
                    </label>
                </div>
                <label>Keterangan kondisi barang
                    <textarea name="notes" rows="2" required><?= e($returned['notes']) ?></textarea>
                </label>
                <button class="btn primary" type="submit">Kirim Ulang untuk Diperiksa</button>
            </form>
        </article>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
<?php endif; ?>

<?php if ($isOwner): ?>
<section class="panel" id="pending-inspections">
    <h2>Laporan Pemeriksaan Menunggu Persetujuan</h2>
    <p class="hint">Periksa laporan dan jumlah fisik. Owner dapat menyetujui jumlah yang sama atau mengubahnya sesuai hasil pemeriksaan ulang. Saat disetujui, jumlah tersebut dipindahkan dari stok baik ke stok gagal.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Tanggal</th><th>Jenis Paving</th><th>Ditemukan Rusak</th><th>Stok Baik Saat Ini</th><th>Keterangan Gudang</th><th>Petugas</th><th>Persetujuan</th></tr></thead>
            <tbody>
            <?php $pending = array_values(array_filter($history, static fn($h) => $h['status'] === 'pending')); ?>
            <?php if (!$pending): ?><tr><td colspan="7">Tidak ada pemeriksaan yang menunggu persetujuan.</td></tr>
            <?php else: foreach ($pending as $h): ?>
            <tr>
                <td><?= e(date('d/m/Y', strtotime($h['inspection_date']))) ?></td>
                <td><?= e($h['code'] . ' - ' . $h['name']) ?></td>
                <td><?= number_format((int)$h['damaged_quantity']) ?> PCS</td>
                <td><?= number_format((int)($products[array_search((int)$h['product_id'], array_column($products, 'id'))]['good_quantity'] ?? 0)) ?> PCS</td>
                <td><?= e($h['notes'] ?: '-') ?></td>
                <td><?= e($h['creator_name']) ?></td>
                <td>
                    <form method="post" class="formgrid">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                        <label>Jumlah disetujui (PCS)
                            <input type="number" name="actual_damaged_quantity" min="1" max="<?= (int)$h['damaged_quantity'] ?>" value="<?= (int)$h['damaged_quantity'] ?>" required>
                        </label>
                        <label>Catatan Owner (opsional untuk setuju)
                            <input name="verification_note" placeholder="Catatan pemeriksaan">
                        </label>
                        <button class="btn primary" name="action" value="approve">Setujui &amp; Pindahkan Stok</button>
                    </form>
                    <form method="post" class="formgrid" style="margin-top:8px">
                        <?php csrf_field(); ?>
                        <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                        <label>Alasan pengembalian
                            <input class="inspection-return-input" name="verification_note" required placeholder="Tulis alasan pengembalian...">
                        </label>
                        <button class="btn" name="action" value="return">Kembalikan ke Gudang</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<section class="panel">
    <h2>Riwayat Pemeriksaan Fisik</h2>
    <p class="hint">Riwayat seluruh laporan, persetujuan, dan pengembalian pemeriksaan.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Tanggal Pemeriksaan</th><th>Produk</th><th>Jumlah Dilaporkan</th><th>Jumlah Disetujui</th><th>Status</th><th>Keterangan Gudang</th><th>Catatan Owner</th><th>Petugas</th></tr></thead>
            <tbody>
            <?php if (!$history): ?><tr><td colspan="8">Belum ada pemeriksaan fisik.</td></tr>
            <?php else: foreach ($history as $h): ?>
            <tr>
                <td><?= e(date('d/m/Y', strtotime($h['inspection_date']))) ?></td>
                <td><?= e($h['code'] . ' - ' . $h['name']) ?></td>
                <td><?= number_format((int)$h['damaged_quantity']) ?> PCS</td>
                <td><?= $h['actual_damaged_quantity'] === null ? '-' : number_format((int)$h['actual_damaged_quantity']) . ' PCS' ?></td>
                <td><?= $h['status'] === 'approved' ? 'Disetujui' : ($h['status'] === 'returned' ? 'Perlu diperbaiki' : 'Menunggu Owner') ?></td>
                <td><?= e($h['notes'] ?: '-') ?></td>
                <td><?= e($h['verification_note'] ?: '-') ?></td>
                <td><?= e($h['creator_name']) ?><?= $h['verifier_name'] ? ' / ' . e($h['verifier_name']) : '' ?></td>
            </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php require 'includes/footer.php'; ?>
