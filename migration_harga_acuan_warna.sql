-- Tambahkan harga acuan warna per PCS pada detail nota.
-- Jalankan sekali melalui phpMyAdmin pada database sistem.
SET @db_name = DATABASE();
SET @has_color_base = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name
      AND TABLE_NAME = 'client_note_items'
      AND COLUMN_NAME = 'color_price_base_per_piece'
);
SET @q = IF(
    @has_color_base = 0,
    'ALTER TABLE client_note_items ADD COLUMN color_price_base_per_piece DECIMAL(14,2) NULL AFTER negotiated_price_per_piece',
    'SELECT ''color_price_base_per_piece sudah tersedia'' AS info'
);
PREPARE stmt FROM @q;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
