-- Jalankan sekali pada database yang sudah digunakan (MySQL/MariaDB).
-- Kolom jenis produk sudah VARCHAR(80) pada migration_master_product_form.sql.
ALTER TABLE client_note_items ADD COLUMN negotiated_price_per_piece DECIMAL(15,2) NULL DEFAULT NULL AFTER price_per_piece;
-- NULL berarti tidak ada negosiasi; gunakan harga asli.
