
<?php

require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/stock_helpers.php';
require_once 'includes/failed_stock_helpers.php';
ensure_production_allocation_schema($pdo);
reconcile_production_request_allocations($pdo);

require_role('warehouse', 'owner');
ensure_failed_stock_schema($pdo);

$isOwner = role() === 'owner';


// =====================================================
// PROSES VERIFIKASI LAPORAN
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($isOwner) {
        http_response_code(403);
        exit('Owner hanya memiliki akses monitoring.');
    }

    verify_csrf();

    $id = (int) ($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $note = trim($_POST['note'] ?? '');

    try {

        if ($id < 1) {
            throw new RuntimeException('ID laporan tidak valid.');
        }

        $pdo->beginTransaction();


        // ---------------------------------------------
        // 1. KUNCI LAPORAN PRODUKSI
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "SELECT *
             FROM production_reports
             WHERE id = ?
             FOR UPDATE"
        );

        $stmt->execute([$id]);

        $report = $stmt->fetch();

        if (!$report || $report['status'] !== 'pending') {
            throw new RuntimeException(
                'Laporan tidak ditemukan atau sudah diperiksa.'
            );
        }


        // ---------------------------------------------
        // 2. PROSES PENGEMBALIAN LAPORAN
        // ---------------------------------------------

        if ($action === 'return') {

            if ($note === '') {
                throw new RuntimeException(
                    'Catatan alasan pengembalian wajib diisi.'
                );
            }

            $stmt = $pdo->prepare(
                "UPDATE production_reports
                 SET status = 'returned',
                     verification_note = ?,
                     verified_by = ?,
                     accepted_quantity = NULL,
                     accepted_request_quantity = 0,
                     accepted_regular_quantity = 0
                 WHERE id = ?
                 AND status = 'pending'"
            );

            $stmt->execute([
                $note,
                $_SESSION['user_id'],
                $id
            ]);

            if (!$stmt->rowCount()) {
                throw new RuntimeException(
                    'Gagal mengembalikan laporan.'
                );
            }

            $message = 'Laporan dikembalikan kepada Admin Produksi untuk diperbaiki.';
            $type = 'warning';

        }


        // ---------------------------------------------
        // 3. PROSES PERSETUJUAN LAPORAN
        // ---------------------------------------------

        elseif ($action === 'accept') {

            $qty = filter_var($_POST['accepted_quantity'] ?? null, FILTER_VALIDATE_INT);
            $failedQty = filter_var(
                $_POST['accepted_failed_quantity'] ?? $report['failed_quantity'],
                FILTER_VALIDATE_INT
            );

            if (
                $qty === false || $failedQty === false ||
                $qty < 0 || $failedQty < 0 ||
                $qty > (int)$report['good_quantity'] ||
                $failedQty > (int)$report['failed_quantity'] ||
                ($qty + $failedQty) < 1
            ) {
                throw new RuntimeException(
                    'Periksa jumlah barang baik dan barang gagal. Jumlah aktual tidak boleh melebihi laporan Produksi dan minimal salah satunya harus lebih dari nol.'
                );
            }


            // -----------------------------------------
            // Jika berasal dari permintaan produksi,
            // pastikan permintaannya masih aktif.
            // -----------------------------------------

            $productionRequest = null;
            if (!empty($report['production_request_id'])) {

                $stmt = $pdo->prepare(
                    "SELECT *
                     FROM production_requests
                     WHERE id = ?
                     FOR UPDATE"
                );

                $stmt->execute([
                    $report['production_request_id']
                ]);

                $productionRequest = $stmt->fetch();

                if (
                    !$productionRequest ||
                    !in_array(
                        $productionRequest['status'],
                        ['in_progress', 'partial', 'fulfilled'],
                        true
                    ) ||
                    (int) $productionRequest['product_id']
                        !== (int) $report['product_id']
                ) {
                    throw new RuntimeException(
                        'Permintaan produksi tidak valid atau sudah tidak aktif.'
                    );
                }

                // Hitung laporan lain yang masih menunggu
                // penerimaan Gudang.
                $stmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(good_quantity), 0)
                     FROM production_reports
                     WHERE production_request_id = ?
                     AND status IN ('pending', 'accepted')
                     AND id <> ?
                     AND NOT EXISTS (
                         SELECT 1
                         FROM stock_movements sm
                         WHERE sm.reference = CONCAT('PROD-', production_reports.id)
                         AND sm.movement_type = 'IN'
                     )"
                );

                $stmt->execute([
                    $report['production_request_id'],
                    $id
                ]);

                $otherPending = (int) $stmt->fetchColumn();

                $remaining = max(
                    0,
                    (int) $productionRequest['shortage_quantity']
                    - (int) $productionRequest['completed_quantity']
                    - $otherPending
                );

                // Hasil baik aktual seluruhnya tetap masuk stok Gudang.
                // Hanya sebanyak sisa permintaan yang dialokasikan ke pesanan;
                // kelebihannya menjadi stok reguler.
                $requestAllocated = min($qty, $remaining);
                $regularAllocated = $qty - $requestAllocated;
            } else {
                $requestAllocated = 0;
                $regularAllocated = $qty;
            }


            // -----------------------------------------
            // SIMPAN PERSETUJUAN
            // -----------------------------------------

            $stmt = $pdo->prepare(
                "UPDATE production_reports
                 SET status = 'accepted',
                     accepted_quantity = ?,
                     accepted_failed_quantity = ?,
                     accepted_request_quantity = ?,
                     accepted_regular_quantity = ?,
                     verification_note = ?,
                     verified_by = ?
                 WHERE id = ?
                 AND status = 'pending'"
            );

            $stmt->execute([
                $qty,
                $failedQty,
                $requestAllocated,
                $regularAllocated,
                $note,
                $_SESSION['user_id'],
                $id
            ]);

            if (!$stmt->rowCount()) {
                throw new RuntimeException(
                    'Gagal menyetujui laporan produksi.'
                );
            }

            // VERIFIKASI GUDANG SEKALIGUS MENCATAT STOK MASUK.
            // Kunci saldo dan gunakan referensi unik agar satu laporan
            // tidak mungkin menambah stok dua kali.
            $stockReference = 'PROD-' . $id;
            $duplicateMovement = $pdo->prepare(
                "SELECT id FROM stock_movements
                 WHERE reference = ? AND movement_type = 'IN'
                 LIMIT 1 FOR UPDATE"
            );
            $duplicateMovement->execute([$stockReference]);
            if ($duplicateMovement->fetchColumn()) {
                throw new RuntimeException(
                    'Laporan ini sudah pernah dicatat sebagai stok masuk. Tidak ada penambahan saldo kedua.'
                );
            }

            $balance = ensure_stock_row($pdo, (int)$report['product_id']);
            $newBalance = $balance + $qty;

            $pdo->prepare(
                "UPDATE stocks SET quantity = ? WHERE product_id = ?"
            )->execute([$newBalance, (int)$report['product_id']]);

            $pdo->prepare(
                "INSERT INTO stock_movements
                    (product_id, movement_type, quantity, balance_after, reference, note, created_by)
                 VALUES (?, 'IN', ?, ?, ?, ?, ?)"
            )->execute([
                (int)$report['product_id'],
                $qty,
                $newBalance,
                $stockReference,
                'Stok bertambah setelah hasil produksi diperiksa dan disetujui oleh Gudang.',
                (int)$_SESSION['user_id']
            ]);

            // Barang gagal dicatat terpisah dan tidak masuk stok siap jual.
            if ($failedQty > 0) {
                $failedReference = 'FAILED-PROD-' . $id;
                $duplicateFailed = $pdo->prepare(
                    "SELECT id FROM failed_stock_movements
                     WHERE reference = ? AND movement_type = 'IN'
                     LIMIT 1 FOR UPDATE"
                );
                $duplicateFailed->execute([$failedReference]);
                if ($duplicateFailed->fetchColumn()) {
                    throw new RuntimeException(
                        'Barang gagal dari laporan ini sudah pernah dicatat. Tidak ada penambahan kedua.'
                    );
                }

                $failedBalance = ensure_failed_stock_row($pdo, (int)$report['product_id']);
                $newFailedBalance = $failedBalance + $failedQty;

                $pdo->prepare(
                    "UPDATE failed_stocks SET quantity = ? WHERE product_id = ?"
                )->execute([$newFailedBalance, (int)$report['product_id']]);

                $pdo->prepare(
                    "INSERT INTO failed_stock_movements
                        (product_id, movement_type, quantity, balance_after, reference, note, created_by)
                     VALUES (?, 'IN', ?, ?, ?, ?, ?)"
                )->execute([
                    (int)$report['product_id'],
                    $failedQty,
                    $newFailedBalance,
                    $failedReference,
                    'Barang gagal hasil produksi telah diperiksa dan dihitung oleh Gudang.',
                    (int)$_SESSION['user_id']
                ]);
            }

            // Akumulasi pemenuhan permintaan produksi hanya setelah
            // Gudang menyetujui jumlah fisik yang benar-benar diterima.
            if ($productionRequest) {
                $target = (int)$productionRequest['shortage_quantity'];
                $completed = min(
                    $target,
                    (int)$productionRequest['completed_quantity'] + $requestAllocated
                );
                $requestStatus = $completed >= $target ? 'fulfilled' : 'partial';

                $pdo->prepare(
                    "UPDATE production_requests
                     SET completed_quantity = ?,
                         completed_report_id = ?,
                         status = ?,
                         updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?"
                )->execute([
                    $completed,
                    $id,
                    $requestStatus,
                    (int)$productionRequest['id']
                ]);
            }

            // Bila stok yang baru masuk mencukupi pesanan yang menunggu,
            // ubah status pesanan / buat pekerjaan finishing secara atomik.
            allocate_stock_to_waiting_requests(
                $pdo,
                (int)$report['product_id'],
                $newBalance,
                (int)$_SESSION['user_id']
            );

            $message =
                'Pemeriksaan selesai. Stok baik bertambah ' . number_format($qty) .
                ' PCS; ' . number_format($requestAllocated) .
                ' PCS dialokasikan untuk permintaan dan ' .
                number_format($regularAllocated) .
                ' PCS menjadi stok reguler. Barang gagal dicatat terpisah sebanyak ' .
                number_format($failedQty) . ' PCS.';

            $type = 'success';

        }

        else {

            throw new RuntimeException(
                'Aksi verifikasi tidak dikenal.'
            );

        }


        $pdo->commit();

        flash($message, $type);

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        flash(friendly_error_message($e), 'error');
    }

    redirect('verify_production.php');
}


// =====================================================
// AMBIL LAPORAN MENUNGGU PEMERIKSAAN
// =====================================================

$sql = "
    SELECT
        pr.*,
        p.code,
        p.name,
        p.unit,
        u.username,
        prq.shortage_quantity AS production_target,
        prq.completed_quantity AS production_completed,
        gr.document_number,
        cn.note_number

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

    WHERE pr.status = 'pending'

    ORDER BY pr.id ASC
";

$rows = $pdo->query($sql)->fetchAll();


// =====================================================
// AMBIL LAPORAN YANG SUDAH DISETUJUI
// TETAPI BELUM MASUK STOK
// =====================================================

$sql = "
    SELECT
        pr.*,
        p.code,
        p.name,
        p.unit,
        prq.shortage_quantity AS production_target,
        gr.document_number,
        cn.note_number

    FROM production_reports pr

    JOIN products p
        ON p.id = pr.product_id

    LEFT JOIN production_requests prq
        ON prq.id = pr.production_request_id

    LEFT JOIN goods_requests gr
        ON gr.id = prq.goods_request_id

    LEFT JOIN client_note_items cni
        ON cni.id = gr.client_note_item_id

    LEFT JOIN client_notes cn
        ON cn.id = cni.client_note_id

    WHERE pr.status = 'accepted'

    AND NOT EXISTS (
        SELECT 1
        FROM stock_movements sm
        WHERE sm.reference = CONCAT('PROD-', pr.id)
        AND sm.movement_type = 'IN'
    )

    ORDER BY pr.id ASC
";

$accepted = $pdo->query($sql)->fetchAll();


$page_title = 'Verifikasi Produksi';

require 'includes/header.php';

?>


<!-- =================================================
     JUDUL HALAMAN
================================================== -->

<div class="page-title">

    <div>

        <h1>Verifikasi Hasil Produksi</h1>

        <p>
            Saat Gudang menyetujui laporan, jumlah yang diterima langsung ditambahkan ke saldo stok dan dicatat di Riwayat Stok. Tidak perlu menekan tombol penerimaan kedua kali.
        </p>

    </div>

</div>


<!-- =================================================
     LAPORAN MENUNGGU PEMERIKSAAN
================================================== -->

<section class="panel">

    <h2>Menunggu Pemeriksaan</h2>


    <?php if ($rows): ?>

        <?php foreach ($rows as $r): ?>

            <div class="verify-card">

                <h3>
                    <?= e($r['code'] . ' - ' . $r['name']) ?>
                </h3>


                <p>
                    Tanggal produksi:
                    <?= e($r['production_date']) ?>
                </p>


                <p>
                    Operator:
                    <?= e($r['username']) ?>
                </p>


                <p>
                    Barang baik (PCS):
                    <strong><?= (int) $r['good_quantity'] ?></strong>
                    PCS
                </p>


                <p>
                    Barang gagal (PCS):
                    <strong><?= (int) $r['failed_quantity'] ?></strong>
                    PCS
                </p>


                <p>
                    Referensi:
                    <?= e(
                        $r['note_number']
                        ?: $r['document_number']
                        ?: 'Produksi Reguler'
                    ) ?>
                </p>


                <?php if ($r['production_target'] !== null): ?>

                    <p>
                        Target permintaan:
                        <?= (int) $r['production_target'] ?>
                        PCS
                    </p>

                <?php endif; ?>


                <?php if ($r['notes']): ?>

                    <p>
                        Catatan Produksi:
                        <?= e($r['notes']) ?>
                    </p>

                <?php endif; ?>


                <?php if (!$isOwner): ?>

                    <form method="POST">

                        <?php csrf_field(); ?>

                        <input
                            type="hidden"
                            name="id"
                            value="<?= (int) $r['id'] ?>"
                        >


                        <label>
                            Jumlah Fisik Barang Baik (PCS)

                            <input
                                type="number"
                                name="accepted_quantity"
                                min="0"
                                max="<?= (int) $r['good_quantity'] ?>"
                                value="<?= (int) $r['good_quantity'] ?>"
                                required
                            >

                        </label>


                        <label>
                            Jumlah Fisik Barang Gagal (PCS)
                            <input
                                type="text"
                                name="accepted_failed_quantity"
                                inputmode="numeric"
                                pattern="[0-9]*"
                                autocomplete="off"
                                value="<?= (int) $r['failed_quantity'] ?>"
                                required
                                aria-label="Jumlah fisik barang gagal dalam PCS, masukkan angka secara manual"
                            >
                            <small>Barang gagal dicatat terpisah dan tidak masuk stok siap jual.</small>
                        </label>


                        <label>
                            Catatan Pemeriksaan

                            <textarea
                                name="note"
                                placeholder="Catatan kondisi barang atau hasil pemeriksaan..."
                            ></textarea>

                        </label>


                        <button
                            type="submit"
                            name="action"
                            value="accept"
                            class="btn primary"
                        >
                            Setujui Hasil Produksi
                        </button>


                        <button
                            type="submit"
                            name="action"
                            value="return"
                            class="btn danger"
                            onclick="return confirm('Kembalikan laporan kepada Admin Produksi?');"
                        >
                            Kembalikan untuk Perbaikan
                        </button>

                    </form>


                <?php else: ?>

                    <p class="hint">
                        Menunggu pemeriksaan Admin Gudang.
                    </p>

                <?php endif; ?>

            </div>

        <?php endforeach; ?>

    <?php else: ?>

        <p>
            Tidak ada laporan yang menunggu pemeriksaan.
        </p>

    <?php endif; ?>

</section>


<!-- =================================================
     LAPORAN DISETUJUI MENUNGGU STOK MASUK
================================================== -->

<section class="panel">

    <h2>Laporan Lama yang Belum Dicatat ke Stok</h2>
    <p class="hint">Bagian ini hanya untuk laporan berstatus disetujui dari versi sistem sebelumnya yang belum memiliki transaksi stok. Laporan baru otomatis masuk stok ketika diverifikasi.</p>


    <?php if ($accepted): ?>

        <?php foreach ($accepted as $r): ?>

            <div class="verify-card">

                <h3>
                    <?= e($r['code'] . ' - ' . $r['name']) ?>
                </h3>


                <p>
                    Referensi:
                    <?= e(
                        $r['note_number']
                        ?: $r['document_number']
                        ?: 'Produksi Reguler'
                    ) ?>
                </p>


                <p>
                    Jumlah barang baik:
                    <?= (int) $r['good_quantity'] ?>
                    PCS
                </p>


                <p>
                    Jumlah disetujui Gudang:
                    <strong>
                        <?= (int) $r['accepted_quantity'] ?>
                        PCS
                    </strong>
                </p>


                <p>
                    Catatan pemeriksaan:
                    <?= e($r['verification_note'] ?? '-') ?>
                </p>


                <?php if (!$isOwner): ?>

                    <form
                        method="POST"
                        action="receive_stock.php"
                        onsubmit="return confirm('Konfirmasi penerimaan stok sesuai jumlah yang disetujui?');"
                    >

                        <?php csrf_field(); ?>

                        <input
                            type="hidden"
                            name="id"
                            value="<?= (int) $r['id'] ?>"
                        >

                        <button
                            type="submit"
                            class="btn primary"
                        >
                            Tambahkan <?= (int) $r['accepted_quantity'] ?> PCS ke Stok
                        </button>

                    </form>

                <?php else: ?>

                    <p class="hint">
                        Menunggu konfirmasi penerimaan stok oleh Gudang.
                    </p>

                <?php endif; ?>

            </div>

        <?php endforeach; ?>

    <?php else: ?>

        <p>
            Tidak ada penerimaan yang menunggu konfirmasi.
        </p>

    <?php endif; ?>

</section>


<?php require 'includes/footer.php'; ?>
