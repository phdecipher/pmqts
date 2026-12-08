CREATE TABLE IF NOT EXISTS `tbl_user_profile_pictures` (
  `user_id` INT UNSIGNED NOT NULL,
  `mime_type` VARCHAR(20) NOT NULL,
  `image_data` MEDIUMBLOB NOT NULL,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_profile_picture_user` FOREIGN KEY (`user_id`) REFERENCES `tbl_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
