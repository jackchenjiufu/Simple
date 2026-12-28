-- =================================================
-- 反馈表迁移脚本（可安全重复运行）
-- 添加 feedback 表缺失的列（reply, updated_at 等）
-- =================================================

-- 添加 reply 字段（管理员回复内容）
SET @col_reply = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_NAME = 'feedback' AND TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'reply');
SET @sql_reply = 'ALTER TABLE `feedback` ADD COLUMN `reply` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT ''管理员回复内容'' AFTER `status`';
SELECT IF(@col_reply = 0, @sql_reply, 'SELECT 1') INTO @stmt;
PREPARE stmt FROM @stmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 添加 updated_at 字段（更新时间）
SET @col_updated = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_NAME = 'feedback' AND TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'updated_at');
SET @sql_updated = 'ALTER TABLE `feedback` ADD COLUMN `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP COMMENT ''更新时间'' AFTER `created_at`';
SELECT IF(@col_updated = 0, @sql_updated, 'SELECT 1') INTO @stmt;
PREPARE stmt FROM @stmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
