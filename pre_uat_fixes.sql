-- Perbaikan prasyarat UAT: samakan skema products dengan products.php.
-- Aman dijalankan berulang kali; kolom hanya ditambahkan jika belum ada.
USE pavingblock_db;

SET @has_size = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'size');
SET @sql_size = IF(@has_size = 0, 'ALTER TABLE products ADD COLUMN size VARCHAR(80) NOT NULL DEFAULT '''' AFTER name', 'SELECT ''Kolom products.size sudah tersedia'' AS info');
PREPARE stmt_size FROM @sql_size; EXECUTE stmt_size; DEALLOCATE PREPARE stmt_size;

SET @has_grade = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'concrete_grade');
SET @sql_grade = IF(@has_grade = 0, 'ALTER TABLE products ADD COLUMN concrete_grade VARCHAR(20) NOT NULL DEFAULT ''K250'' AFTER size', 'SELECT ''Kolom products.concrete_grade sudah tersedia'' AS info');
PREPARE stmt_grade FROM @sql_grade; EXECUTE stmt_grade; DEALLOCATE PREPARE stmt_grade;

SET @has_image = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'image_path');
SET @sql_image = IF(@has_image = 0, 'ALTER TABLE products ADD COLUMN image_path VARCHAR(255) NULL AFTER created_at', 'SELECT ''Kolom products.image_path sudah tersedia'' AS info');
PREPARE stmt_image FROM @sql_image; EXECUTE stmt_image; DEALLOCATE PREPARE stmt_image;
