<?php
/**
 * Fungsi stok bersama.
 * Panggil hanya di dalam transaksi database setelah baris stocks dikunci.
 */

/**
 * Kolom alokasi hasil produksi: bagian yang memenuhi permintaan dan kelebihan
 * yang otomatis menjadi stok reguler. Ditambahkan aman pada instalasi lama.
 */
function ensure_production_allocation_schema(PDO $pdo): void
{
    $columns = [
        'accepted_request_quantity' => "INT UNSIGNED NOT NULL DEFAULT 0 AFTER accepted_quantity",
        'accepted_regular_quantity' => "INT UNSIGNED NOT NULL DEFAULT 0 AFTER accepted_request_quantity"
    ];

    foreach ($columns as $name => $definition) {
        $check = $pdo->prepare("SHOW COLUMNS FROM production_reports LIKE ?");
        $check->execute([$name]);
        if (!$check->fetch(PDO::FETCH_ASSOC)) {
            $pdo->exec("ALTER TABLE production_reports ADD COLUMN {$name} {$definition}");
        }
    }
}

function ensure_stock_row(PDO $pdo, int $productId): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO stocks (product_id, quantity)
         VALUES (?, 0)
         ON DUPLICATE KEY UPDATE product_id = VALUES(product_id)"
    );
    $stmt->execute([$productId]);

    $stmt = $pdo->prepare(
        "SELECT quantity FROM stocks WHERE product_id = ? FOR UPDATE"
    );
    $stmt->execute([$productId]);
    $value = $stmt->fetchColumn();

    if ($value === false) {
        throw new RuntimeException('Saldo stok produk tidak dapat dibaca.');
    }

    return (int)$value;
}

/**
 * Setelah stok masuk, alokasikan pesanan yang menunggu bila saldo tersedia.
 * Tidak mengurangi stok fisik. Pengurangan fisik hanya dilakukan saat Surat Jalan diterbitkan.
 */
function allocate_stock_to_waiting_requests(
    PDO $pdo,
    int $productId,
    int $balance,
    int $warehouseUserId
): void {
    $stmt = $pdo->prepare(
        "SELECT
            gr.id, gr.quantity, gr.shipped_quantity, gr.status,
            EXISTS (
                SELECT 1 FROM finishing_requests fr
                WHERE fr.goods_request_id = gr.id
                  AND fr.status NOT IN ('verified', 'cancelled')
            ) AS has_finishing
         FROM goods_requests gr
         WHERE gr.product_id = ?
           AND gr.status IN ('waiting', 'in_progress', 'verified', 'partial')
         ORDER BY gr.id ASC
         FOR UPDATE"
    );
    $stmt->execute([$productId]);
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $allocated = 0;
    foreach ($requests as $request) {
        $alreadyReserved = in_array($request['status'], ['verified', 'partial'], true)
            || ($request['status'] === 'in_progress' && (int)$request['has_finishing'] === 1);

        if ($alreadyReserved) {
            $allocated += max(
                0,
                (int)$request['quantity'] - (int)$request['shipped_quantity']
            );
        }
    }

    $available = max(0, $balance - $allocated);

    foreach ($requests as $request) {
        if (!in_array($request['status'], ['waiting', 'in_progress'], true)) {
            continue;
        }

        // Finishing yang sedang berjalan sudah memegang alokasi barang polos.
        if ($request['status'] === 'in_progress' && (int)$request['has_finishing'] === 1) {
            continue;
        }

        $needed = max(
            0,
            (int)$request['quantity'] - (int)$request['shipped_quantity']
        );

        if ($needed < 1 || $available < $needed) {
            continue;
        }

        $colorStmt = $pdo->prepare(
            "SELECT cni.head_color, cni.body_color
             FROM goods_requests gr
             LEFT JOIN client_note_items cni ON cni.id = gr.client_note_item_id
             WHERE gr.id = ?"
        );
        $colorStmt->execute([(int)$request['id']]);
        $color = $colorStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $headColor = trim((string)($color['head_color'] ?? ''));
        $bodyColor = trim((string)($color['body_color'] ?? ''));
        $needsFinishing = $headColor !== '' || $bodyColor !== '';

        if ($needsFinishing) {
            $insert = $pdo->prepare(
                "INSERT INTO finishing_requests
                    (goods_request_id, quantity, status, created_by)
                 VALUES (?, ?, 'waiting', ?)
                 ON DUPLICATE KEY UPDATE
                    quantity = VALUES(quantity),
                    status = CASE
                        WHEN finishing_requests.status = 'verified' THEN 'verified'
                        ELSE 'waiting'
                    END"
            );
            $insert->execute([
                (int)$request['id'],
                $needed,
                $warehouseUserId
            ]);

            $pdo->prepare(
                "UPDATE goods_requests
                 SET status = 'in_progress'
                 WHERE id = ? AND status IN ('waiting', 'in_progress')"
            )->execute([(int)$request['id']]);
        } else {
            $pdo->prepare(
                "UPDATE goods_requests
                 SET status = 'verified'
                 WHERE id = ? AND status IN ('waiting', 'in_progress')"
            )->execute([(int)$request['id']]);
        }

        $available -= $needed;
    }
}


/**
 * Menyelaraskan alokasi laporan produksi yang sudah disetujui Gudang.
 * Fungsi ini tidak menambah/mengurangi stok fisik; hanya memperbaiki
 * pembagian hasil produksi antara pemenuhan permintaan dan stok reguler.
 */
function reconcile_production_request_allocations(PDO $pdo): void
{
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        ensure_production_allocation_schema($pdo);

        $requests = $pdo->query(
            "SELECT id, shortage_quantity, status, completed_quantity, completed_report_id
             FROM production_requests
             WHERE status <> 'cancelled'
             ORDER BY id ASC
             FOR UPDATE"
        )->fetchAll(PDO::FETCH_ASSOC);

        $reportStmt = $pdo->prepare(
            "SELECT id, COALESCE(accepted_quantity, good_quantity) AS accepted_good
             FROM production_reports
             WHERE production_request_id = ?
               AND status = 'accepted'
             ORDER BY id ASC
             FOR UPDATE"
        );

        $updateReport = $pdo->prepare(
            "UPDATE production_reports
             SET accepted_request_quantity = ?,
                 accepted_regular_quantity = ?
             WHERE id = ?
               AND (
                    accepted_request_quantity <> ?
                    OR accepted_regular_quantity <> ?
               )"
        );

        $updateRequest = $pdo->prepare(
            "UPDATE production_requests
             SET completed_quantity = ?,
                 completed_report_id = ?,
                 status = ?,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?"
        );

        foreach ($requests as $request) {
            $target = max(0, (int)$request['shortage_quantity']);
            $reportStmt->execute([(int)$request['id']]);
            $reports = $reportStmt->fetchAll(PDO::FETCH_ASSOC);

            // Jangan menghapus progres lama pada permintaan yang belum memiliki
            // relasi laporan (data historis sebelum integrasi alokasi).
            $completed = empty($reports) ? (int)$request['completed_quantity'] : 0;
            $lastAllocatedReportId = empty($reports)
                ? ($request['completed_report_id'] !== null ? (int)$request['completed_report_id'] : null)
                : null;

            foreach ($reports as $report) {
                $good = max(0, (int)$report['accepted_good']);
                $allocation = min($good, max(0, $target - $completed));
                $regular = $good - $allocation;

                $updateReport->execute([
                    $allocation,
                    $regular,
                    (int)$report['id'],
                    $allocation,
                    $regular
                ]);

                if ($allocation > 0) {
                    $lastAllocatedReportId = (int)$report['id'];
                    $completed += $allocation;
                }
            }

            if ($target > 0 && $completed >= $target) {
                $newStatus = 'fulfilled';
            } elseif ($completed > 0) {
                $newStatus = 'partial';
            } elseif (in_array($request['status'], ['in_progress', 'partial', 'fulfilled'], true)) {
                $newStatus = 'in_progress';
            } else {
                $newStatus = 'open';
            }

            $updateRequest->execute([
                $completed,
                $lastAllocatedReportId,
                $newStatus,
                (int)$request['id']
            ]);
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
