-- Jalankan sekali di database pavingblock_db melalui phpMyAdmin > SQL.
-- Menambahkan tiga dimensi numerik agar ukuran diinput terpisah.
SET @db_name = DATABASE();
SET @has_length = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='length_cm');
SET @q = IF(@has_length=0, 'ALTER TABLE products ADD COLUMN length_cm DECIMAL(8,2) NULL AFTER size', 'SELECT ''length_cm sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @has_width = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='width_cm');
SET @q = IF(@has_width=0, 'ALTER TABLE products ADD COLUMN width_cm DECIMAL(8,2) NULL AFTER length_cm', 'SELECT ''width_cm sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @has_thickness = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=@db_name AND TABLE_NAME='products' AND COLUMN_NAME='thickness_cm');
SET @q = IF(@has_thickness=0, 'ALTER TABLE products ADD COLUMN thickness_cm DECIMAL(8,2) NULL AFTER width_cm', 'SELECT ''thickness_cm sudah tersedia'' AS info');
PREPARE stmt FROM @q; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Isi dimensi numerik dari format ukuran lama seperti '21 x 10,5 x 8 cm'.
UPDATE products
SET length_cm = CAST(REPLACE(TRIM(SUBSTRING_INDEX(size, 'x', 1)), ',', '.') AS DECIMAL(8,2)),
    width_cm = CAST(REPLACE(TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(size, 'x', 2), 'x', -1)), ',', '.') AS DECIMAL(8,2)),
    thickness_cm = CAST(REPLACE(TRIM(REPLACE(SUBSTRING_INDEX(size, 'x', -1), 'cm', '')), ',', '.') AS DECIMAL(8,2))
WHERE (length_cm IS NULL OR width_cm IS NULL OR thickness_cm IS NULL)
  AND size REGEXP '^[0-9]+([.,][0-9]+)?[[:space:]]*[xX][[:space:]]*[0-9]+([.,][0-9]+)?[[:space:]]*[xX][[:space:]]*[0-9]+';
