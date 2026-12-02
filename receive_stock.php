
<?php

require_once 'config/database.php';
require_once 'includes/auth.php';

require_role('warehouse');


// =====================================================
// PENERIMAAN STOK HASIL PRODUKSI
// =====================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('verify_production.php');
}

verify_csrf();

$id = (int) ($_POST['id'] ?? 0);


try {

    if ($id < 1) {
        throw new RuntimeException('ID laporan tidak valid.');
    }

    $pdo->beginTransaction();


    // =================================================
    // 1. KUNCI LAPORAN PRODUKSI
    // =================================================

    $stmt = $pdo->prepare(
        "SELECT *
         FROM production_reports
         WHERE id = ?
         FOR UPDATE"
    );

    $stmt->execute([$id]);

    $report = $stmt->fetch();

    if (!$report || $report['status'] !== 'accepted') {
        throw new RuntimeException(
            'Laporan tidak ditemukan atau belum disetujui Gudang.'
        );
    }


    // =================================================
    // 2. VALIDASI JUMLAH FISIK YANG DISETUJUI
    // =================================================

    $qty = filter_var(
        $report['accepted_quantity'],
        FILTER_VALIDATE_INT
    );

    if (
        $qty === false ||
        $qty < 1 ||
        $qty > (int) $report['good_quantity']
    ) {
        throw new RuntimeException(
            'Jumlah stok yang disetujui tidak valid.'
        );
    }


    // =================================================
    // 3. CEGAH PENERIMAAN GANDA
    // =================================================

    $reference = 'PROD-' . $id;

    $stmt = $pdo->prepare(
        "SELECT id
         FROM stock_movements
         WHERE reference = ?
         AND movement_type = 'IN'
         LIMIT 1
         FOR UPDATE"
    );

    $stmt->execute([$reference]);

    if ($stmt->fetch()) {
        throw new RuntimeException(
            'Penerimaan stok untuk laporan ini sudah tercatat.'
        );
    }


    // =================================================
    // 4. KUNCI PRODUK
    // =================================================

    $stmt = $pdo->prepare(
        "SELECT id
         FROM products
         WHERE id = ?
         FOR UPDATE"
    );

    $stmt->execute([$report['product_id']]);

    if (!$stmt->fetch()) {
        throw new RuntimeException('Produk tidak ditemukan.');
    }


    // =================================================
    // 5. VALIDASI PERMINTAAN PRODUKSI
    // =================================================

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
            (int) $productionRequest['product_id']
                !== (int) $report['product_id']
        ) {
            throw new RuntimeException(
                'Hubungan laporan dengan permintaan produksi tidak valid.'
            );
        }

        $completed = (int) $productionRequest['completed_quantity'];

        $target = (int) $productionRequest['shortage_quantity'];

        if (
            $completed + $qty > $target ||
            $productionRequest['status'] === 'fulfilled' ||
            $productionRequest['status'] === 'cancelled'
        ) {
            throw new RuntimeException(
                'Penerimaan akan melebihi kebutuhan produksi atau permintaan sudah tidak aktif.'
            );
        }
    }


    // =================================================
    // 6. SIAPKAN SALDO STOK
    // =================================================

    $stmt = $pdo->prepare(
        "INSERT INTO stocks (product_id, quantity)
         VALUES (?, 0)
         ON DUPLICATE KEY UPDATE
         product_id = VALUES(product_id)"
    );

    $stmt->execute([
        $report['product_id']
    ]);


    $stmt = $pdo->prepare(
        "SELECT quantity
         FROM stocks
         WHERE product_id = ?
         FOR UPDATE"
    );

    $stmt->execute([
        $report['product_id']
    ]);

    $balance = (int) $stmt->fetchColumn();


    // =================================================
    // 7. TAMBAHKAN STOK SESUAI HASIL YANG DITERIMA
    // =================================================

    $newBalance = $balance + $qty;

    $stmt = $pdo->prepare(
        "UPDATE stocks
         SET quantity = ?
         WHERE product_id = ?"
    );

    $stmt->execute([
        $newBalance,
        $report['product_id']
    ]);


    // =================================================
    // 8. CATAT MUTASI STOK MASUK
    // =================================================

    $stmt = $pdo->prepare(
        "INSERT INTO stock_movements
        (
            product_id,
            movement_type,
            quantity,
            balance_after,
            reference,
            note,
            created_by
        )
        VALUES (?, 'IN', ?, ?, ?, ?, ?)"
    );

    $stmt->execute([
        $report['product_id'],
        $qty,
        $newBalance,
        $reference,
        'Penerimaan laporan produksi #' . $id,
        $_SESSION['user_id']
    ]);


    // =================================================
    // 9. PERBARUI PEMENUHAN PERMINTAAN PRODUKSI
    // =================================================

    if ($productionRequest) {

        $completed = (int) $productionRequest['completed_quantity']
                   + $qty;

        $target = (int) $productionRequest['shortage_quantity'];

        $status = $completed >= $target
            ? 'fulfilled'
            : 'partial';

        $stmt = $pdo->prepare(
            "UPDATE production_requests
             SET completed_quantity = ?,
                 completed_report_id = ?,
                 status = ?
             WHERE id = ?"
        );

        $stmt->execute([
            $completed,
            $id,
            $status,
            $productionRequest['id']
        ]);
    }


    // =================================================
    // 10. KUNCI PERMINTAAN BARANG GUDANG
    // =================================================

    $stmt = $pdo->prepare(
        "SELECT
            id,
            quantity,
            shipped_quantity,
            status,
            EXISTS(
                SELECT 1 FROM finishing_requests fr
                WHERE fr.goods_request_id=goods_requests.id
                AND fr.status NOT IN ('verified','cancelled')
            ) AS has_finishing
         FROM goods_requests
         WHERE product_id = ?
         AND status IN (
             'waiting',
             'in_progress',
             'verified',
             'partial'
         )
         ORDER BY id ASC
         FOR UPDATE"
    );

    $stmt->execute([
        $report['product_id']
    ]);

    $goodsRequests = $stmt->fetchAll();


    // =================================================
    // 11. HITUNG STOK YANG SUDAH DIALOKASIKAN
    // =================================================

    $allocatedStock = 0;

    foreach ($goodsRequests as $gr) {

        if (in_array(
            $gr['status'],
            ['verified', 'partial'],
            true
        ) || ($gr['status'] === 'in_progress' && (int)$gr['has_finishing'] === 1)) {

            $remaining = max(
                0,
                (int) $gr['quantity']
                - (int) $gr['shipped_quantity']
            );

            $allocatedStock += $remaining;
        }
    }


    // =================================================
    // 12. HITUNG STOK YANG BENAR-BENAR TERSEDIA
    // =================================================

    $availableStock = max(
        0,
        $newBalance - $allocatedStock
    );


    // =================================================
    // 13. ALOKASIKAN STOK KE PESANAN YANG MENUNGGU
    // =================================================

    foreach ($goodsRequests as $gr) {

        if (!in_array(
            $gr['status'],
            ['waiting', 'in_progress'],
            true
        )) {
            continue;
        }

        $need = max(
            0,
            (int) $gr['quantity']
            - (int) $gr['shipped_quantity']
        );

        if ($need < 1) {
            continue;
        }


        // Hanya ubah menjadi verified jika seluruh
        // kebutuhan yang tersisa sudah tersedia.

        if ($availableStock >= $need) {

            // Bila baris nota meminta warna, stok polos harus melewati finishing.
            $colorStmt = $pdo->prepare(
                "SELECT cni.head_color, cni.body_color
                 FROM goods_requests gr
                 LEFT JOIN client_note_items cni ON cni.id=gr.client_note_item_id
                 WHERE gr.id=?"
            );
            $colorStmt->execute([$gr['id']]);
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
                $stmt->execute([$gr['id'], $need, $_SESSION['user_id']]);

                $stmt = $pdo->prepare(
                    "UPDATE goods_requests SET status='in_progress'
                     WHERE id=? AND status IN ('waiting','in_progress')"
                );
                $stmt->execute([$gr['id']]);
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE goods_requests SET status='verified'
                     WHERE id=? AND status IN ('waiting','in_progress')"
                );
                $stmt->execute([$gr['id']]);
            }

            $availableStock -= $need;
        }

    }


    // =================================================
    // 14. SELESAIKAN TRANSAKSI
    // =================================================

    $pdo->commit();

    flash(
        "Stok berhasil diterima sebanyak $qty unit. Saldo stok sekarang $newBalance unit.",
        'success'
    );


} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    flash(friendly_error_message($e), 'error');
}


redirect('verify_production.php');
