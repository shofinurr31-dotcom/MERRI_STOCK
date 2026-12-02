-- ============================================================
-- MIGRASI AMAN SISTEM MERRIENA JAYA
-- Jalankan SATU KALI pada database pavingblock_db yang sudah ada.
-- Tidak menghapus tabel atau data lama. Backup database sebelum menjalankan.
-- ============================================================

USE pavingblock_db;

-- Nota pesanan klien dibuat dan diverifikasi Owner.
CREATE TABLE IF NOT EXISTS client_notes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    note_number VARCHAR(80) NOT NULL UNIQUE,
    client_name VARCHAR(160) NOT NULL,
    note_date DATE NOT NULL,
    due_date DATE NULL,
    attachment_path VARCHAR(255) NULL,
    status ENUM('draft','ocr_received','reviewed','verified','sent','received','completed','cancelled')
        NOT NULL DEFAULT 'draft',
    ocr_provider VARCHAR(80) NULL,
    ocr_status ENUM('not_sent','pending','received','failed') NOT NULL DEFAULT 'not_sent',
    ocr_payload LONGTEXT NULL,
    owner_notes TEXT NULL,
    created_by INT NOT NULL,
    verified_by INT NULL,
    verified_at DATETIME NULL,
    sent_at DATETIME NULL,
    received_by INT NULL,
    received_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_client_notes_creator FOREIGN KEY (created_by) REFERENCES users(id),
    CONSTRAINT fk_client_notes_verifier FOREIGN KEY (verified_by) REFERENCES users(id),
    CONSTRAINT fk_client_notes_receiver FOREIGN KEY (received_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS client_note_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_note_id INT NOT NULL,
    product_id INT NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_note_items_note FOREIGN KEY (client_note_id) REFERENCES client_notes(id),
    CONSTRAINT fk_note_items_product FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

-- Hasil OCR Pina disimpan terpisah dari data nota yang sudah dikoreksi Owner.
CREATE TABLE IF NOT EXISTS ocr_results (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_note_id INT NOT NULL,
    provider VARCHAR(80) NOT NULL DEFAULT 'Pina',
    status ENUM('received','processed','failed') NOT NULL DEFAULT 'received',
    extracted_json LONGTEXT NOT NULL,
    raw_payload LONGTEXT NULL,
    received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ocr_note FOREIGN KEY (client_note_id) REFERENCES client_notes(id)
) ENGINE=InnoDB;

-- goods_requests dipertahankan sebagai Surat Permintaan Barang internal.
-- Tambahkan hubungan ke baris nota klien, dan kuantitas yang sudah dikirim.
ALTER TABLE goods_requests
    ADD COLUMN client_note_item_id INT NULL,
    ADD COLUMN shipped_quantity INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN received_note_at DATETIME NULL;

ALTER TABLE goods_requests
    MODIFY status ENUM('draft','verified','waiting','in_progress','partial','fulfilled','closed')
    NOT NULL DEFAULT 'draft';

-- Permintaan produksi ditautkan ke hasil laporan yang memenuhinya.
ALTER TABLE production_requests
    ADD COLUMN completed_quantity INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN completed_report_id INT NULL,
    ADD COLUMN updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

ALTER TABLE production_requests
    MODIFY status ENUM('open','in_progress','partial','fulfilled','cancelled')
    NOT NULL DEFAULT 'open';

ALTER TABLE products ADD COLUMN image_path VARCHAR(255) NULL;

-- Hubungkan laporan produksi ke permintaan produksi jika berasal dari permintaan.
ALTER TABLE production_reports
    ADD COLUMN production_request_id INT NULL,
    ADD COLUMN revision_count INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN resubmitted_at DATETIME NULL;

-- Tambahkan indeks yang membantu pencarian hubungan.
CREATE INDEX idx_client_notes_status ON client_notes(status);
CREATE INDEX idx_client_note_items_note ON client_note_items(client_note_id);
CREATE INDEX idx_goods_requests_note_item ON goods_requests(client_note_item_id);
CREATE INDEX idx_production_requests_status ON production_requests(status);
CREATE INDEX idx_production_reports_request ON production_reports(production_request_id);

-- Foreign key opsional ditambahkan setelah tabel dan kolom tersedia.
-- Abaikan jika constraint serupa sudah dibuat secara manual.
