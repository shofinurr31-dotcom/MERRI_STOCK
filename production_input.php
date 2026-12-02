<?php
require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/failed_stock_helpers.php';
require_once 'includes/stock_helpers.php';
ensure_production_allocation_schema($pdo);
reconcile_production_request_allocations($pdo);
require_role('production');
ensure_failed_stock_schema($pdo);

$products = $pdo->query(
    "SELECT id, code, name FROM products WHERE is_active = 1 ORDER BY name ASC"
)->fetchAll();

$edit = null;
if (isset($_GET['edit'])) {
    $stmt = $pdo->prepare(
        "SELECT * FROM production_reports WHERE id = ? AND created_by = ? AND status = 'returned'"
    );
    $stmt->execute([(int)$_GET['edit'], (int)$_SESSION['user_id']]);
    $edit = $stmt->fetch();
    if (!$edit) {
        flash('Laporan tidak ditemukan atau sudah tidak memerlukan perbaikan.', 'warning');
        redirect('production.php');
    }
}

$requests = $pdo->query(
    "SELECT pr.id, pr.shortage_quantity, pr.completed_quantity,
            GREATEST(COALESCE(pr.shortage_quantity, 0) - COALESCE(pr.completed_quantity, 0), 0) AS remaining_quantity,
            pr.product_id, p.name, p.code
     FROM production_requests pr
     JOIN products p ON p.id = pr.product_id
     WHERE pr.status IN ('in_progress', 'partial')
     ORDER BY pr.id DESC"
)->fetchAll();

$selectedRequestId = (int)($_GET['request'] ?? 0);
if ($edit) {
    $selectedRequestId = (int)($edit['production_request_id'] ?? 0);
}
if ($selectedRequestId > 0) {
    $validRequestIds = array_map(static fn($row) => (int)$row['id'], $requests);
    if (!in_array($selectedRequestId, $validRequestIds, true) && !$edit) {
        $selectedRequestId = 0;
        flash('Permintaan produksi tidak ditemukan, sudah selesai, atau bukan lagi dalam proses.', 'warning');
    }
}

$page_title = $edit ? 'Perbaiki Laporan Produksi' : 'Input Laporan Produksi';
require 'includes/header.php';
?>

<div class="page-title">
    <div>
        <h1><?= $edit ? 'Perbaiki Laporan Produksi' : 'Input Laporan Produksi' ?></h1>
        <p><?= $edit ? 'Periksa catatan Gudang, perbaiki jumlah atau keterangan, lalu kirim ulang.' : 'Isi hasil produksi pada formulir ini. Laporan yang dikirim akan muncul di halaman Hasil Laporan Produksi.' ?></p>
    </div>
    <a href="production.php" class="btn">Lihat Hasil Laporan</a>
</div>

<?php if ($edit): ?>
<section class="production-returned-panel production-edit-notice">
    <div class="production-section-heading"><h2>Catatan Pengembalian Gudang</h2><span class="production-status-returned">Perlu diperbaiki</span></div>
    <p><?= e($edit['verification_note'] ?: 'Gudang meminta laporan diperiksa kembali.') ?></p>
</section>
<?php endif; ?>

<section class="panel production-input-panel">
    <div class="production-section-heading">
        <div>
            <h2><?= $edit ? 'Form Perbaikan Laporan' : 'Form Hasil Produksi' ?></h2>
            <p>Pastikan jumlah barang baik dan barang gagal sesuai hasil penghitungan aktual.</p>
        </div>
        <span class="production-form-step">Formulir Produksi</span>
    </div>

    <form method="POST" action="production.php" class="production-form">
        <?php csrf_field(); ?>
        <input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
        <div class="formgrid">
            <label>Jenis Produksi
                <select name="production_request_id" <?= $edit ? 'disabled' : '' ?>>
                    <option value="0">Produksi Reguler</option>
                    <?php foreach ($requests as $rq): ?>
                        <option value="<?= (int)$rq['id'] ?>" data-product-id="<?= (int)$rq['product_id'] ?>" <?= $selectedRequestId === (int)$rq['id'] ? 'selected' : '' ?>>
                            <?= e($rq['code'] . ' - ' . $rq['name'] . ' (Sisa kebutuhan ' . number_format((int)$rq['remaining_quantity']) . ' PCS)') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($edit): ?><input type="hidden" name="production_request_id" value="<?= (int)($edit['production_request_id'] ?? 0) ?>"><?php endif; ?>
            </label>
            <label>Produk
                <select name="product_id" id="production-product" required <?= !empty($edit['production_request_id']) ? 'disabled' : '' ?>>
                    <?php foreach ($products as $product): ?>
                        <option value="<?= (int)$product['id'] ?>" <?= (int)($edit['product_id'] ?? 0) === (int)$product['id'] ? 'selected' : '' ?>><?= e($product['code'] . ' - ' . $product['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="product_id" id="production-product-hidden" value="<?= (int)($edit['product_id'] ?? 0) ?>" <?= !empty($edit['production_request_id']) ? '' : 'disabled' ?>>
            </label>
            <label>Tanggal Produksi
                <input type="date" name="production_date" value="<?= e($edit['production_date'] ?? date('Y-m-d')) ?>" required>
            </label>
            <label>Barang Baik (PCS)
                <input type="number" name="good_quantity" min="0" step="1" value="<?= e($edit['good_quantity'] ?? '') ?>" required>
            </label>
            <label>Barang Gagal (PCS)
                <input type="text" name="failed_quantity" inputmode="numeric" pattern="[0-9]*" autocomplete="off" value="<?= e($edit['failed_quantity'] ?? '') ?>" required aria-label="Barang Gagal dalam PCS, masukkan angka secara manual">
            </label>
        </div>
        <label>Catatan Produksi
            <textarea name="notes" rows="4" placeholder="Tambahkan keterangan hasil produksi jika diperlukan..."><?= e($edit['notes'] ?? '') ?></textarea>
        </label>
        <div class="production-form-actions">
            <a href="production.php" class="btn">Batal</a>
            <button type="submit" class="btn primary"><?= $edit ? 'Kirim Ulang Laporan' : 'Kirim Laporan Produksi' ?></button>
        </div>
    </form>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const requestSelect = document.querySelector('select[name="production_request_id"]');
    const productSelect = document.getElementById('production-product');
    const productHidden = document.getElementById('production-product-hidden');
    if (!requestSelect || !productSelect || !productHidden) return;
    function syncProductionProduct() {
        const selected = requestSelect.options[requestSelect.selectedIndex];
        const requestId = Number(requestSelect.value || 0);
        if (requestId > 0 && selected) {
            const productId = selected.dataset.productId || '';
            if (productId) productSelect.value = productId;
            productSelect.disabled = true;
            productHidden.value = productId || productSelect.value;
            productHidden.disabled = false;
        } else {
            productSelect.disabled = false;
            productHidden.disabled = true;
            productHidden.value = '';
        }
    }
    requestSelect.addEventListener('change', syncProductionProduct);
    syncProductionProduct();
});
</script>

<?php require 'includes/footer.php'; ?>
