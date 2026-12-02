CREATE DATABASE IF NOT EXISTS pavingblock_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE pavingblock_db;
CREATE TABLE users (
 id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(60) NOT NULL UNIQUE,
 password VARCHAR(255) NOT NULL, role ENUM('owner','production','warehouse','superadmin') NOT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE products (
 id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(30) NOT NULL UNIQUE,
 product_type VARCHAR(80) NULL, name VARCHAR(120) NOT NULL,
 size VARCHAR(100) NOT NULL, length_cm DECIMAL(8,2) NULL, width_cm DECIMAL(8,2) NULL,
 thickness_cm DECIMAL(8,2) NULL, dimension_4_cm DECIMAL(8,2) NULL,
 concrete_grade VARCHAR(20) NOT NULL DEFAULT 'K250',
 unit VARCHAR(20) NOT NULL DEFAULT 'pcs', pieces_per_m2 DECIMAL(10,2) NULL,
 pieces_per_m1 DECIMAL(10,2) NULL, image_path VARCHAR(255) NULL,
 description TEXT, is_active TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE stocks (
 id INT AUTO_INCREMENT PRIMARY KEY, product_id INT NOT NULL UNIQUE, quantity INT UNSIGNED NOT NULL DEFAULT 0,
 updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(product_id) REFERENCES products(id)
) ENGINE=InnoDB;
CREATE TABLE production_reports (
 id INT AUTO_INCREMENT PRIMARY KEY, product_id INT NOT NULL, production_date DATE NOT NULL,
 good_quantity INT UNSIGNED NOT NULL, failed_quantity INT UNSIGNED NOT NULL, notes TEXT,
 status ENUM('pending','returned','accepted') NOT NULL DEFAULT 'pending',
 created_by INT NOT NULL, verified_by INT NULL, accepted_quantity INT UNSIGNED NULL,
 verification_note TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(product_id) REFERENCES products(id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(verified_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE stock_movements (
 id INT AUTO_INCREMENT PRIMARY KEY, product_id INT NOT NULL,
 movement_type ENUM('IN','OUT','OPENING') NOT NULL, quantity INT UNSIGNED NOT NULL,
 balance_after INT UNSIGNED NOT NULL, reference VARCHAR(80) NOT NULL,
 note TEXT, created_by INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY unique_movement_reference(reference,movement_type),
 FOREIGN KEY(product_id) REFERENCES products(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE goods_requests (
 id INT AUTO_INCREMENT PRIMARY KEY, document_number VARCHAR(80), document_date DATE NULL,
 invoice_file VARCHAR(255), product_id INT NOT NULL, quantity INT UNSIGNED NOT NULL,
 status ENUM('draft','verified','waiting','fulfilled','closed') NOT NULL DEFAULT 'draft',
 ocr_verified TINYINT(1) NOT NULL DEFAULT 0, created_by INT NOT NULL, notes TEXT,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(product_id) REFERENCES products(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE production_requests (
 id INT AUTO_INCREMENT PRIMARY KEY, goods_request_id INT NOT NULL, product_id INT NOT NULL,
 shortage_quantity INT UNSIGNED NOT NULL, status ENUM('open','in_progress','fulfilled') NOT NULL DEFAULT 'open',
 created_by INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(goods_request_id) REFERENCES goods_requests(id), FOREIGN KEY(product_id) REFERENCES products(id),
 FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE delivery_notes (
 id INT AUTO_INCREMENT PRIMARY KEY, number VARCHAR(50) NOT NULL UNIQUE, goods_request_id INT NOT NULL,
 product_id INT NOT NULL, quantity INT UNSIGNED NOT NULL, recipient VARCHAR(120),
 delivery_date DATE NOT NULL, status ENUM('draft','issued') NOT NULL DEFAULT 'draft',
 created_by INT NOT NULL, issued_at DATETIME NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(goods_request_id) REFERENCES goods_requests(id), FOREIGN KEY(product_id) REFERENCES products(id),
 FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
