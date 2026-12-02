
<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/stock_helpers.php';

require_role('warehouse', 'owner');
$isOwner = in_array(role(), ['owner', 'superadmin'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isOwner) {
        http_response_code(403);
        exit('Owner hanya dapat memantau stok.');
    }

    verify_csrf();
    $action = $_POST['action'] ?? '';
    $productId = (int)($_POST['product_id'] ?? 0);
    $qty = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);
    $note = trim($_POST['note'] ?? '');

    try {
        if (!in_array($action, ['opening', 'add', 'adjust'], true)) {
            throw new RuntimeException('Jenis transaksi stok tidak dikenal.');
        }

        if ($productId < 1 || $qty === false || $qty < 1) {
            throw new RuntimeException('Pilih produk dan masukkan jumlah minimal 1.');
        }

        if (in_array($action, ['add', 'adjust'], true) && $note === '') {
            throw new RuntimeException('Keterangan wajib diisi.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            "SELECT id, code, name, unit
             FROM products
             WHERE id = ? AND is_active = 1
             FOR UPDATE"
        );
        $stmt->execute([$productId]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            throw new RuntimeException('Produk tidak ditemukan atau belum aktif. Aktifkan produk melalui akun Owner.');
        }

        $balance = ensure_stock_row($pdo, $productId);

        if ($action === 'opening') {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM stock_movements WHERE product_id = ?"
            );
            $stmt->execute([$productId]);
            $hasMovement = (int)$stmt->fetchColumn() > 0;

            if ($hasMovement || $balance > 0) {
                throw new RuntimeException('Stok awal produk ini sudah pernah dicatat. Gunakan form Tambah Stok untuk menambah stok berikutnya.');
            }

            $movementType = 'OPENING';
            $newBalance = $balance + $qty;
            $reference = 'OPENING-PROD-' . $productId;
            $movementNote = $note !== '' ? $note : 'Stok awal hasil pemeriksaan fisik Gudang.';
            $successMessage = 'Stok awal berhasil dicatat.';

        } elseif ($action === 'add') {
            $movementType = 'IN';
            $newBalance = $balance + $qty;
            $reference = 'MANUAL-IN-' . $productId . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(5));
            $movementNote = 'Tambah stok manual: ' . $note;

            $successMessage = 'Stok berhasil ditambahkan sebanyak ' . $qty . ' ' . $product['unit'] . '. Stok sekarang ' . $newBalance . ' ' . $product['unit'] . '.';

        } else {
            $direction = $_POST['direction'] ?? '';

            if (!in_array($direction, ['IN', 'OUT'], true)) {
                throw new RuntimeException('Pilih jenis penyesuaian stok.');
            }

            $movementType = $direction;

            if ($direction === 'IN') {
                $newBalance = $balance + $qty;
                $movementNote = 'Koreksi stok bertambah: ' . $note;
            } else {
                if ($qty > $balance) {
                    throw new RuntimeException('Stok tidak mencukupi. Stok saat ini ' . $balance . ' ' . $product['unit'] . '.');
                }

                $newBalance = $balance - $qty;
                $movementNote = 'Koreksi stok berkurang: ' . $note;
            }

            $reference = 'ADJ-' . $direction . '-' . $productId . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(5));
            $successMessage = 'Penyesuaian stok berhasil disimpan. Stok sekarang ' . $newBalance . ' ' . $product['unit'] . '.';
        }

        $stmt = $pdo->prepare(
            "UPDATE stocks SET quantity = ? WHERE product_id = ?"
        );
        $stmt->execute([$newBalance, $productId]);

        $stmt = $pdo->prepare(
            "INSERT INTO stock_movements
                (product_id, movement_type, quantity, balance_after, reference, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );

        $stmt->execute([
            $productId,
            $movementType,
            $qty,
            $newBalance,
            $reference,
            $movementNote,
            (int)$_SESSION['user_id']
        ]);

        if ($newBalance > $balance) {
            allocate_stock_to_waiting_requests(
                $pdo,
                $productId,
                $newBalance,
                (int)$_SESSION['user_id']
            );
        }

        $pdo->commit();
        flash($successMessage, 'success');

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        flash(friendly_error_message($e), 'error');
    }

    redirect('stock.php');
}

/* Semua produk aktif yang dapat dipilih Gudang. */
$products = $pdo->query(
    "SELECT p.id, p.code, p.name, p.unit, p.size, p.concrete_grade, p.pieces_per_m2, p.pieces_per_m1,
            COALESCE(s.quantity, 0) AS quantity
     FROM products p
     LEFT JOIN stocks s ON s.product_id = p.id
     WHERE p.is_active = 1
     ORDER BY p.name, p.size, p.concrete_grade"
)->fetchAll(PDO::FETCH_ASSOC);

/* Produk yang belum memiliki transaksi hanya untuk stok awal satu kali. */
$openingProducts = $pdo->query(
    "SELECT
         p.id,
         p.code,
         p.name,
         p.unit,
         p.size,
         p.concrete_grade,
         p.pieces_per_m2,
         p.pieces_per_m1,
         COALESCE(s.quantity, 0) AS quantity
     FROM products p
     LEFT JOIN stocks s ON s.product_id = p.id
     WHERE p.is_active = 1
       AND COALESCE(s.quantity, 0) = 0
       AND NOT EXISTS (
           SELECT 1
           FROM stock_movements sm
           WHERE sm.product_id = p.id
       )
     ORDER BY p.name, p.size, p.concrete_grade"
)->fetchAll(PDO::FETCH_ASSOC);

$moves = $pdo->query(
    "SELECT sm.*, p.name, p.code, p.unit, u.username,
            dn.number AS delivery_number,
            pr.production_date AS report_production_date
     FROM stock_movements sm
     JOIN products p ON p.id = sm.product_id
     JOIN users u ON u.id = sm.created_by
     LEFT JOIN delivery_notes dn
       ON sm.reference = CONCAT('SJ-', dn.id)
     LEFT JOIN production_reports pr
       ON sm.reference = CONCAT('PROD-', pr.id)
     ORDER BY sm.id DESC
     LIMIT 300"
)->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Stok';
require 'includes/header.php';
?>

<div class="page-title">
    <div>
        <h1>Stok & Riwayat</h1>
        <p>
            <?= $isOwner
                ? 'Monitoring stok dan seluruh pergerakan persediaan.'
                : 'Kelola stok awal, penambahan stok berulang, dan riwayat persediaan.' ?>
        </p>
    </div>
</div>

<?php if (!$isOwner): ?>

<section class="panel">
    <h2>1. Input Stok Awal</h2>

    <p class="hint">
        Hanya untuk mencatat jumlah stok fisik pertama kali pada produk
        yang belum memiliki transaksi stok. Setelah itu gunakan Tambah Stok.
    </p>

    <form method="post">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" value="opening">

        <div class="formgrid">
            <label>Pilih Produk
                <select name="product_id" required <?= !$openingProducts ? 'disabled' : '' ?>>
                    <option value="">-- Pilih Produk --</option>

                    <?php foreach ($openingProducts as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"
                        data-balance="<?= (int)$p['quantity'] ?>"
                        data-m2="<?= e($p['pieces_per_m2'] ?? '') ?>"
                        data-m1="<?= e($p['pieces_per_m1'] ?? '') ?>">
                        <?= e($p['code'].' - '.$p['name'].' ('.$p['unit'].')') ?>
                    </option>
                    <?php endforeach; ?>
                </select>

                <?php if (!$openingProducts): ?>
                    <small class="hint">
                        Semua produk aktif sudah memiliki stok atau riwayat transaksi.
                        Untuk menambah jumlah, gunakan form Tambah Stok di bawah.
                    </small>
                <?php endif; ?>
            </label>

            <label>Jumlah Stok Awal
                <input type="number" name="quantity" min="1" step="1"
                    required <?= !$openingProducts ? 'disabled' : '' ?>>
            </label>
        </div>

        <div class="stock-conversion-preview hint" aria-live="polite">
            Pilih produk dan masukkan jumlah untuk melihat estimasi stok.
        </div>

        <label>Keterangan
            <textarea name="note"
                placeholder="Contoh: Hasil pemeriksaan fisik awal Gudang."></textarea>
        </label>

        <button class="btn primary" type="submit"
            <?= !$openingProducts ? 'disabled' : '' ?>>
            Simpan Stok Awal
        </button>
    </form>
</section>

<section class="panel">
    <h2>2. Tambah Stok</h2>

    <p class="hint">
        <strong>Form ini dapat digunakan berkali-kali.</strong>
        Pilih produk yang sama setiap kali ada stok fisik tambahan.
        Jumlah akan ditambahkan ke stok sebelumnya, bukan menggantikannya.
    </p>

    <form method="post">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" value="add">

        <div class="formgrid">
            <label>Pilih Produk
                <select name="product_id" required <?= !$products ? 'disabled' : '' ?>>
                    <option value="">-- Pilih Produk --</option>

                    <?php foreach ($products as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"
                        data-balance="<?= (int)$p['quantity'] ?>"
                        data-m2="<?= e($p['pieces_per_m2'] ?? '') ?>"
                        data-m1="<?= e($p['pieces_per_m1'] ?? '') ?>">
                        <?= e($p['code'].' - '.$p['name'].' | Stok: '.$p['quantity'].' '.$p['unit']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>Jumlah Stok Masuk
                <input type="number" name="quantity" min="1" step="1"
                    required <?= !$products ? 'disabled' : '' ?>>
            </label>
        </div>

        <div class="stock-conversion-preview hint" aria-live="polite">
            Pilih produk dan masukkan jumlah untuk melihat estimasi stok setelah penambahan.
        </div>

        <label>Keterangan / Referensi
            <textarea name="note" required
                placeholder="Contoh: Tambahan stok hasil produksi tanggal 08/11/2026 atau penerimaan barang fisik."></textarea>
        </label>

        <button class="btn primary" type="submit"
            <?= !$products ? 'disabled' : '' ?>>
            Tambah Stok
        </button>

        <?php if (!$products): ?>
            <p class="hint">
                Belum ada produk aktif. Owner perlu menambahkan dan mengaktifkan produk terlebih dahulu.
            </p>
        <?php endif; ?>
    </form>
</section>

<section class="panel">
    <h2>3. Penyesuaian Stok Fisik</h2>

    <p class="hint">
        Gunakan hanya untuk koreksi selisih hasil stock opname,
        bukan untuk mencatat hasil produksi reguler.
    </p>

    <form method="post">
        <?php csrf_field(); ?>
        <input type="hidden" name="action" value="adjust">

        <div class="formgrid">
            <label>Pilih Produk
                <select name="product_id" required>
                    <option value="">-- Pilih Produk --</option>

                    <?php foreach ($products as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"
                        data-balance="<?= (int)$p['quantity'] ?>"
                        data-m2="<?= e($p['pieces_per_m2'] ?? '') ?>"
                        data-m1="<?= e($p['pieces_per_m1'] ?? '') ?>">
                        <?= e($p['code'].' - '.$p['name'].' ('.$p['quantity'].' '.$p['unit'].')') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label>Jenis Koreksi
                <select name="direction" required>
                    <option value="">-- Pilih --</option>
                    <option value="IN">Koreksi bertambah</option>
                    <option value="OUT">Koreksi berkurang</option>
                </select>
            </label>

            <label>Jumlah
                <input type="number" name="quantity" min="1" step="1" required>
            </label>
        </div>

        <div class="stock-conversion-preview hint" aria-live="polite">
            Pilih produk, arah koreksi, dan jumlah untuk melihat estimasi stok.
        </div>

        <label>Alasan Koreksi
            <textarea name="note" required
                placeholder="Jelaskan hasil pemeriksaan fisik yang menyebabkan koreksi."></textarea>
        </label>

        <button class="btn" type="submit">Simpan Koreksi Stok</button>
    </form>
</section>

<?php endif; ?>

<section class="panel">
    <h2>4. Stok Saat Ini</h2>

    <div style="overflow-x:auto">
        <table>
            <thead>
                <tr>
                    <th>Kode</th>
                    <th>Produk</th>
                    <th>Stok (PCS)</th>
                    <th>Estimasi Luas (m²)</th>
                    <th>Estimasi Panjang (m¹)</th>
                </tr>
            </thead>

            <tbody>
                <?php foreach ($products as $p): ?>
                <tr>
                    <td><?= e($p['code']) ?></td>
                    <td><?= e($p['name']) ?></td>

                    <td>
                        <?= number_format((int)$p['quantity'], 0, ',', '.') ?> PCS
                    </td>

                    <td>
                        <?= $p['pieces_per_m2'] !== null && (float)$p['pieces_per_m2'] > 0
                            ? format_decimal_compact((int)$p['quantity'] / (float)$p['pieces_per_m2']) . ' m²'
                            : '-' ?>
                    </td>

                    <td>
                        <?= $p['pieces_per_m1'] !== null && (float)$p['pieces_per_m1'] > 0
                            ? format_decimal_compact((int)$p['quantity'] / (float)$p['pieces_per_m1']) . ' m¹'
                            : '-' ?>
                    </td>
                </tr>
                <?php endforeach; ?>

                <?php if (!$products): ?>
                <tr>
                    <td colspan="5">
                        Belum ada produk aktif. Periksa Data Produk melalui akun Owner.
                    </td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="panel">
    <h2>5. Riwayat Pergerakan Stok</h2>

    <p class="hint">
        Setiap stok awal, penambahan manual, penerimaan hasil produksi,
        koreksi, dan pengiriman dicatat sebagai transaksi tersendiri.
    </p>

    <div style="overflow-x:auto">
        <table>
            <thead>
                <tr>
                    <th>Waktu</th>
                    <th>Produk</th>
                    <th>Jenis</th>
                    <th>Jumlah</th>
                    <th>Stok Setelah Transaksi</th>
                    <th>Referensi</th>
                    <th>Keterangan</th>
                    <th>Petugas</th>
                </tr>
            </thead>

            <tbody>
                <?php foreach ($moves as $m): ?>
                <tr>
                    <td><?= e($m['created_at']) ?></td>

                    <td><?= e($m['code'].' - '.$m['name']) ?></td>

                    <td>
                        <?= e(
                            $m['movement_type'] === 'OPENING'
                                ? 'Stok Awal'
                                : ($m['movement_type'] === 'IN'
                                    ? 'Stok Masuk'
                                    : 'Stok Keluar')
                        ) ?>
                    </td>

                    <td>
                        <?= number_format((int)$m['quantity']) . ' ' . e($m['unit']) ?>
                    </td>

                    <td>
                        <?= number_format((int)$m['balance_after']) . ' ' . e($m['unit']) ?>
                    </td>

                    <td>
                        <?= e(friendly_stock_reference($m)) ?>
                    </td>

                    <td><?= e($m['note'] ?? '-') ?></td>

                    <td><?= e($m['username']) ?></td>
                </tr>
                <?php endforeach; ?>

                <?php if (!$moves): ?>
                <tr>
                    <td colspan="8">Belum ada riwayat perubahan stok.</td>
                </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<script>
document.querySelectorAll('form').forEach(function(form) {

    const action = form.querySelector('input[name="action"]');

    if (!action) return;

    const product = form.querySelector('select[name="product_id"]');
    const quantity = form.querySelector('input[name="quantity"]');
    const preview = form.querySelector('.stock-conversion-preview');
    const direction = form.querySelector('select[name="direction"]');

    if (!product || !quantity || !preview) return;

    const fmt = function(value) {
        return Number(value).toLocaleString('id-ID', {
            maximumFractionDigits: 2
        });
    };

    const render = function() {

        const option = product.options[product.selectedIndex];

        const qty = Math.max(
            0,
            parseInt(quantity.value || '0', 10) || 0
        );

        if (!option || !option.value || qty < 1) {
            preview.textContent =
                'Pilih produk dan masukkan jumlah PCS untuk melihat estimasi stok.';
            return;
        }

        const balance = Number(option.dataset.balance || 0);
        const mode = action.value;

        let newBalance = balance + qty;

        if (mode === 'adjust' && direction && direction.value === 'OUT') {
            newBalance = Math.max(0, balance - qty);
        }

        if (mode === 'adjust' && direction && direction.value === 'IN') {
            newBalance = balance + qty;
        }

        const m2 = Number(option.dataset.m2 || 0);
        const m1 = Number(option.dataset.m1 || 0);

        let html =
            '<strong>Perkiraan stok setelah disimpan: ' +
            fmt(newBalance) +
            ' PCS</strong>';

        if (m2 > 0) {
            html +=
                '<br>Estimasi luas: ' +
                fmt(newBalance / m2) +
                ' m² (standar ' +
                fmt(m2) +
                ' PCS/m²)';
        }

        if (m1 > 0) {
            html +=
                '<br>Estimasi panjang: ' +
                fmt(newBalance / m1) +
                ' m¹ (standar ' +
                fmt(m1) +
                ' PCS/m¹)';
        }

        if (m2 <= 0 && m1 <= 0) {
            html +=
                '<br><span>Standar konversi produk belum diatur oleh Owner.</span>';
        }

        if (mode === 'adjust' && direction && !direction.value) {
            html +=
                '<br>Pilih arah koreksi untuk menghitung stok akhir.';
        }

        preview.innerHTML = html;
    };

    product.addEventListener('change', render);
    quantity.addEventListener('input', render);

    if (direction) {
        direction.addEventListener('change', render);
    }
});
</script>

<?php require 'includes/footer.php'; ?>
