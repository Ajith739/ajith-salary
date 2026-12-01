-- =====================================================================
-- Migration 002: Persistent Multi-Device Auth Sessions & Covering Indexes
-- Non-destructive & idempotent: safe to run on existing databases.
-- Never drops tables or modifies existing financial records.
-- =====================================================================

CREATE TABLE IF NOT EXISTS `user_sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `selector` VARCHAR(32) NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `previous_token_hash` CHAR(64) DEFAULT NULL,
  `device_name` VARCHAR(120) NOT NULL DEFAULT 'Unknown Device',
  `browser_name` VARCHAR(60) NOT NULL DEFAULT 'Browser',
  `os_name` VARCHAR(60) NOT NULL DEFAULT 'Unknown OS',
  `device_type` ENUM('desktop','mobile','tablet','other') NOT NULL DEFAULT 'desktop',
  `user_agent` VARCHAR(512) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_activity_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_rotated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `idle_expires_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `revoked_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_us_selector` (`selector`),
  KEY `idx_us_user_active` (`user_id`, `revoked_at`, `expires_at`),
  KEY `idx_us_token_hash` (`token_hash`),
  CONSTRAINT `fk_us_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP PROCEDURE IF EXISTS `myfinance_add_index_if_missing_v2`;

DELIMITER $$
CREATE PROCEDURE `myfinance_add_index_if_missing_v2`(
    IN p_table VARCHAR(64),
    IN p_index VARCHAR(64),
    IN p_cols  VARCHAR(255)
)
BEGIN
    DECLARE v_exists INT DEFAULT 0;
    SELECT COUNT(*) INTO v_exists
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = p_table
      AND INDEX_NAME = p_index;

    IF v_exists = 0 THEN
        SET @ddl = CONCAT('ALTER TABLE `', p_table, '` ADD INDEX `', p_index, '` (', p_cols, ')');
        PREPARE stmt FROM @ddl;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END$$
DELIMITER ;

CALL `myfinance_add_index_if_missing_v2`('expenses', 'idx_expense_user_date_created', '`user_id`, `expense_date`, `created_at`');
CALL `myfinance_add_index_if_missing_v2`('income', 'idx_income_user_date_created', '`user_id`, `income_date`, `created_at`');
CALL `myfinance_add_index_if_missing_v2`('friend_transactions', 'idx_ft_user_date_created', '`user_id`, `transaction_date`, `created_at`');

DROP PROCEDURE IF EXISTS `myfinance_add_index_if_missing_v2`;
