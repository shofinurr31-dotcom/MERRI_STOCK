-- Migrasi fitur Kwitansi Pembayaran Merriena Jaya
-- Jalankan satu kali pada database pavingblock_db. Tidak mengubah data nota yang sudah ada.
USE pavingblock_db;

CREATE TABLE IF NOT EXISTS client_note_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_note_id INT NOT NULL,
    receipt_number VARCHAR(40) NULL UNIQUE,
    payment_date DATE NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    payment_method VARCHAR(40) NOT NULL,
    payment_reference VARCHAR(120) NULL,
    received_from VARCHAR(160) NOT NULL,
    payment_purpose VARCHAR(255) NOT NULL,
    notes TEXT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_note_payments_note (client_note_id),
    CONSTRAINT fk_note_payments_note FOREIGN KEY (client_note_id)
        REFERENCES client_notes(id) ON DELETE CASCADE,
    CONSTRAINT fk_note_payments_creator FOREIGN KEY (created_by)
        REFERENCES users(id),
    CONSTRAINT chk_note_payment_amount CHECK (amount > 0)
) ENGINE=InnoDB;
