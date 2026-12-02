-- MIGRASI NOTA PESANAN KLIEN + HARGA DAN PROYEK
-- Jalankan satu kali melalui phpMyAdmin pada database pavingblock_db.
-- Backup database sebelum menjalankan migrasi.
USE pavingblock_db;
SET @db_name = DATABASE();

SET @has_project = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_notes' AND COLUMN_NAME='project_name');
SET @q = IF(@has_project=0, 'ALTER TABLE client_notes ADD COLUMN project_name VARCHAR(200) NULL AFTER client_name', 'SELECT ''project_name sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_price = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='price_per_piece');
SET @q = IF(@has_price=0, 'ALTER TABLE client_note_items ADD COLUMN price_per_piece DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER body_color', 'SELECT ''price_per_piece sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_color_extra = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='color_extra_per_piece');
SET @q = IF(@has_color_extra=0, 'ALTER TABLE client_note_items ADD COLUMN color_extra_per_piece DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER price_per_piece', 'SELECT ''color_extra_per_piece sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_ratio = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='pcs_per_unit');
SET @q = IF(@has_ratio=0, 'ALTER TABLE client_note_items ADD COLUMN pcs_per_unit DECIMAL(10,2) NULL AFTER color_extra_per_piece', 'SELECT ''pcs_per_unit sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_unit_price = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='price_per_unit');
SET @q = IF(@has_unit_price=0, 'ALTER TABLE client_note_items ADD COLUMN price_per_unit DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER pcs_per_unit', 'SELECT ''price_per_unit sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_line_total = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='line_total');
SET @q = IF(@has_line_total=0, 'ALTER TABLE client_note_items ADD COLUMN line_total DECIMAL(16,2) NOT NULL DEFAULT 0 AFTER price_per_unit', 'SELECT ''line_total sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Migrasi hanya menambah kolom; tidak mengubah stok, transaksi lama, atau data nota lama.
