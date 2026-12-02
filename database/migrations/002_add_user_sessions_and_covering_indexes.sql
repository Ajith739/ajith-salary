-- =====================================================================
-- Migration 002: Persistent Multi-Device Auth Sessions & Covering Indexes
-- Non-destructive & idempotent: safe to run on existing databases.
-- Compatible with MySQL 5.7/8.x, MariaDB, Aiven, TiDB Cloud, and PDO
-- without requiring DELIMITER or CREATE PROCEDURE privileges.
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

-- Index: expenses(user_id, expense_date, created_at)
SET @mf_idx_exp := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND INDEX_NAME = 'idx_expense_user_date_created'
);
SET @mf_sql_exp := IF(@mf_idx_exp = 0,
    'ALTER TABLE `expenses` ADD INDEX `idx_expense_user_date_created` (`user_id`, `expense_date`, `created_at`)',
    'SELECT 1');
PREPARE mf_stmt_exp FROM @mf_sql_exp;
EXECUTE mf_stmt_exp;
DEALLOCATE PREPARE mf_stmt_exp;

-- Index: income(user_id, income_date, created_at)
SET @mf_idx_inc := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'income' AND INDEX_NAME = 'idx_income_user_date_created'
);
SET @mf_sql_inc := IF(@mf_idx_inc = 0,
    'ALTER TABLE `income` ADD INDEX `idx_income_user_date_created` (`user_id`, `income_date`, `created_at`)',
    'SELECT 1');
PREPARE mf_stmt_inc FROM @mf_sql_inc;
EXECUTE mf_stmt_inc;
DEALLOCATE PREPARE mf_stmt_inc;

-- Index: friend_transactions(user_id, transaction_date, created_at)
SET @mf_idx_ft := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'friend_transactions' AND INDEX_NAME = 'idx_ft_user_date_created'
);
SET @mf_sql_ft := IF(@mf_idx_ft = 0,
    'ALTER TABLE `friend_transactions` ADD INDEX `idx_ft_user_date_created` (`user_id`, `transaction_date`, `created_at`)',
    'SELECT 1');
PREPARE mf_stmt_ft FROM @mf_sql_ft;
EXECUTE mf_stmt_ft;
DEALLOCATE PREPARE mf_stmt_ft;
