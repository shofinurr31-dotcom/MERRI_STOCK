-- Migrasi proses finishing terpisah.
-- Jalankan sekali pada database pavingblock_db. Tidak menghapus data.
USE pavingblock_db;

CREATE TABLE IF NOT EXISTS finishing_requests (
    id INT(11) NOT NULL AUTO_INCREMENT,
    goods_request_id INT(11) NOT NULL,
    quantity INT(10) UNSIGNED NOT NULL,
    status ENUM('waiting','in_progress','pending_verification','returned','verified','cancelled')
        NOT NULL DEFAULT 'waiting',
    created_by INT(11) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_finishing_goods_request (goods_request_id),
    KEY idx_finishing_status (status),
    KEY idx_finishing_creator (created_by),
    CONSTRAINT fk_finishing_goods_request FOREIGN KEY (goods_request_id) REFERENCES goods_requests(id),
    CONSTRAINT fk_finishing_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS finishing_reports (
    id INT(11) NOT NULL AUTO_INCREMENT,
    finishing_request_id INT(11) NOT NULL,
    finishing_date DATE NOT NULL,
    good_quantity INT(10) UNSIGNED NOT NULL DEFAULT 0,
    failed_quantity INT(10) UNSIGNED NOT NULL DEFAULT 0,
    notes TEXT NULL,
    status ENUM('pending','returned','accepted') NOT NULL DEFAULT 'pending',
    created_by INT(11) NOT NULL,
    verified_by INT(11) NULL,
    accepted_quantity INT(10) UNSIGNED NULL,
    verification_note TEXT NULL,
    revision_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    verified_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_finishing_report_request (finishing_request_id),
    KEY idx_finishing_report_status (status),
    KEY idx_finishing_report_creator (created_by),
    CONSTRAINT fk_finishing_report_request FOREIGN KEY (finishing_request_id) REFERENCES finishing_requests(id),
    CONSTRAINT fk_finishing_report_creator FOREIGN KEY (created_by) REFERENCES users(id),
    CONSTRAINT fk_finishing_report_verifier FOREIGN KEY (verified_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
