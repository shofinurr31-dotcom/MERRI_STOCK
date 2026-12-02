<?php
/**
 * Penyimpanan terpisah untuk paving gagal/cacat.
 * Barang gagal tidak pernah masuk ke stok paving normal.
 */
function ensure_failed_stock_schema(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }

    $column = $pdo->query("SHOW COLUMNS FROM production_reports LIKE 'accepted_failed_quantity'")->fetch(PDO::FETCH_ASSOC);
    if (!$column) {
        $pdo->exec("ALTER TABLE production_reports ADD COLUMN accepted_failed_quantity INT UNSIGNED NULL DEFAULT NULL AFTER accepted_quantity");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS failed_stocks (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL UNIQUE,
            quantity INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_failed_stocks_product
                FOREIGN KEY (product_id) REFERENCES products(id)
                ON UPDATE CASCADE ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS failed_stock_movements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            movement_type ENUM('IN','SALE','DISPOSE','ADJUST_IN','ADJUST_OUT') NOT NULL,
            quantity INT UNSIGNED NOT NULL,
            balance_after INT UNSIGNED NOT NULL,
            reference VARCHAR(100) NOT NULL,
            note TEXT NULL,
            created_by INT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_failed_reference_type (reference, movement_type),
            KEY idx_failed_product_date (product_id, created_at),
            CONSTRAINT fk_failed_movements_product
                FOREIGN KEY (product_id) REFERENCES products(id)
                ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT fk_failed_movements_user
                FOREIGN KEY (created_by) REFERENCES users(id)
                ON UPDATE CASCADE ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");


    // Kolom pembatalan penerimaan menjaga jejak audit saat Owner mengoreksi
    // laporan barang gagal yang ternyata tercatat ganda/salah.
    $voidColumns = [
        'voided_at' => 'DATETIME NULL DEFAULT NULL',
        'voided_by' => 'INT NULL DEFAULT NULL',
        'void_reason' => 'TEXT NULL'
    ];
    foreach ($voidColumns as $columnName => $definition) {
        $check = $pdo->prepare("SHOW COLUMNS FROM failed_stock_movements LIKE ?");
        $check->execute([$columnName]);
        if (!$check->fetch(PDO::FETCH_ASSOC)) {
            $pdo->exec("ALTER TABLE failed_stock_movements ADD COLUMN {$columnName} {$definition}");
        }
    }

    $ready = true;
}

function ensure_failed_stock_row(PDO $pdo, int $productId): int
{
    $stmt = $pdo->prepare(
        "INSERT INTO failed_stocks (product_id, quantity)
         VALUES (?, 0)
         ON DUPLICATE KEY UPDATE product_id = VALUES(product_id)"
    );
    $stmt->execute([$productId]);

    $stmt = $pdo->prepare("SELECT quantity FROM failed_stocks WHERE product_id = ? FOR UPDATE");
    $stmt->execute([$productId]);
    $quantity = $stmt->fetchColumn();

    if ($quantity === false) {
        throw new RuntimeException('Jumlah barang gagal tidak dapat dibaca.');
    }

    return (int)$quantity;
}

function failed_movement_label(string $type): string
{
    return [
        'IN' => 'Barang gagal diterima dari Produksi',
        'SALE' => 'Terjual sebagai barang kualitas rendah',
        'DISPOSE' => 'Dibuang / dimusnahkan',
        'ADJUST_IN' => 'Penambahan stok barang gagal',
        'ADJUST_OUT' => 'Pengurangan stok barang gagal'
    ][$type] ?? 'Perubahan stok barang gagal';
}


/**
 * Form pemeriksaan fisik berkala Gudang.
 * Persetujuan Owner memindahkan stok dari barang baik ke barang gagal.
 */
function ensure_stock_inspection_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS stock_inspections (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            inspection_date DATE NOT NULL,
            damaged_quantity INT UNSIGNED NOT NULL,
            actual_damaged_quantity INT UNSIGNED NULL DEFAULT NULL,
            notes TEXT NULL,
            status ENUM('pending','approved','returned') NOT NULL DEFAULT 'pending',
            created_by INT NOT NULL,
            verified_by INT NULL,
            verified_at DATETIME NULL,
            verification_note TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_stock_inspection_status (status),
            KEY idx_stock_inspection_product_date (product_id, inspection_date),
            CONSTRAINT fk_stock_inspection_product FOREIGN KEY (product_id)
                REFERENCES products(id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT fk_stock_inspection_creator FOREIGN KEY (created_by)
                REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT,
            CONSTRAINT fk_stock_inspection_verifier FOREIGN KEY (verified_by)
                REFERENCES users(id) ON UPDATE CASCADE ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}
