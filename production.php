
<?php

require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/failed_stock_helpers.php';
require_once 'includes/stock_helpers.php';
ensure_production_allocation_schema($pdo);
reconcile_production_request_allocations($pdo);

require_role('production', 'owner');
ensure_failed_stock_schema($pdo);

$isOwner = role() === 'owner';


// =====================================================
// VALIDASI TANGGAL
// =====================================================

function validProductionDate($date)
{
    $d = DateTime::createFromFormat('!Y-m-d', $date);

    return $d && $d->format('Y-m-d') === $date;
}


// =====================================================
// PROSES FORM POST
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($isOwner) {
        http_response_code(403);
        exit('Owner hanya dapat memantau laporan produksi.');
    }

    verify_csrf();

    $id = (int) ($_POST['id'] ?? 0);
    $requestId = (int) ($_POST['production_request_id'] ?? 0);
    $pid = (int) ($_POST['product_id'] ?? 0);

    $date = $_POST['production_date'] ?? '';

    $good = filter_var(
        $_POST['good_quantity'] ?? null,
        FILTER_VALIDATE_INT
    );

    $failed = filter_var(
        $_POST['failed_quantity'] ?? null,
        FILTER_VALIDATE_INT
    );

    $notes = trim($_POST['notes'] ?? '');


    // ---------------------------------------------
    // 1. VALIDASI INPUT DASAR
    // ---------------------------------------------

    if (
        !validProductionDate($date) ||
        $good === false ||
        $failed === false ||
        $good < 0 ||
        $failed < 0 ||
        $good + $failed < 1
    ) {

        flash('Data laporan produksi tidak valid.', 'error');

        redirect('production.php');
    }


    try {

        $pdo->beginTransaction();


        // ---------------------------------------------
        // 2. JIKA EDIT LAPORAN RETURNED
        // ---------------------------------------------

        $oldReport = null;

        if ($id > 0) {

            $stmt = $pdo->prepare(
                "SELECT *
                 FROM production_reports
                 WHERE id = ?
                 AND created_by = ?
                 AND status = 'returned'
                 FOR UPDATE"
            );

            $stmt->execute([
                $id,
                $_SESSION['user_id']
            ]);

            $oldReport = $stmt->fetch();

            if (!$oldReport) {
                throw new RuntimeException(
                    'Laporan tidak ditemukan atau tidak dapat diperbaiki.'
                );
            }

            // Hubungan permintaan lama tidak boleh berubah
            // ketika laporan sedang diperbaiki.
            $requestId = (int) (
                $oldReport['production_request_id'] ?? 0
            );

        }


        // ---------------------------------------------
        // 4. VALIDASI PERMINTAAN PRODUKSI
        // ---------------------------------------------

        $requestRow = null;

        if ($requestId > 0) {

            $stmt = $pdo->prepare(
                "SELECT *
                 FROM production_requests
                 WHERE id = ?
                 FOR UPDATE"
            );

            $stmt->execute([$requestId]);

            $requestRow = $stmt->fetch();

            if (
                !$requestRow ||
                !in_array(
                    $requestRow['status'],
                    ['in_progress', 'partial'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'Permintaan produksi tidak valid atau sudah selesai.'
                );
            }

            // Produk laporan mengikuti produk pada permintaan, bukan pilihan manual.
            $pid = (int) $requestRow['product_id'];


            // -----------------------------------------
            // 5. HITUNG SISA KEBUTUHAN PRODUKSI
            // -----------------------------------------

            $completed = (int) $requestRow['completed_quantity'];

            $shortage = (int) $requestRow['shortage_quantity'];

            // Laporan yang masih pending atau accepted tetapi
            // belum diterima Gudang ikut dihitung sebagai
            // jumlah yang sedang menunggu penyelesaian.

            $stmt = $pdo->prepare(
                "SELECT COALESCE(SUM(pr.good_quantity), 0)
                 FROM production_reports pr
                 WHERE pr.production_request_id = ?
                 AND pr.status IN ('pending', 'accepted')
                 AND pr.id <> ?
                 AND NOT EXISTS (
                     SELECT 1
                     FROM stock_movements sm
                     WHERE sm.reference = CONCAT('PROD-', pr.id)
                     AND sm.movement_type = 'IN'
                 )"
            );

            $stmt->execute([
                $requestId,
                $id
            ]);

            $waitingQuantity = (int) $stmt->fetchColumn();

            $remaining = $shortage
                       - $completed
                       - $waitingQuantity;


            if ($remaining <= 0) {
                throw new RuntimeException(
                    'Kebutuhan pada permintaan ini sudah terpenuhi. Untuk hasil produksi berikutnya, pilih Produksi Reguler.'
                );
            }

            // Jumlah hasil aktual boleh melebihi sisa permintaan.
            // Gudang akan mengalokasikan sesuai sisa kebutuhan; kelebihannya
            // otomatis dicatat sebagai hasil Produksi Reguler.

        }


        // Produk untuk permintaan sudah disamakan dengan produk permintaan di atas.
        // Produksi reguler tetap menggunakan produk yang dipilih petugas.
        $stmt = $pdo->prepare(
            "SELECT id FROM products WHERE id = ? AND is_active = 1"
        );
        $stmt->execute([$pid]);
        if (!$stmt->fetch()) {
            throw new RuntimeException('Produk tidak ditemukan atau tidak aktif.');
        }

        // ---------------------------------------------
        // 6. SIMPAN LAPORAN
        // ---------------------------------------------

        if ($id > 0) {

            // Memperbaiki laporan yang dikembalikan Gudang.
            $stmt = $pdo->prepare(
                "UPDATE production_reports
                 SET product_id = ?,
                     production_date = ?,
                     good_quantity = ?,
                     failed_quantity = ?,
                     notes = ?,
                     status = 'pending',
                     verification_note = NULL,
                     verified_by = NULL,
                     accepted_quantity = NULL,
                     revision_count = revision_count + 1,
                     resubmitted_at = NOW()
                 WHERE id = ?
                 AND created_by = ?
                 AND status = 'returned'"
            );

            $stmt->execute([
                $pid,
                $date,
                $good,
                $failed,
                $notes,
                $id,
                $_SESSION['user_id']
            ]);

            if (!$stmt->rowCount()) {
                throw new RuntimeException(
                    'Laporan gagal diperbarui.'
                );
            }

        } else {

            // Membuat laporan produksi baru.
            $stmt = $pdo->prepare(
                "INSERT INTO production_reports
                (
                    product_id,
                    production_date,
                    good_quantity,
                    failed_quantity,
                    notes,
                    status,
                    created_by,
                    production_request_id
                )
                VALUES (?, ?, ?, ?, ?, 'pending', ?, ?)"
            );

            $stmt->execute([
                $pid,
                $date,
                $good,
                $failed,
                $notes,
                $_SESSION['user_id'],
                $requestId > 0 ? $requestId : null
            ]);

        }


        $pdo->commit();

        flash(
            $id > 0
                ? 'Laporan berhasil diperbaiki dan dikirim ulang ke Gudang.'
                : 'Laporan produksi berhasil dikirim dan menunggu pemeriksaan Gudang.',
            'success'
        );

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        flash(friendly_error_message($e), 'error');
    }

    redirect('production.php');
}


// =====================================================
// AMBIL MASTER PRODUK
// =====================================================

$products = $pdo->query(
    "SELECT id, code, name
     FROM products
     WHERE is_active = 1
     ORDER BY name ASC"
)->fetchAll();


// =====================================================
// AMBIL LAPORAN RETURNED UNTUK DIEDIT
// =====================================================

$edit = null;

if (!$isOwner && isset($_GET['edit'])) {

    $stmt = $pdo->prepare(
        "SELECT *
         FROM production_reports
         WHERE id = ?
         AND created_by = ?
         AND status = 'returned'"
    );

    $stmt->execute([
        (int) $_GET['edit'],
        $_SESSION['user_id']
    ]);

    $edit = $stmt->fetch();
}


// =====================================================
// AMBIL PERMINTAAN PRODUKSI AKTIF
// =====================================================

$requests = [];

if (!$isOwner) {

    $requests = $pdo->query(
        "SELECT
            pr.id,
            pr.shortage_quantity,
            pr.completed_quantity,
            GREATEST(
                COALESCE(pr.shortage_quantity, 0) - COALESCE(pr.completed_quantity, 0),
                0
            ) AS remaining_quantity,
            pr.product_id,
            p.name,
            p.code
         FROM production_requests pr
         JOIN products p ON p.id = pr.product_id
         WHERE pr.status IN ('in_progress', 'partial')
         ORDER BY pr.id DESC"
    )->fetchAll();
}

// Jika Produksi membuka form dari tombol "Buat Laporan Produksi",
// pilih permintaan tersebut otomatis (bukan kembali ke Produksi Reguler).
$selectedRequestId = (int)($_GET['request'] ?? 0);
if ($selectedRequestId > 0) {
    $validRequestIds = array_map(
        static fn($row) => (int)$row['id'],
        $requests
    );
    if (!in_array($selectedRequestId, $validRequestIds, true)) {
        $selectedRequestId = 0;
        flash('Permintaan produksi tidak ditemukan, sudah selesai, atau bukan lagi dalam proses.', 'warning');
    }
}


// =====================================================
// AMBIL RIWAYAT LAPORAN
// =====================================================

$sql = "
    SELECT
        pr.*,
        p.name,
        u.username AS operator,
        prq.shortage_quantity AS target_quantity,
        prq.completed_quantity AS request_completed_quantity,
        cn.note_number AS linked_note_number,
        cn.project_name AS linked_project_name,
        fsm.quantity AS failed_receipt_original_quantity,
        fsm.voided_at AS failed_receipt_voided_at,
        fsm.void_reason AS failed_receipt_void_reason
    FROM production_reports pr
    JOIN products p
        ON p.id = pr.product_id
    JOIN users u
        ON u.id = pr.created_by
    LEFT JOIN production_requests prq
        ON prq.id = pr.production_request_id
    LEFT JOIN goods_requests gr
        ON gr.id = prq.goods_request_id
    LEFT JOIN client_note_items cni
        ON cni.id = gr.client_note_item_id
    LEFT JOIN client_notes cn
        ON cn.id = cni.client_note_id
    LEFT JOIN failed_stock_movements fsm
        ON fsm.reference = CONCAT('FAILED-PROD-', pr.id)
       AND fsm.movement_type = 'IN'
";

if (!$isOwner) {
    $sql .= " WHERE pr.created_by = " . (int) $_SESSION['user_id'];
}

$sql .= " ORDER BY pr.id DESC";

$rows = $pdo->query($sql)->fetchAll();

// Laporan yang dikembalikan Gudang ditampilkan terpisah agar langsung terlihat.
$returnedRows = [];
$displayRows = $rows;
if (!$isOwner) {
    $returnedRows = array_values(array_filter($rows, static fn($row) => $row['status'] === 'returned'));
    $displayRows = array_values(array_filter($rows, static fn($row) => $row['status'] !== 'returned'));
}
$pendingCount = count(array_filter($displayRows, static fn($row) => $row['status'] === 'pending'));
$acceptedCount = count(array_filter($displayRows, static fn($row) => $row['status'] === 'accepted'));


$page_title = 'Hasil Laporan Produksi';

require 'includes/header.php';

?>


<!-- =================================================
     JUDUL HALAMAN
================================================== -->

<div class="page-title">

    <div>

        <h1>Laporan Hasil Produksi</h1>

        <p>
            <?= $isOwner
                ? 'Monitoring seluruh laporan hasil produksi.'
                : 'Pantau hasil laporan, status pemeriksaan Gudang, dan laporan yang perlu diperbaiki.'
            ?>
        </p>

    </div>

    <?php if (!$isOwner): ?>
        <a href="production_input.php" class="btn primary">＋ Input Laporan Produksi</a>
    <?php endif; ?>

</div>

<?php if (!$isOwner): ?>
<section class="production-summary-grid">
    <div class="production-summary-card">
        <span>Laporan menunggu Gudang</span>
        <strong><?= number_format($pendingCount) ?></strong>
        <small>Sudah dikirim untuk diperiksa</small>
    </div>
    <div class="production-summary-card">
        <span>Laporan disetujui</span>
        <strong><?= number_format($acceptedCount) ?></strong>
        <small>Sudah diterima dalam pemeriksaan</small>
    </div>
    <div class="production-summary-card production-summary-alert">
        <span>Perlu diperbaiki</span>
        <strong><?= number_format(count($returnedRows)) ?></strong>
        <small>Dikembalikan oleh Gudang</small>
    </div>
</section>

<section class="panel production-returned-panel">
    <div class="production-section-heading">
        <div>
            <h2>Laporan Dikembalikan Gudang</h2>
            <p>Periksa catatan Gudang dan kirim ulang laporan setelah diperbaiki.</p>
        </div>
        <span class="production-count-badge <?= $returnedRows ? 'is-alert' : '' ?>"><?= count($returnedRows) ?> laporan</span>
    </div>

    <?php if (!$returnedRows): ?>
        <div class="production-empty-state">
            <span class="production-empty-icon">✓</span>
            <strong>Tidak ada laporan yang perlu diperbaiki</strong>
            <p>Jika Gudang mengembalikan laporan, laporan tersebut akan muncul di bagian ini.</p>
        </div>
    <?php else: ?>
        <div class="production-returned-list">
            <?php foreach ($returnedRows as $r): ?>
                <article class="production-returned-card">
                    <div class="production-returned-card-top">
                        <div>
                            <span class="production-returned-kicker">Dikembalikan oleh Gudang</span>
                            <h3><?= e($r['name']) ?></h3>
                            <p><?= e($r['production_date']) ?> · <?= !empty($r['linked_note_number']) ? 'Nota ' . e($r['linked_note_number']) : 'Produksi Reguler' ?></p>
                        </div>
                        <span class="production-status-returned">Perlu diperbaiki</span>
                    </div>
                    <div class="production-returned-facts">
                        <div><span>Barang baik dilaporkan</span><strong><?= number_format((int)$r['good_quantity']) ?> PCS</strong></div>
                        <div><span>Barang gagal dilaporkan</span><strong><?= number_format((int)$r['failed_quantity']) ?> PCS</strong></div>
                    </div>
                    <div class="production-returned-note">
                        <strong>Catatan Gudang</strong>
                        <p><?= e($r['verification_note'] ?: 'Gudang belum memberikan catatan.') ?></p>
                    </div>
                    <div class="production-returned-actions">
                        <a href="production_input.php?edit=<?= (int)$r['id'] ?>" class="btn primary">Perbaiki &amp; Kirim Ulang</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>

<!-- =================================================
     RIWAYAT LAPORAN PRODUKSI
================================================== -->

<section class="panel">

    <h2>Hasil &amp; Riwayat Laporan Produksi</h2>


    <div style="overflow-x:auto;">

        <table>

            <thead>

                <tr>

                    <th>Tanggal</th>
                    <th>Produk</th>
                    <th>Target Permintaan</th>
                    <th>Barang Baik (PCS)</th>
                    <th>Alokasi Permintaan</th>
                    <th>Kelebihan Reguler</th>
                    <th>Barang Gagal (PCS)</th>
                    <th>Status</th>
                    <th>Catatan Gudang</th>

                    <?php if ($isOwner): ?>

                        <th>Petugas</th>

                    <?php else: ?>

                        <th>Aksi</th>

                    <?php endif; ?>

                </tr>

            </thead>


            <tbody>

                <?php if (empty($displayRows)): ?>

                    <tr>

                        <td
                            colspan="10"
                            style="text-align:center;"
                        >

                            Belum ada laporan produksi.

                        </td>

                    </tr>

                <?php else: ?>

                    <?php foreach ($displayRows as $r): ?>

                        <tr>

                            <td>
                                <?= e($r['production_date']) ?>
                            </td>


                            <td>
                                <?= e($r['name']) ?>
                            </td>


                            <td>
                                <?php if ($r['target_quantity'] !== null): ?>
                                    <strong><?= e($r['linked_note_number'] ?: 'Permintaan Produksi') ?></strong>
                                    <small style="display:block;color:#64748b;">
                                        Target <?= number_format((int)$r['target_quantity']) ?> PCS
                                        <?php if (!empty($r['linked_project_name'])): ?>
                                            · <?= e($r['linked_project_name']) ?>
                                        <?php endif; ?>
                                    </small>
                                <?php else: ?>
                                    Produksi Reguler
                                <?php endif; ?>
                            </td>


                            <td>
                                <?= (int) $r['good_quantity'] ?>
                                <?php if ($r['accepted_quantity'] !== null): ?>
                                    <small style="display:block;color:#64748b;">Disetujui Gudang: <?= number_format((int)$r['accepted_quantity']) ?> PCS</small>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= $r['status'] === 'accepted'
                                    ? number_format((int)$r['accepted_request_quantity']) . ' PCS'
                                    : '-' ?>
                            </td>

                            <td>
                                <?= $r['status'] === 'accepted'
                                    ? number_format((int)$r['accepted_regular_quantity']) . ' PCS'
                                    : '-' ?>
                            </td>

                            <td>
                                <?= number_format((int)$r['failed_quantity']) ?> dilaporkan
                                <?php if (!empty($r['failed_receipt_voided_at'])): ?>
                                    <small style="display:block;color:#b91c1c;">
                                        Penerimaan <?= number_format((int)$r['failed_receipt_original_quantity']) ?> PCS dibatalkan Owner.
                                    </small>
                                <?php elseif ($r['accepted_failed_quantity'] !== null): ?>
                                    <small style="display:block;color:#64748b;">Gudang menerima: <?= number_format((int)$r['accepted_failed_quantity']) ?> PCS</small>
                                <?php endif; ?>
                            </td>


                            <td>
                                <?= e($r['status'] === 'accepted' ? 'Disetujui Gudang' : ($r['status'] === 'returned' ? 'Perlu diperbaiki' : 'Menunggu Gudang')) ?>
                            </td>


                            <td>
                                <?= e($r['verification_note'] ?? '-') ?>
                            </td>


                            <?php if ($isOwner): ?>

                                <td>
                                    <?= e($r['operator']) ?>
                                </td>

                            <?php else: ?>

                                <td>

                                    <?php if ($r['status'] === 'returned'): ?>

                                        <a
                                            href="production_input.php?edit=<?= (int) $r['id'] ?>"
                                            class="btn small"
                                        >
                                            Perbaiki & Kirim Ulang
                                        </a>

                                    <?php else: ?>

                                        -

                                    <?php endif; ?>

                                </td>

                            <?php endif; ?>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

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
