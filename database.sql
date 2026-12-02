CREATE DATABASE IF NOT EXISTS pavingblock_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE pavingblock_db;
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE `client_note_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `client_note_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `head_color` varchar(50) DEFAULT NULL,
  `body_color` varchar(50) DEFAULT NULL,
  `price_per_piece` decimal(14,2) NOT NULL DEFAULT 0.00,
  `negotiated_price_per_piece` decimal(15,2) DEFAULT NULL,
  `color_price_base_per_piece` decimal(14,2) DEFAULT NULL,
  `color_extra_per_piece` decimal(14,2) NOT NULL DEFAULT 0.00,
  `pcs_per_unit` decimal(10,2) DEFAULT NULL,
  `price_per_unit` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(16,2) NOT NULL DEFAULT 0.00,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_note_items_product` (`product_id`),
  KEY `idx_client_note_items_note` (`client_note_id`),
  CONSTRAINT `fk_note_items_note` FOREIGN KEY (`client_note_id`) REFERENCES `client_notes` (`id`),
  CONSTRAINT `fk_note_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `client_note_payments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `client_note_id` int(11) NOT NULL,
  `receipt_number` varchar(40) DEFAULT NULL,
  `payment_date` date NOT NULL,
  `amount` decimal(15,2) NOT NULL,
  `payment_method` varchar(40) NOT NULL,
  `payment_reference` varchar(120) DEFAULT NULL,
  `received_from` varchar(160) NOT NULL,
  `payment_purpose` varchar(255) NOT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `receipt_number` (`receipt_number`),
  KEY `idx_note_payments_note` (`client_note_id`),
  KEY `fk_note_payments_creator` (`created_by`),
  CONSTRAINT `fk_note_payments_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_note_payments_note` FOREIGN KEY (`client_note_id`) REFERENCES `client_notes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_note_payment_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `client_notes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `note_number` varchar(80) NOT NULL,
  `client_name` varchar(160) NOT NULL,
  `project_name` varchar(200) DEFAULT NULL,
  `note_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `attachment_path` varchar(255) DEFAULT NULL,
  `status` enum('draft','ocr_received','reviewed','verified','sent','received','completed','cancelled') NOT NULL DEFAULT 'draft',
  `ocr_provider` varchar(80) DEFAULT NULL,
  `ocr_status` enum('not_sent','pending','received','failed') NOT NULL DEFAULT 'not_sent',
  `ocr_payload` longtext DEFAULT NULL,
  `owner_notes` text DEFAULT NULL,
  `created_by` int(11) NOT NULL,
  `verified_by` int(11) DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `sent_at` datetime DEFAULT NULL,
  `received_by` int(11) DEFAULT NULL,
  `received_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `note_number` (`note_number`),
  KEY `fk_client_notes_creator` (`created_by`),
  KEY `fk_client_notes_verifier` (`verified_by`),
  KEY `fk_client_notes_receiver` (`received_by`),
  KEY `idx_client_notes_status` (`status`),
  CONSTRAINT `fk_client_notes_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_client_notes_receiver` FOREIGN KEY (`received_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_client_notes_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `delivery_notes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `number` varchar(50) NOT NULL,
  `goods_request_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `recipient` varchar(120) DEFAULT NULL,
  `delivery_date` date NOT NULL,
  `status` enum('draft','issued') NOT NULL DEFAULT 'draft',
  `created_by` int(11) NOT NULL,
  `issued_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `number` (`number`),
  KEY `goods_request_id` (`goods_request_id`),
  KEY `product_id` (`product_id`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `delivery_notes_ibfk_1` FOREIGN KEY (`goods_request_id`) REFERENCES `goods_requests` (`id`),
  CONSTRAINT `delivery_notes_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `delivery_notes_ibfk_3` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `failed_stock_movements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `movement_type` enum('IN','SALE','DISPOSE','ADJUST_IN','ADJUST_OUT') NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `balance_after` int(10) unsigned NOT NULL,
  `reference` varchar(100) NOT NULL,
  `note` text DEFAULT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `voided_at` datetime DEFAULT NULL,
  `voided_by` int(11) DEFAULT NULL,
  `void_reason` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_failed_reference_type` (`reference`,`movement_type`),
  KEY `idx_failed_product_date` (`product_id`,`created_at`),
  KEY `fk_failed_movements_user` (`created_by`),
  CONSTRAINT `fk_failed_movements_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_failed_movements_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `failed_stocks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_id` (`product_id`),
  CONSTRAINT `fk_failed_stocks_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `finishing_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `finishing_request_id` int(11) NOT NULL,
  `finishing_date` date NOT NULL,
  `good_quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `failed_quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `notes` text DEFAULT NULL,
  `status` enum('pending','returned','accepted') NOT NULL DEFAULT 'pending',
  `created_by` int(11) NOT NULL,
  `verified_by` int(11) DEFAULT NULL,
  `accepted_quantity` int(10) unsigned DEFAULT NULL,
  `verification_note` text DEFAULT NULL,
  `revision_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `verified_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_finishing_report_request` (`finishing_request_id`),
  KEY `idx_finishing_report_status` (`status`),
  KEY `idx_finishing_report_creator` (`created_by`),
  KEY `fk_finishing_report_verifier` (`verified_by`),
  CONSTRAINT `fk_finishing_report_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_finishing_report_request` FOREIGN KEY (`finishing_request_id`) REFERENCES `finishing_requests` (`id`),
  CONSTRAINT `fk_finishing_report_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `finishing_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `goods_request_id` int(11) NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `status` enum('waiting','in_progress','pending_verification','returned','verified','cancelled') NOT NULL DEFAULT 'waiting',
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_finishing_goods_request` (`goods_request_id`),
  KEY `idx_finishing_status` (`status`),
  KEY `idx_finishing_creator` (`created_by`),
  CONSTRAINT `fk_finishing_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_finishing_goods_request` FOREIGN KEY (`goods_request_id`) REFERENCES `goods_requests` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `goods_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `document_number` varchar(80) DEFAULT NULL,
  `document_date` date DEFAULT NULL,
  `invoice_file` varchar(255) DEFAULT NULL,
  `product_id` int(11) NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `status` enum('draft','verified','waiting','in_progress','partial','fulfilled','closed') NOT NULL DEFAULT 'draft',
  `ocr_verified` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(11) NOT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `client_note_item_id` int(11) DEFAULT NULL,
  `shipped_quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `received_note_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_id` (`product_id`),
  KEY `created_by` (`created_by`),
  KEY `idx_goods_requests_note_item` (`client_note_item_id`),
  CONSTRAINT `goods_requests_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `goods_requests_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ocr_results` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `client_note_id` int(11) NOT NULL,
  `provider` varchar(80) NOT NULL DEFAULT 'Pina',
  `status` enum('received','processed','failed') NOT NULL DEFAULT 'received',
  `extracted_json` longtext NOT NULL,
  `raw_payload` longtext DEFAULT NULL,
  `received_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_ocr_note` (`client_note_id`),
  CONSTRAINT `fk_ocr_note` FOREIGN KEY (`client_note_id`) REFERENCES `client_notes` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `production_reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `production_date` date NOT NULL,
  `good_quantity` int(10) unsigned NOT NULL,
  `failed_quantity` int(10) unsigned NOT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('pending','returned','accepted') NOT NULL DEFAULT 'pending',
  `created_by` int(11) NOT NULL,
  `verified_by` int(11) DEFAULT NULL,
  `accepted_quantity` int(10) unsigned DEFAULT NULL,
  `accepted_request_quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `accepted_regular_quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `accepted_failed_quantity` int(10) unsigned DEFAULT NULL,
  `verification_note` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `production_request_id` int(11) DEFAULT NULL,
  `revision_count` int(10) unsigned NOT NULL DEFAULT 0,
  `resubmitted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_id` (`product_id`),
  KEY `created_by` (`created_by`),
  KEY `verified_by` (`verified_by`),
  KEY `idx_production_reports_request` (`production_request_id`),
  CONSTRAINT `production_reports_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `production_reports_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `production_reports_ibfk_3` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `production_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `goods_request_id` int(11) NOT NULL,
  `product_id` int(11) NOT NULL,
  `shortage_quantity` int(10) unsigned NOT NULL,
  `status` enum('open','in_progress','partial','fulfilled','cancelled') NOT NULL DEFAULT 'open',
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `completed_quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `completed_report_id` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `goods_request_id` (`goods_request_id`),
  KEY `product_id` (`product_id`),
  KEY `created_by` (`created_by`),
  KEY `idx_production_requests_status` (`status`),
  CONSTRAINT `production_requests_ibfk_1` FOREIGN KEY (`goods_request_id`) REFERENCES `goods_requests` (`id`),
  CONSTRAINT `production_requests_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `production_requests_ibfk_3` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `products` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(30) NOT NULL,
  `product_type` varchar(80) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `size` varchar(60) DEFAULT NULL,
  `length_cm` decimal(8,2) DEFAULT NULL,
  `width_cm` decimal(8,2) DEFAULT NULL,
  `thickness_cm` decimal(8,2) DEFAULT NULL,
  `dimension_4_cm` decimal(8,2) DEFAULT NULL,
  `concrete_grade` varchar(10) DEFAULT NULL,
  `unit` varchar(20) NOT NULL DEFAULT 'pcs',
  `pieces_per_m2` decimal(10,2) DEFAULT NULL,
  `pieces_per_m1` decimal(10,2) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `image_path` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_inspections` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `inspection_date` date NOT NULL,
  `damaged_quantity` int(10) unsigned NOT NULL,
  `actual_damaged_quantity` int(10) unsigned DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('pending','approved','returned') NOT NULL DEFAULT 'pending',
  `created_by` int(11) NOT NULL,
  `verified_by` int(11) DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `verification_note` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_stock_inspection_status` (`status`),
  KEY `idx_stock_inspection_product_date` (`product_id`,`inspection_date`),
  KEY `fk_stock_inspection_creator` (`created_by`),
  KEY `fk_stock_inspection_verifier` (`verified_by`),
  CONSTRAINT `fk_stock_inspection_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_stock_inspection_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_stock_inspection_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_movements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `movement_type` enum('IN','OUT','OPENING') NOT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `balance_after` int(10) unsigned NOT NULL,
  `reference` varchar(80) NOT NULL,
  `note` text DEFAULT NULL,
  `created_by` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_movement_reference` (`reference`,`movement_type`),
  KEY `product_id` (`product_id`),
  KEY `created_by` (`created_by`),
  CONSTRAINT `stock_movements_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `stock_movements_ibfk_2` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stocks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_id` (`product_id`),
  CONSTRAINT `stocks_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(60) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('owner','production','warehouse','superadmin') NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET FOREIGN_KEY_CHECKS=1;
