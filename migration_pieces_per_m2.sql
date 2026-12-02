-- Jalankan sekali di phpMyAdmin > database pavingblock_db > SQL.
-- Kedua rasio opsional: paving area memakai PCS/m², kanstin/pembatas memakai PCS/m¹.
SET @db_name = DATABASE();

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

-- Contoh yang tercantum jelas pada katalog: paving kotak 21 x 10,5 = 43 PCS/m².
-- Rasio jenis lain diisi Owner berdasarkan varian/ukuran yang benar pada katalog.
UPDATE products
SET pieces_per_m2 = 43
WHERE pieces_per_m2 IS NULL
  AND (size LIKE '21 x 10,5 x %' OR size LIKE '21 x 10.5 x %');
