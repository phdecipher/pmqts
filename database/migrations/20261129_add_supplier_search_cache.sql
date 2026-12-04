CREATE TABLE IF NOT EXISTS `tbl_supplier_search_cache` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `item_key` BINARY(32) NOT NULL,
  `finding_key` BINARY(32) NOT NULL,
  `finding_json` MEDIUMTEXT NOT NULL,
  `summary` MEDIUMTEXT NOT NULL,
  `citations_json` MEDIUMTEXT NOT NULL,
  `suggestions_json` MEDIUMTEXT NOT NULL,
  `searched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_supplier_cache_finding` (`item_key`, `finding_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
