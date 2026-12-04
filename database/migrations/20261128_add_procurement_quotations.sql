CREATE TABLE IF NOT EXISTS `tbl_procurement_quotations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `procurement_id` INT UNSIGNED NOT NULL,
  `supplier_name` VARCHAR(180) NOT NULL,
  `unit_price` DECIMAL(12,2) NOT NULL,
  `source_url` VARCHAR(2048) NULL,
  `notes` VARCHAR(500) NULL,
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `selected_by` INT UNSIGNED NULL,
  `selected_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `idx_procurement_quotations_request` (`procurement_id`),
  CONSTRAINT `fk_procurement_quotation_request` FOREIGN KEY (`procurement_id`) REFERENCES `tbl_procurement` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_procurement_quotation_creator` FOREIGN KEY (`created_by`) REFERENCES `tbl_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_procurement_quotation_selector` FOREIGN KEY (`selected_by`) REFERENCES `tbl_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
