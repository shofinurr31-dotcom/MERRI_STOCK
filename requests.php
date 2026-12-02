
<?php

require_once 'config/database.php';
require_once 'includes/auth.php';
require_once 'includes/stock_helpers.php';

require_role('warehouse', 'owner');
ensure_production_allocation_schema($pdo);
reconcile_production_request_allocations($pdo);

// Sinkronkan nota terkirim yang belum memiliki baris permintaan Gudang (termasuk nota lama).
sync_client_note_requests($pdo);

$isOwner = in_array(role(), ['owner','superadmin'], true);


// =====================================================
// PROSES AKSI POST
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($isOwner) {
        http_response_code(403);
        exit('Owner hanya dapat memantau permintaan barang.');
    }

    verify_csrf();

    $action = $_POST['action'] ?? '';

    try {

        if ($action !== 'verify') {
            throw new RuntimeException('Aksi tidak dikenal.');
        }

        $id = (int) ($_POST['id'] ?? 0);

        if ($id < 1) {
            throw new RuntimeException('ID permintaan tidak valid.');
        }

        $pdo->beginTransaction();


        // ---------------------------------------------
        // 1. KUNCI PERMINTAAN BARANG
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "SELECT *
             FROM goods_requests
             WHERE id = ?
             FOR UPDATE"
        );

        $stmt->execute([$id]);

        $request = $stmt->fetch();

        if (!$request || $request['status'] !== 'draft') {
            throw new RuntimeException(
                'Permintaan tidak ditemukan atau sudah diproses.'
            );
        }


        // ---------------------------------------------
        // 2. KUNCI PRODUK AGAR PEMERIKSAAN STOK
        //    PRODUK YANG SAMA BERJALAN BERURUTAN
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "SELECT id
             FROM products
             WHERE id = ?
             FOR UPDATE"
        );

        $stmt->execute([$request['product_id']]);

        if (!$stmt->fetch()) {
            throw new RuntimeException('Produk tidak ditemukan.');
        }


        // ---------------------------------------------
        // 3. AMBIL STOK FISIK
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "SELECT quantity
             FROM stocks
             WHERE product_id = ?
             FOR UPDATE"
        );

        $stmt->execute([$request['product_id']]);

        $stock = $stmt->fetchColumn();

        $physicalStock = $stock === false
            ? 0
            : (int) $stock;


        // ---------------------------------------------
        // 4. HITUNG STOK YANG SUDAH DIALOKASIKAN
        //    UNTUK PESANAN LAIN
        // ---------------------------------------------

        $stmt = $pdo->prepare(
            "SELECT COALESCE(
                SUM(quantity - shipped_quantity), 0
             )
             FROM goods_requests
             WHERE product_id = ?
             AND (
                status IN ('verified', 'partial')
                OR (status='in_progress' AND EXISTS (
                    SELECT 1 FROM finishing_requests fr
                    WHERE fr.goods_request_id=goods_requests.id
                    AND fr.status NOT IN ('verified','cancelled')
                ))
             )
             AND id <> ?"
        );

        $stmt->execute([
            $request['product_id'],
            $id
        ]);

        $allocatedStock = (int) $stmt->fetchColumn();

        $availableStock = max(
            0,
            $physicalStock - $allocatedStock
        );


        // ---------------------------------------------
        // 5. HITUNG KEBUTUHAN DAN KEKURANGAN
        // ---------------------------------------------

        $required = (int) $request['quantity'];

        $shipped = (int) $request['shipped_quantity'];

        $remaining = max(0, $required - $shipped);

        if ($remaining < 1) {
            throw new RuntimeException(
                'Permintaan sudah terpenuhi.'
            );
        }


        // ---------------------------------------------
        // 6. JIKA STOK MENCUKUPI
        // ---------------------------------------------

        if ($availableStock >= $remaining) {

            // Warna hanya diterapkan saat ada pesanan yang memintanya.
            $colorStmt = $pdo->prepare(
                "SELECT head_color, body_color
                 FROM client_note_items
                 WHERE id = ?"
            );
            $colorStmt->execute([$request['client_note_item_id'] ?? 0]);
            $color = $colorStmt->fetch() ?: [];
            $needsFinishing = trim((string)($color['head_color'] ?? '')) !== ''
                || trim((string)($color['body_color'] ?? '')) !== '';

            if ($needsFinishing) {
                $stmt = $pdo->prepare(
                    "INSERT INTO finishing_requests
                     (goods_request_id, quantity, status, created_by)
                     VALUES (?, ?, 'waiting', ?)
                     ON DUPLICATE KEY UPDATE
                        quantity = VALUES(quantity),
                        status = IF(status='verified','verified','waiting')"
                );
                $stmt->execute([$id, $remaining, $_SESSION['user_id']]);

                $stmt = $pdo->prepare(
                    "UPDATE goods_requests SET status='in_progress' WHERE id=? AND status='draft'"
                );
                $stmt->execute([$id]);
                $message = 'Stok produk polos mencukupi. Permintaan diteruskan ke Tim Produksi untuk finishing sesuai warna pesanan.';
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE goods_requests SET status='verified' WHERE id=? AND status='draft'"
                );
                $stmt->execute([$id]);
                $message = 'Stok mencukupi. Permintaan siap diproses untuk Surat Jalan.';
            }

            $type = 'success';
        }


        // ---------------------------------------------
        // 7. JIKA STOK KURANG
        // ---------------------------------------------

        else {

            $shortage = $remaining - $availableStock;

            $stmt = $pdo->prepare(
                "UPDATE goods_requests
                 SET status = 'waiting'
                 WHERE id = ?
                 AND status = 'draft'"
            );

            $stmt->execute([$id]);


            // Cek permintaan produksi yang masih aktif.
            $stmt = $pdo->prepare(
                "SELECT id
                 FROM production_requests
                 WHERE goods_request_id = ?
                 AND status NOT IN ('fulfilled', 'cancelled')
                 LIMIT 1
                 FOR UPDATE"
            );

            $stmt->execute([$id]);

            $existing = $stmt->fetch();


            if (!$existing) {

                $stmt = $pdo->prepare(
                    "INSERT INTO production_requests
                    (
                        goods_request_id,
                        product_id,
                        shortage_quantity,
                        status,
                        created_by
                    )
                    VALUES (?, ?, ?, 'open', ?)"
                );

                $stmt->execute([
                    $id,
                    $request['product_id'],
                    $shortage,
                    $_SESSION['user_id']
                ]);

            } else {

                // Perbarui kebutuhan apabila permintaan
                // produksi aktif sudah tersedia.
                $stmt = $pdo->prepare(
                    "UPDATE production_requests
                     SET shortage_quantity = ?
                     WHERE id = ?"
                );

                $stmt->execute([
                    $shortage,
                    $existing['id']
                ]);
            }


            $message =
                "Stok tersedia $availableStock unit. " .
                "Kekurangan $shortage unit. " .
                "Permintaan produksi diteruskan.";

            $type = 'warning';

        }


        $pdo->commit();

        flash($message, $type);

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        flash(friendly_error_message($e), 'error');
    }

    redirect('requests.php');
}


// =====================================================
// AMBIL DAFTAR PERMINTAAN BARANG
// =====================================================

$stmt = $pdo->query(
    "SELECT
        gr.*,
        p.code,
        p.name,
        p.unit,
        cni.head_color,
        cni.body_color,
        cn.note_number,
        cn.client_name,
        cn.project_name,
        fr.status AS finishing_status,
        pr.id AS production_request_id,
        COALESCE(pr.shortage_quantity, 0) AS production_target_quantity,
        COALESCE(pr.completed_quantity, 0) AS production_completed_quantity,
        GREATEST(
            COALESCE(pr.shortage_quantity, 0) - COALESCE(pr.completed_quantity, 0),
            0
        ) AS production_remaining_quantity,
        GREATEST(
            gr.quantity - gr.shipped_quantity,
            0
        ) AS remaining_quantity
     FROM goods_requests gr
     JOIN products p
        ON p.id = gr.product_id
     LEFT JOIN client_note_items cni
        ON cni.id = gr.client_note_item_id
     LEFT JOIN client_notes cn
        ON cn.id = cni.client_note_id
     LEFT JOIN finishing_requests fr
        ON fr.goods_request_id = gr.id
     LEFT JOIN production_requests pr
        ON pr.goods_request_id = gr.id
     ORDER BY gr.id DESC"
);

$rows = $stmt->fetchAll();


$page_title = 'Surat Permintaan Barang';

require 'includes/header.php';

?>


<!-- =================================================
     JUDUL HALAMAN
================================================== -->

<div class="page-title">

    <div>

        <h1>Surat Permintaan Barang</h1>

        <p>
            Daftar permintaan yang otomatis masuk setelah Owner mengirim nota. Gudang cukup memeriksa ketersediaan stok dan menyetujui permintaan; tidak perlu menerima atau memasukkan nota ulang.
        </p>

    </div>

</div>


<!-- =================================================
     DAFTAR PERMINTAAN - TAMPILAN VERTIKAL
================================================== -->

<section class="panel request-list-panel">

    <div class="request-list-heading">
        <h2>Daftar Kebutuhan Barang</h2>
        <span class="muted"><?= count($rows) ?> permintaan</span>
    </div>

    <div class="request-card-list">

        <?php if (empty($rows)): ?>

            <div class="request-empty">
                Belum ada permintaan barang. Nota yang dikirim Owner akan otomatis tercatat di halaman ini.
            </div>

        <?php else: ?>

            <?php foreach ($rows as $r): ?>
                <?php
                $requestStatusLabels = [
                    'draft' => 'Menunggu persetujuan Gudang',
                    'verified' => 'Stok cukup – siap dikirim',
                    'waiting' => 'Menunggu pemenuhan produksi',
                    'in_progress' => 'Proses finishing',
                    'partial' => 'Sebagian sudah dikirim',
                    'fulfilled' => 'Terpenuhi',
                    'closed' => 'Ditutup'
                ];
                $requestStatus = $requestStatusLabels[$r['status']] ?? ucfirst(str_replace('_', ' ', $r['status']));
                ?>

                <article class="request-card">
                    <div class="request-card-top">
                        <div>
                            <div class="request-note-number">
                                <?= e($r['note_number'] ?? $r['document_number']) ?>
                            </div>
                            <div class="request-client">
                                <?= e($r['client_name'] ?? '-') ?>
                                <?php if (!empty($r['project_name'])): ?>
                                    <span>· <?= e($r['project_name']) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <span class="request-status"><?= e($requestStatus) ?></span>
                    </div>

                    <div class="request-product">
                        <span class="request-field-label">Produk</span>
                        <strong><?= e($r['code'] . ' - ' . $r['name']) ?></strong>
                    </div>

                    <div class="request-card-details">
                        <div class="request-detail">
                            <span class="request-field-label">Warna Kepalaan</span>
                            <strong><?= e($r['head_color'] ?: 'Tanpa warna') ?></strong>
                        </div>
                        <div class="request-detail">
                            <span class="request-field-label">Warna Full Body</span>
                            <strong><?= e($r['body_color'] ?: 'Tanpa warna') ?></strong>
                        </div>
                        <div class="request-detail">
                            <span class="request-field-label">Jumlah Pesanan</span>
                            <strong><?= number_format((int)$r['quantity']) ?> <?= e($r['unit']) ?></strong>
                        </div>
                        <div class="request-detail">
                            <span class="request-field-label">Sudah Dipenuhi Produksi</span>
                            <strong><?= $r['production_request_id'] !== null ? number_format((int)$r['production_completed_quantity']) . ' PCS' : '-' ?></strong>
                        </div>
                        <div class="request-detail">
                            <span class="request-field-label">Sisa Produksi</span>
                            <strong><?= $r['production_request_id'] !== null ? number_format((int)$r['production_remaining_quantity']) . ' PCS' : 'Tidak perlu produksi' ?></strong>
                        </div>
                        <div class="request-detail">
                            <span class="request-field-label">Sudah Dikirim</span>
                            <strong><?= number_format((int)$r['shipped_quantity']) ?> <?= e($r['unit']) ?></strong>
                        </div>
                        <div class="request-detail request-detail-emphasis">
                            <span class="request-field-label">Sisa Pesanan</span>
                            <strong><?= number_format((int)$r['remaining_quantity']) ?> <?= e($r['unit']) ?></strong>
                        </div>
                    </div>

                    <div class="request-card-action">
                        <?php if (!$isOwner && $r['status'] === 'draft'): ?>
                            <form method="POST">
                                <?php csrf_field(); ?>
                                <input type="hidden" name="action" value="verify">
                                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                                <button type="submit" class="btn small primary">
                                    Setujui &amp; Periksa Stok
                                </button>
                            </form>
                        <?php elseif (!$isOwner && in_array($r['status'], ['verified', 'partial'], true)): ?>
                            <a href="deliveries.php?request=<?= (int) $r['id'] ?>" class="btn small">
                                Buat Surat Jalan
                            </a>
                        <?php elseif (in_array($r['status'], ['waiting', 'in_progress'], true)): ?>
                            <span><?= !empty($r['finishing_status']) ? 'Menunggu Finishing' : 'Menunggu Produksi' ?></span>
                        <?php elseif ($r['status'] === 'fulfilled'): ?>
                            <span>Selesai</span>
                        <?php else: ?>
                            <span><?= $isOwner ? 'Monitoring' : '-' ?></span>
                        <?php endif; ?>
                    </div>
                </article>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>
</section>

<style>
.request-list-panel { overflow: visible; }
.request-list-heading {
    display:flex; align-items:center; justify-content:space-between;
    gap:12px; flex-wrap:wrap; margin-bottom:18px;
}
.request-list-heading h2 { margin:0; }
.request-card-list { display:flex; flex-direction:column; gap:16px; }
.request-card {
    border:1px solid #dbe4ea; border-radius:14px; background:#fff;
    padding:20px; min-width:0; box-shadow:0 3px 12px rgba(15,45,65,.045);
}
.request-card-top {
    display:flex; align-items:flex-start; justify-content:space-between;
    gap:16px; padding-bottom:14px; border-bottom:1px solid #e7edf1;
}
.request-note-number { color:#063b55; font-size:1.05rem; font-weight:800; }
.request-client { margin-top:5px; color:#526575; }
.request-client span { color:#718291; }
.request-status {
    display:inline-flex; padding:7px 11px; border-radius:20px;
    background:#edf3f6; color:#24475b; font-size:.88rem; font-weight:700;
    text-align:center;
}
.request-product { display:flex; flex-direction:column; gap:5px; padding:15px 0; }
.request-field-label { display:block; color:#718291; font-size:.84rem; }
.request-product strong { color:#183c50; }
.request-card-details {
    display:grid; grid-template-columns:repeat(4,minmax(0,1fr));
    gap:14px; padding:14px 0; border-top:1px solid #e7edf1;
}
.request-detail { min-width:0; display:flex; flex-direction:column; gap:5px; }
.request-detail strong { color:#263e4d; overflow-wrap:anywhere; }
.request-detail-emphasis {
    padding:10px 12px; border-radius:9px; background:#f0f6fa;
}
.request-card-action {
    display:flex; justify-content:flex-end; align-items:center;
    padding-top:15px; border-top:1px solid #e7edf1;
}
.request-card-action form { margin:0; }
.request-empty {
    padding:28px 18px; text-align:center; color:#647887;
    background:#f5f8fa; border-radius:10px;
}
@media (max-width: 900px) {
    .request-card-details { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
@media (max-width: 560px) {
    .request-card { padding:15px; }
    .request-card-top { flex-direction:column; }
    .request-status { align-self:flex-start; }
    .request-card-details { grid-template-columns:1fr 1fr; gap:12px; }
    .request-card-action, .request-card-action form, .request-card-action .btn {
        width:100%;
    }
    .request-card-action .btn { justify-content:center; text-align:center; }
}
</style>


<?php require 'includes/footer.php'; ?>
