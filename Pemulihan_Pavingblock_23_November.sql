-- IMPORT ONLY INTO A NEW EMPTY DATABASE: pavingblock_recovery
-- Backup database Merriena Jaya
-- Dibuat: 2026-11-23 03:47:01
-- Simpan file ini di tempat aman.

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
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `client_note_items` (`id`,`client_note_id`,`product_id`,`quantity`,`head_color`,`body_color`,`price_per_piece`,`negotiated_price_per_piece`,`color_price_base_per_piece`,`color_extra_per_piece`,`pcs_per_unit`,`price_per_unit`,`line_total`,`notes`,`created_at`) VALUES ('2','2','32','300',NULL,NULL,'3581.00',NULL,NULL,'0.00','90.00','322290.00','1074300.00','','2026-11-23 04:19:58');
INSERT INTO `client_note_items` (`id`,`client_note_id`,`product_id`,`quantity`,`head_color`,`body_color`,`price_per_piece`,`negotiated_price_per_piece`,`color_price_base_per_piece`,`color_extra_per_piece`,`pcs_per_unit`,`price_per_unit`,`line_total`,`notes`,`created_at`) VALUES ('3','3','32','300',NULL,NULL,'3581.00',NULL,NULL,'0.00','90.00','322290.00','1074300.00','','2026-11-23 04:22:40');
INSERT INTO `client_note_items` (`id`,`client_note_id`,`product_id`,`quantity`,`head_color`,`body_color`,`price_per_piece`,`negotiated_price_per_piece`,`color_price_base_per_piece`,`color_extra_per_piece`,`pcs_per_unit`,`price_per_unit`,`line_total`,`notes`,`created_at`) VALUES ('4','4','32','1000',NULL,NULL,'3581.00',NULL,NULL,'0.00','90.00','322290.00','3581000.00','','2026-11-23 04:40:02');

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
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `client_notes` (`id`,`note_number`,`client_name`,`project_name`,`note_date`,`due_date`,`attachment_path`,`status`,`ocr_provider`,`ocr_status`,`ocr_payload`,`owner_notes`,`created_by`,`verified_by`,`verified_at`,`sent_at`,`received_by`,`received_at`,`created_at`,`updated_at`) VALUES ('2','0001','Bapak Ir. Haryanto/CV Perkasa Kontruksi','CV PERKASA KONTRUKSI','2026-11-17',NULL,'uploads/client_notes/4f389addca55f542f561abb5e7338b73.jpg','completed',NULL,'not_sent',NULL,'','1',NULL,NULL,'2026-11-23 04:19:58',NULL,NULL,'2026-11-23 04:19:58','2026-11-23 04:21:36');
INSERT INTO `client_notes` (`id`,`note_number`,`client_name`,`project_name`,`note_date`,`due_date`,`attachment_path`,`status`,`ocr_provider`,`ocr_status`,`ocr_payload`,`owner_notes`,`created_by`,`verified_by`,`verified_at`,`sent_at`,`received_by`,`received_at`,`created_at`,`updated_at`) VALUES ('3','0002','Bapak Ir. Haryanto/CV Perkasa Kontruksi','CV PERKASA KONTRUKSI','2026-11-17',NULL,NULL,'completed',NULL,'not_sent',NULL,'','1',NULL,NULL,'2026-11-23 04:22:40',NULL,NULL,'2026-11-23 04:22:40','2026-11-23 04:35:11');
INSERT INTO `client_notes` (`id`,`note_number`,`client_name`,`project_name`,`note_date`,`due_date`,`attachment_path`,`status`,`ocr_provider`,`ocr_status`,`ocr_payload`,`owner_notes`,`created_by`,`verified_by`,`verified_at`,`sent_at`,`received_by`,`received_at`,`created_at`,`updated_at`) VALUES ('4','0004','Bapak Ir. Haryanto/CV Perkasa Kontruksi','CV PERKASA KONTRUKSI','2026-11-17',NULL,NULL,'sent',NULL,'not_sent',NULL,'','1',NULL,NULL,'2026-11-23 04:40:02',NULL,NULL,'2026-11-23 04:40:02','2026-11-23 04:40:02');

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
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `delivery_notes` (`id`,`number`,`goods_request_id`,`product_id`,`quantity`,`recipient`,`delivery_date`,`status`,`created_by`,`issued_at`,`created_at`) VALUES ('2','02','2','32','300','Bapak Ir. Haryanto/CV Perkasa Kontruksi','2026-11-23','issued','2','2026-11-23 04:21:36','2026-11-23 04:21:36');
INSERT INTO `delivery_notes` (`id`,`number`,`goods_request_id`,`product_id`,`quantity`,`recipient`,`delivery_date`,`status`,`created_by`,`issued_at`,`created_at`) VALUES ('3','03','3','32','300','Bapak Ir. Haryanto/CV Perkasa Kontruksi','2026-11-23','issued','2','2026-11-23 04:35:11','2026-11-23 04:35:11');
INSERT INTO `delivery_notes` (`id`,`number`,`goods_request_id`,`product_id`,`quantity`,`recipient`,`delivery_date`,`status`,`created_by`,`issued_at`,`created_at`) VALUES ('4','04','4','32','600','Bapak Ir. Haryanto/CV Perkasa Kontruksi','2026-11-23','issued','2','2026-11-23 04:44:28','2026-11-23 04:44:28');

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
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `failed_stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`,`voided_at`,`voided_by`,`void_reason`) VALUES ('5','32','IN','6','6','FAILED-PROD-4','Barang gagal hasil produksi telah diperiksa dan dihitung oleh Gudang.','2','2026-11-23 03:15:37',NULL,NULL,NULL);
INSERT INTO `failed_stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`,`voided_at`,`voided_by`,`void_reason`) VALUES ('6','32','IN','5','11','INSPECTION-1','Barang dipindahkan dari stok baik setelah pemeriksaan fisik Gudang disetujui Owner.','1','2026-11-23 03:44:33',NULL,NULL,NULL);
INSERT INTO `failed_stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`,`voided_at`,`voided_by`,`void_reason`) VALUES ('7','32','IN','1','12','INSPECTION-2','Barang dipindahkan dari stok baik setelah pemeriksaan fisik Gudang disetujui Owner.','1','2026-11-23 04:14:17',NULL,NULL,NULL);
INSERT INTO `failed_stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`,`voided_at`,`voided_by`,`void_reason`) VALUES ('8','32','IN','5','17','FAILED-PROD-6','Barang gagal hasil produksi telah diperiksa dan dihitung oleh Gudang.','2','2026-11-23 04:33:05',NULL,NULL,NULL);
INSERT INTO `failed_stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`,`voided_at`,`voided_by`,`void_reason`) VALUES ('9','32','IN','10','27','FAILED-PROD-7','Barang gagal hasil produksi telah diperiksa dan dihitung oleh Gudang.','2','2026-11-23 04:40:51',NULL,NULL,NULL);

CREATE TABLE `failed_stocks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_id` (`product_id`),
  CONSTRAINT `fk_failed_stocks_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `failed_stocks` (`id`,`product_id`,`quantity`,`updated_at`) VALUES ('17','32','27','2026-11-23 04:40:51');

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
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `goods_requests` (`id`,`document_number`,`document_date`,`invoice_file`,`product_id`,`quantity`,`status`,`ocr_verified`,`created_by`,`notes`,`created_at`,`client_note_item_id`,`shipped_quantity`,`received_note_at`) VALUES ('2','0001','2026-11-17',NULL,'32','300','fulfilled','0','1','Pesanan klien 0001 – Bapak Ir. Haryanto/CV Perkasa Kontruksi | Proyek: CV PERKASA KONTRUKSI','2026-11-23 04:19:58','2','300','2026-11-23 04:19:58');
INSERT INTO `goods_requests` (`id`,`document_number`,`document_date`,`invoice_file`,`product_id`,`quantity`,`status`,`ocr_verified`,`created_by`,`notes`,`created_at`,`client_note_item_id`,`shipped_quantity`,`received_note_at`) VALUES ('3','0002','2026-11-17',NULL,'32','300','fulfilled','0','1','Pesanan klien 0002 – Bapak Ir. Haryanto/CV Perkasa Kontruksi | Proyek: CV PERKASA KONTRUKSI','2026-11-23 04:22:40','3','300','2026-11-23 04:22:40');
INSERT INTO `goods_requests` (`id`,`document_number`,`document_date`,`invoice_file`,`product_id`,`quantity`,`status`,`ocr_verified`,`created_by`,`notes`,`created_at`,`client_note_item_id`,`shipped_quantity`,`received_note_at`) VALUES ('4','0004','2026-11-17',NULL,'32','1000','partial','0','1','Pesanan klien 0004 – Bapak Ir. Haryanto/CV Perkasa Kontruksi | Proyek: CV PERKASA KONTRUKSI','2026-11-23 04:40:02','4','600','2026-11-23 04:40:02');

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
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `production_reports` (`id`,`product_id`,`production_date`,`good_quantity`,`failed_quantity`,`notes`,`status`,`created_by`,`verified_by`,`accepted_quantity`,`accepted_request_quantity`,`accepted_regular_quantity`,`accepted_failed_quantity`,`verification_note`,`created_at`,`production_request_id`,`revision_count`,`resubmitted_at`) VALUES ('4','32','2026-11-23','344','6','','accepted','3','2','344','0','344','6','','2026-11-23 03:13:35',NULL,'0',NULL);
INSERT INTO `production_reports` (`id`,`product_id`,`production_date`,`good_quantity`,`failed_quantity`,`notes`,`status`,`created_by`,`verified_by`,`accepted_quantity`,`accepted_request_quantity`,`accepted_regular_quantity`,`accepted_failed_quantity`,`verification_note`,`created_at`,`production_request_id`,`revision_count`,`resubmitted_at`) VALUES ('5','32','2026-11-23','150','0','','accepted','3','2','150','150','0','0','','2026-11-23 04:23:19','2','0',NULL);
INSERT INTO `production_reports` (`id`,`product_id`,`production_date`,`good_quantity`,`failed_quantity`,`notes`,`status`,`created_by`,`verified_by`,`accepted_quantity`,`accepted_request_quantity`,`accepted_regular_quantity`,`accepted_failed_quantity`,`verification_note`,`created_at`,`production_request_id`,`revision_count`,`resubmitted_at`) VALUES ('6','32','2026-11-23','200','5','','accepted','3','2','200','12','188','5','','2026-11-23 04:32:54','2','0',NULL);
INSERT INTO `production_reports` (`id`,`product_id`,`production_date`,`good_quantity`,`failed_quantity`,`notes`,`status`,`created_by`,`verified_by`,`accepted_quantity`,`accepted_request_quantity`,`accepted_regular_quantity`,`accepted_failed_quantity`,`verification_note`,`created_at`,`production_request_id`,`revision_count`,`resubmitted_at`) VALUES ('7','32','2026-11-23','500','10','','accepted','3','2','500','500','0','10','','2026-11-23 04:40:41','3','0',NULL);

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
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `production_requests` (`id`,`goods_request_id`,`product_id`,`shortage_quantity`,`status`,`created_by`,`created_at`,`completed_quantity`,`completed_report_id`,`updated_at`) VALUES ('2','3','32','162','fulfilled','2','2026-11-23 04:22:50','162','6','2026-11-23 04:40:51');
INSERT INTO `production_requests` (`id`,`goods_request_id`,`product_id`,`shortage_quantity`,`status`,`created_by`,`created_at`,`completed_quantity`,`completed_report_id`,`updated_at`) VALUES ('3','4','32','812','partial','2','2026-11-23 04:40:19','500','7','2026-11-23 04:40:51');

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
) ENGINE=InnoDB AUTO_INCREMENT=33 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `products` (`id`,`code`,`product_type`,`name`,`size`,`length_cm`,`width_cm`,`thickness_cm`,`dimension_4_cm`,`concrete_grade`,`unit`,`pieces_per_m2`,`pieces_per_m1`,`description`,`is_active`,`created_at`,`image_path`) VALUES ('32','PS-KA-105X105X8-150-01','Paving Stone','Kubus Abu','10,5 x 10,5 x 8 cm','10.50','10.50','8.00',NULL,'150','pcs','90.00',NULL,'','1','2026-11-23 03:04:27','uploads/products/7b05f46cf20154820500d35417b8afee.jpg');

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
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `stock_inspections` (`id`,`product_id`,`inspection_date`,`damaged_quantity`,`actual_damaged_quantity`,`notes`,`status`,`created_by`,`verified_by`,`verified_at`,`verification_note`,`created_at`,`updated_at`) VALUES ('1','32','2026-11-23','5','5','patah','approved','2','1','2026-11-23 03:44:33','','2026-11-23 03:17:29','2026-11-23 03:44:33');
INSERT INTO `stock_inspections` (`id`,`product_id`,`inspection_date`,`damaged_quantity`,`actual_damaged_quantity`,`notes`,`status`,`created_by`,`verified_by`,`verified_at`,`verification_note`,`created_at`,`updated_at`) VALUES ('2','32','2026-11-23','1','1','HANCUR','approved','2','1','2026-11-23 04:14:17','','2026-11-23 04:04:57','2026-11-23 04:14:17');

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
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('5','32','OPENING','100','100','OPENING-PROD-32','Stok awal hasil pemeriksaan fisik Gudang.','2','2026-11-23 03:04:50');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('6','32','IN','344','444','PROD-4','Stok bertambah setelah hasil produksi diperiksa dan disetujui oleh Gudang.','2','2026-11-23 03:15:37');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('7','32','OUT','5','439','INSPECTION-1','Perpindahan stok baik menjadi stok gagal berdasarkan pemeriksaan fisik Gudang.','1','2026-11-23 03:44:33');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('8','32','OUT','1','438','INSPECTION-2','Perpindahan stok baik menjadi stok gagal berdasarkan pemeriksaan fisik Gudang.','1','2026-11-23 04:14:17');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('9','32','OUT','300','138','SJ-2','Surat Jalan 02','2','2026-11-23 04:21:36');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('10','32','IN','150','288','PROD-5','Stok bertambah setelah hasil produksi diperiksa dan disetujui oleh Gudang.','2','2026-11-23 04:23:41');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('11','32','IN','200','488','PROD-6','Stok bertambah setelah hasil produksi diperiksa dan disetujui oleh Gudang.','2','2026-11-23 04:33:05');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('12','32','OUT','300','188','SJ-3','Surat Jalan 03','2','2026-11-23 04:35:11');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('13','32','IN','500','688','PROD-7','Stok bertambah setelah hasil produksi diperiksa dan disetujui oleh Gudang.','2','2026-11-23 04:40:51');
INSERT INTO `stock_movements` (`id`,`product_id`,`movement_type`,`quantity`,`balance_after`,`reference`,`note`,`created_by`,`created_at`) VALUES ('14','32','OUT','600','88','SJ-4','Surat Jalan 04','2','2026-11-23 04:44:28');

CREATE TABLE `stocks` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` int(11) NOT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_id` (`product_id`),
  CONSTRAINT `stocks_ibfk_1` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=32 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `stocks` (`id`,`product_id`,`quantity`,`updated_at`) VALUES ('25','32','88','2026-11-23 04:44:28');

CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(60) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('owner','production','warehouse','superadmin') NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `users` (`id`,`username`,`password`,`role`,`is_active`,`created_at`) VALUES ('1','Owner','$2y$10$SC/A/uqbYYWi7FJuk1kVVuiYC.hCGz3jEhJkB0vQRFl.kVbyBLqpe','owner','1','2026-11-08 01:12:34');
INSERT INTO `users` (`id`,`username`,`password`,`role`,`is_active`,`created_at`) VALUES ('2','Gudang','$2y$10$CBx6IVZI1i0Mh7/54Z.r5.acj35Q4AIiedVSOoIbPkpBbNPReKIsG','warehouse','1','2026-11-08 01:19:36');
INSERT INTO `users` (`id`,`username`,`password`,`role`,`is_active`,`created_at`) VALUES ('3','Produksi','$2y$10$bogbwOWOiH.sBWJC81bydOheXSx07jam4BMOvI9Dbuf6Qy9h4qDnm','production','1','2026-11-08 02:24:46');

SET FOREIGN_KEY_CHECKS=1;
