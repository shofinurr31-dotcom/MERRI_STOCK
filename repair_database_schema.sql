-- PERBAIKAN SKEMA NOTA MERRIENA JAYA
-- Aman dijalankan berulang kali: hanya menambahkan kolom yang belum ada.
-- Pilih database pavingblock_db di phpMyAdmin sebelum menjalankan.
SET @db_name = DATABASE();


SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_notes' AND COLUMN_NAME='project_name');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `client_notes` ADD COLUMN `project_name` VARCHAR(200) NULL',
 'SELECT ''client_notes.project_name sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='product_type');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `products` ADD COLUMN `product_type` VARCHAR(80) NULL',
 'SELECT ''products.product_type sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='dimension_4_cm');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `products` ADD COLUMN `dimension_4_cm` DECIMAL(8,2) NULL',
 'SELECT ''products.dimension_4_cm sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='pieces_per_m2');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `products` ADD COLUMN `pieces_per_m2` DECIMAL(10,2) NULL',
 'SELECT ''products.pieces_per_m2 sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='pieces_per_m1');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `products` ADD COLUMN `pieces_per_m1` DECIMAL(10,2) NULL',
 'SELECT ''products.pieces_per_m1 sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='price_per_piece');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `client_note_items` ADD COLUMN `price_per_piece` DECIMAL(14,2) NOT NULL DEFAULT 0',
 'SELECT ''client_note_items.price_per_piece sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='negotiated_price_per_piece');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `client_note_items` ADD COLUMN `negotiated_price_per_piece` DECIMAL(15,2) NULL DEFAULT NULL',
 'SELECT ''client_note_items.negotiated_price_per_piece sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='color_price_base_per_piece');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `client_note_items` ADD COLUMN `color_price_base_per_piece` DECIMAL(14,2) NULL DEFAULT NULL',
 'SELECT ''client_note_items.color_price_base_per_piece sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='color_extra_per_piece');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `client_note_items` ADD COLUMN `color_extra_per_piece` DECIMAL(14,2) NOT NULL DEFAULT 0',
 'SELECT ''client_note_items.color_extra_per_piece sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='pcs_per_unit');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `client_note_items` ADD COLUMN `pcs_per_unit` DECIMAL(10,2) NULL DEFAULT NULL',
 'SELECT ''client_note_items.pcs_per_unit sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='price_per_unit');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `client_note_items` ADD COLUMN `price_per_unit` DECIMAL(14,2) NOT NULL DEFAULT 0',
 'SELECT ''client_note_items.price_per_unit sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='client_note_items' AND COLUMN_NAME='line_total');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `client_note_items` ADD COLUMN `line_total` DECIMAL(16,2) NOT NULL DEFAULT 0',
 'SELECT ''client_note_items.line_total sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='goods_requests' AND COLUMN_NAME='client_note_item_id');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `goods_requests` ADD COLUMN `client_note_item_id` INT(11) NULL DEFAULT NULL',
 'SELECT ''goods_requests.client_note_item_id sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='goods_requests' AND COLUMN_NAME='shipped_quantity');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `goods_requests` ADD COLUMN `shipped_quantity` INT(10) UNSIGNED NOT NULL DEFAULT 0',
 'SELECT ''goods_requests.shipped_quantity sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
 WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='goods_requests' AND COLUMN_NAME='received_note_at');
SET @ddl = IF(@has_col=0,
 'ALTER TABLE `goods_requests` ADD COLUMN `received_note_at` DATETIME NULL DEFAULT NULL',
 'SELECT ''goods_requests.received_note_at sudah tersedia'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Baris produk lama tanpa jenis tetap dikenali sebagai Paving Stone.
UPDATE products SET product_type='Paving Stone'
WHERE product_type IS NULL OR TRIM(product_type)='';
