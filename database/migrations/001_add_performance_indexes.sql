-- =====================================================================
-- Migration 001: Non-destructive Composite Performance Indexes
-- Safe & idempotent: checks INFORMATION_SCHEMA before creating indexes.
-- Never drops tables or modifies existing financial records.
-- =====================================================================

DROP PROCEDURE IF EXISTS `myfinance_add_index_if_missing`;

DELIMITER $$
CREATE PROCEDURE `myfinance_add_index_if_missing`(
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

CALL `myfinance_add_index_if_missing`('income', 'idx_income_user_type_date', '`user_id`, `income_type`, `income_date`');
CALL `myfinance_add_index_if_missing`('expense_categories', 'idx_exp_cat_name', '`name`');
CALL `myfinance_add_index_if_missing`('expenses', 'idx_expense_user_cat_date', '`user_id`, `category`, `expense_date`');
CALL `myfinance_add_index_if_missing`('expenses', 'idx_expense_user_amount', '`user_id`, `amount`');
CALL `myfinance_add_index_if_missing`('recurring_expenses', 'idx_recurring_user_active', '`user_id`, `active`');
CALL `myfinance_add_index_if_missing`('recharge_history', 'idx_recharge_user_date', '`user_id`, `recharge_date`');
CALL `myfinance_add_index_if_missing`('friends', 'idx_friends_user_name', '`user_id`, `name`');
CALL `myfinance_add_index_if_missing`('friend_transactions', 'idx_ft_user_type_date', '`user_id`, `type`, `transaction_date`');
CALL `myfinance_add_index_if_missing`('friend_transactions', 'idx_ft_friend_type', '`friend_id`, `type`');
CALL `myfinance_add_index_if_missing`('financial_goals', 'idx_goals_user_status_priority', '`user_id`, `status`, `priority`');
CALL `myfinance_add_index_if_missing`('goal_contributions', 'idx_gc_user_date', '`user_id`, `contribution_date`');
CALL `myfinance_add_index_if_missing`('loans', 'idx_loans_user_active_start', '`user_id`, `active`, `start_date`');
CALL `myfinance_add_index_if_missing`('loan_payments', 'idx_lp_user_loan_status', '`user_id`, `loan_id`, `status`');
CALL `myfinance_add_index_if_missing`('transactions', 'idx_tx_user_type_date', '`user_id`, `type`, `transaction_date`');
CALL `myfinance_add_index_if_missing`('wallet_accounts', 'idx_wallet_user_active', '`user_id`, `active`');
CALL `myfinance_add_index_if_missing`('notifications', 'idx_notif_user_read', '`user_id`, `is_read`, `created_at`');

DROP PROCEDURE IF EXISTS `myfinance_add_index_if_missing`;
