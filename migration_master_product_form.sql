-- MIGRASI FORM MASTER PRODUK MERRIENA JAYA
-- Jalankan satu kali melalui phpMyAdmin > database pavingblock_db > SQL.
-- Aman dijalankan ulang: kolom hanya ditambahkan jika belum tersedia.
USE pavingblock_db;

SET @db_name = DATABASE();

SET @has_product_type = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='product_type'
);
SET @q = IF(@has_product_type=0,
  'ALTER TABLE products ADD COLUMN product_type VARCHAR(80) NULL AFTER code',
  'SELECT ''product_type sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_dimension4 = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='dimension_4_cm'
);
SET @q = IF(@has_dimension4=0,
  'ALTER TABLE products ADD COLUMN dimension_4_cm DECIMAL(8,2) NULL AFTER thickness_cm',
  'SELECT ''dimension_4_cm sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_m2 = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='pieces_per_m2'
);
SET @q = IF(@has_m2=0,
  'ALTER TABLE products ADD COLUMN pieces_per_m2 DECIMAL(10,2) NULL AFTER unit',
  'SELECT ''pieces_per_m2 sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_m1 = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='pieces_per_m1'
);
SET @q = IF(@has_m1=0,
  'ALTER TABLE products ADD COLUMN pieces_per_m1 DECIMAL(10,2) NULL AFTER pieces_per_m2',
  'SELECT ''pieces_per_m1 sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE products SET product_type='Paving Stone'
WHERE product_type IS NULL OR TRIM(product_type)='' OR product_type='Paving Block';

-- Produk lama tetap menggunakan rasio yang telah disimpan sebelumnya.
-- Tidak dibuat baris stok baru oleh migrasi ini.
