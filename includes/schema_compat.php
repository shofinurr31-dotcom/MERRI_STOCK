<?php
/**
 * Kompatibilitas skema untuk instalasi Merriena Jaya yang database-nya
 * berasal dari dump lama. Menambahkan kolom yang dibutuhkan alur nota
 * tanpa menghapus atau mengubah data transaksi yang sudah ada.
 */
function ensure_column_exists(PDO $pdo, string $table, string $column, string $definition): void
{
    // Nama tabel/kolom berasal dari daftar tetap di bawah, bukan input pengguna.
    $check = $pdo->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND COLUMN_NAME = ?"
    );
    $check->execute([$table, $column]);

    if ((int)$check->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

function ensure_note_schema(PDO $pdo): void
{
    // Kolom yang digunakan oleh notes.php dan sinkronisasi permintaan Gudang.
    $columns = [
        'client_notes' => [
            'project_name' => 'VARCHAR(200) NULL AFTER `client_name`',
        ],
        'products' => [
            'product_type' => "VARCHAR(80) NULL AFTER `code`",
            'dimension_4_cm' => 'DECIMAL(8,2) NULL AFTER `thickness_cm`',
            'pieces_per_m2' => 'DECIMAL(10,2) NULL AFTER `unit`',
            'pieces_per_m1' => 'DECIMAL(10,2) NULL AFTER `pieces_per_m2`',
        ],
        'client_note_items' => [
            'price_per_piece' => 'DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER `body_color`',
            'negotiated_price_per_piece' => 'DECIMAL(15,2) NULL DEFAULT NULL AFTER `price_per_piece`',
            'color_price_base_per_piece' => 'DECIMAL(14,2) NULL DEFAULT NULL AFTER `negotiated_price_per_piece`',
            'color_extra_per_piece' => 'DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER `color_price_base_per_piece`',
            'pcs_per_unit' => 'DECIMAL(10,2) NULL DEFAULT NULL AFTER `color_extra_per_piece`',
            'price_per_unit' => 'DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER `pcs_per_unit`',
            'line_total' => 'DECIMAL(16,2) NOT NULL DEFAULT 0 AFTER `price_per_unit`',
        ],
        'goods_requests' => [
            'client_note_item_id' => 'INT(11) NULL DEFAULT NULL',
            'shipped_quantity' => 'INT(10) UNSIGNED NOT NULL DEFAULT 0',
            'received_note_at' => 'DATETIME NULL DEFAULT NULL',
        ],
    ];

    foreach ($columns as $table => $tableColumns) {
        foreach ($tableColumns as $column => $definition) {
            ensure_column_exists($pdo, $table, $column, $definition);
        }
    }

    // Nilai jenis produk lama dipertahankan sebagai Paving Stone agar tetap terbaca.
    $pdo->exec(
        "UPDATE products
         SET product_type = 'Paving Stone'
         WHERE product_type IS NULL OR TRIM(product_type) = ''"
    );
}
