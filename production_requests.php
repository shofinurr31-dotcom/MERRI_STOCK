
<?php

require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/stock_helpers.php';
ensure_production_allocation_schema($pdo);
reconcile_production_request_allocations($pdo);

require_role('production', 'owner');

$isOwner = role() === 'owner';


// =====================================================
// PROSES AKSI POST ADMIN PRODUKSI
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($isOwner) {
        http_response_code(403);
        exit('Owner hanya memiliki hak monitoring.');
    }

    verify_csrf();

    $action = $_POST['action'] ?? '';
    $id = (int) ($_POST['id'] ?? 0);

    try {

        if ($action !== 'start' || $id < 1) {
            throw new RuntimeException('Aksi permintaan tidak valid.');
        }

        $pdo->beginTransaction();


        // ---------------------------------------------
        // 1. KUNCI PERMINTAAN PRODUKSI
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "SELECT *
             FROM production_requests
             WHERE id = ?
             FOR UPDATE"
        );

        $stmt->execute([$id]);

        $request = $stmt->fetch();

        if (!$request) {
            throw new RuntimeException(
                'Permintaan produksi tidak ditemukan.'
            );
        }

        if ($request['status'] !== 'open') {
            throw new RuntimeException(
                'Permintaan ini tidak dapat dimulai atau sudah diproses.'
            );
        }


        // ---------------------------------------------
        // 2. PASTIKAN MASIH ADA KEKURANGAN
        // ---------------------------------------------

        $remaining = (int) $request['shortage_quantity']
                   - (int) $request['completed_quantity'];

        if ($remaining <= 0) {
            throw new RuntimeException(
                'Jumlah permintaan sudah terpenuhi.'
            );
        }


        // ---------------------------------------------
        // 3. PERIKSA PERMINTAAN INTERNAL GUDANG
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "SELECT *
             FROM goods_requests
             WHERE id = ?
             FOR UPDATE"
        );

        $stmt->execute([
            $request['goods_request_id']
        ]);

        $goodsRequest = $stmt->fetch();

        if (!$goodsRequest) {
            throw new RuntimeException(
                'Surat Permintaan Barang dari Gudang tidak ditemukan.'
            );
        }

        if (!in_array(
            $goodsRequest['status'],
            ['waiting', 'in_progress'],
            true
        )) {
            throw new RuntimeException(
                'Status permintaan Gudang tidak sesuai untuk proses produksi.'
            );
        }


        // ---------------------------------------------
        // 4. UBAH STATUS PERMINTAAN PRODUKSI
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "UPDATE production_requests
             SET status = 'in_progress'
             WHERE id = ?"
        );

        $stmt->execute([$id]);


        // ---------------------------------------------
        // 5. UBAH STATUS PERMINTAAN GUDANG
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "UPDATE goods_requests
             SET status = 'in_progress'
             WHERE id = ?
             AND status = 'waiting'"
        );

        $stmt->execute([
            $request['goods_request_id']
        ]);


        $pdo->commit();

        flash(
            'Permintaan produksi berhasil dimulai. Silakan catat hasil produksi.',
            'success'
        );

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        flash(friendly_error_message($e), 'error');
    }

    redirect('production_requests.php');
}


// =====================================================
// AMBIL DAFTAR PERMINTAAN PRODUKSI
// =====================================================

// Permintaan produksi yang sudah terpenuhi tetap berada di riwayat produksi,
// walaupun pesanan klien belum seluruhnya dikirim melalui Surat Jalan.

$baseSql = "
    SELECT
        pr.*,
        p.code,
        p.name,
        p.unit,
        gr.document_number,
        gr.quantity AS goods_quantity,
        gr.shipped_quantity,
        cn.note_number,
        cn.client_name,
        cn.project_name,
        (gr.client_note_item_id IS NOT NULL) AS is_client_order,
        GREATEST(
            pr.shortage_quantity - pr.completed_quantity,
            0
        ) AS remaining_quantity
    FROM production_requests pr
    JOIN products p ON p.id = pr.product_id
    JOIN goods_requests gr ON gr.id = pr.goods_request_id
    LEFT JOIN client_note_items cni ON cni.id = gr.client_note_item_id
    LEFT JOIN client_notes cn ON cn.id = cni.client_note_id
";

$activeStmt = $pdo->query(
    $baseSql . " WHERE pr.status NOT IN ('fulfilled', 'cancelled')
                 ORDER BY (gr.client_note_item_id IS NOT NULL) DESC, pr.created_at ASC, pr.id ASC"
);
$rows = $activeStmt->fetchAll();

$historyStmt = $pdo->query(
    $baseSql . " WHERE pr.status IN ('fulfilled', 'cancelled')
                 ORDER BY pr.updated_at DESC, pr.id DESC"
);
$historyRows = $historyStmt->fetchAll();

$page_title = 'Permintaan Produksi';

require 'includes/header.php';

?>


<!-- =================================================
     JUDUL HALAMAN
================================================== -->

<div class="page-title">

    <div>

        <h1>Permintaan Produksi</h1>

        <p>
            <?= $isOwner
                ? 'Monitoring seluruh permintaan produksi dari Gudang.'
                : 'Daftar kebutuhan produksi yang dikirim oleh Admin Gudang.'
            ?>
        </p>

    </div>

</div>


<!-- =================================================
     DAFTAR PERMINTAAN PRODUKSI
================================================== -->

<section class="panel">

    <h2>Daftar Permintaan Produksi</h2>


    <div style="overflow-x:auto;">

        <table>

            <thead>

                <tr>

                    <th>Referensi Nota</th>
                    <th>Klien / Proyek</th>
                    <th>Produk</th>
                    <th>Kebutuhan Produksi</th>
                    <th>Sudah Dipenuhi</th>
                    <th>Sisa Produksi</th>
                    <th>Status</th>
                    <th>Aksi</th>

                </tr>

            </thead>


            <tbody>

                <?php if (empty($rows)): ?>

                    <tr>

                        <td colspan="8" style="text-align:center;">

                            Belum ada permintaan produksi dari Gudang.

                        </td>

                    </tr>

                <?php else: ?>

                    <?php foreach ($rows as $r): ?>

                        <tr>

                            <td>
                                <?= e($r['note_number'] ?: $r['document_number']) ?>
                                <?php if (!empty($r['is_client_order'])): ?>
                                    <small class="priority-badge">Prioritas pesanan klien</small>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= e($r['client_name'] ?? '-') ?>
                                <?php if (!empty($r['project_name'])): ?>
                                    <small class="muted"><?= e($r['project_name']) ?></small>
                                <?php endif; ?>
                            </td>

                            <td>
                                <?= e($r['code'] . ' - ' . $r['name']) ?>
                            </td>


                            <td>
                                <?= (int) $r['shortage_quantity'] ?>
                                <?= e($r['unit']) ?>
                            </td>


                            <td>
                                <?= (int) $r['completed_quantity'] ?>
                                <?= e($r['unit']) ?>
                            </td>


                            <td>
                                <?= (int) $r['remaining_quantity'] ?>
                                <?= e($r['unit']) ?>
                            </td>


                            <td>
                                <?php
                                $statusLabels = [
                                    'open' => 'Menunggu dimulai',
                                    'in_progress' => 'Sedang diproduksi',
                                    'partial' => 'Sebagian terpenuhi',
                                    'fulfilled' => 'Selesai',
                                    'cancelled' => 'Dibatalkan'
                                ];
                                if (
                                    $r['status'] === 'in_progress' &&
                                    (int)$r['completed_quantity'] >= (int)$r['shortage_quantity']
                                ) {
                                    echo 'Menunggu Surat Jalan';
                                } else {
                                    echo e($statusLabels[$r['status']] ?? 'Dalam proses');
                                }
                                ?>
                            </td>


                            <td>

                                <?php if (!$isOwner): ?>


                                    <?php if ($r['status'] === 'open'): ?>

                                        <form method="POST">

                                            <?php csrf_field(); ?>

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="start"
                                            >

                                            <input
                                                type="hidden"
                                                name="id"
                                                value="<?= (int) $r['id'] ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="btn small primary"
                                            >
                                                Mulai Produksi
                                            </button>

                                        </form>


                                    <?php elseif (
                                        $r['status'] === 'in_progress' &&
                                        (int)$r['completed_quantity'] >= (int)$r['shortage_quantity']
                                    ): ?>

                                        <span>Menunggu Surat Jalan Gudang</span>


                                    <?php elseif (
                                        in_array($r['status'], ['in_progress', 'partial'], true) &&
                                        (int)$r['remaining_quantity'] > 0
                                    ): ?>

                                        <a
                                            href="production_input.php?request=<?= (int) $r['id'] ?>"
                                            class="btn small primary"
                                        >
                                            Buat Laporan Produksi
                                        </a>


                                    <?php elseif (
                                        in_array($r['status'], ['in_progress', 'partial'], true) &&
                                        (int)$r['remaining_quantity'] <= 0
                                    ): ?>
                                        <span>Menunggu penyelesaian verifikasi Gudang</span>

                                    <?php elseif (
                                        $r['status'] === 'fulfilled'
                                    ): ?>

                                        <span>Selesai</span>


                                    <?php else: ?>

                                        <span>-</span>

                                    <?php endif; ?>


                                <?php else: ?>

                                    <span>Monitoring</span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>


<section class="panel">
    <h2>Riwayat Permintaan Produksi</h2>
    <p class="hint">
        Permintaan yang seluruh barangnya sudah dikirim melalui Surat Jalan,
        atau yang dibatalkan, tersimpan di sini dan tidak lagi bercampur dengan daftar aktif.
    </p>

    <div style="overflow-x:auto;">
        <table>
            <thead>
                <tr>
                    <th>Nomor Nota</th>
                    <th>Produk</th>
                    <th>Kebutuhan</th>
                    <th>Sudah Dipenuhi Produksi</th>
                    <th>Sudah Dikirim Gudang</th>
                    <th>Status</th>
                    <th>Tanggal Selesai</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($historyRows)): ?>
                    <tr>
                        <td colspan="7" style="text-align:center;">
                            Belum ada permintaan produksi yang selesai atau dibatalkan.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($historyRows as $h): ?>
                        <tr>
                            <td><?= e($h['note_number'] ?: $h['document_number']) ?></td>
                            <td><?= e($h['code'] . ' - ' . $h['name']) ?></td>
                            <td><?= number_format((int)$h['shortage_quantity']) . ' ' . e($h['unit']) ?></td>
                            <td><?= number_format((int)$h['completed_quantity']) . ' ' . e($h['unit']) ?></td>
                            <td><?= number_format((int)$h['shipped_quantity']) . ' ' . e($h['unit']) ?></td>
                            <td>
                                <?php if ($h['status'] === 'fulfilled'): ?>
                                    <?php if ((int)$h['shipped_quantity'] >= (int)$h['goods_quantity']): ?>
                                        Pesanan selesai diproduksi dan dikirim
                                    <?php else: ?>
                                        Produksi selesai — menunggu / melanjutkan Surat Jalan Gudang
                                    <?php endif; ?>
                                <?php else: ?>
                                    Dibatalkan
                                <?php endif; ?>
                            </td>
                            <td><?= !empty($h['updated_at']) ? e(date('d/m/Y H:i', strtotime($h['updated_at']))) : '-' ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php require 'includes/footer.php'; ?>
